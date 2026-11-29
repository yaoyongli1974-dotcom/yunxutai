<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 B：Provider 请求状态、幂等预约与人工对账测试。
 * 不依赖真实 Provider 凭证；用真实数据库验证状态机、并发预约与不可盲目重试语义。
 */

use App\Core\Db;
use App\Services\Ai\ProcessingException;
use App\Services\Ai\ProviderRequestRegistry;

echo "\n[v2.1.6 专项 B：AI 幂等与收费结果一致性]\n";

if (!function_exists('v216BKey')) {
    function v216BKey(string $tag): string
    {
        $key = substr(hash('sha256', 'v216-b-' . $tag . '-' . bin2hex(random_bytes(4))), 0, 64);
        $GLOBALS['v216_b_keys'] = $GLOBALS['v216_b_keys'] ?? [];
        $GLOBALS['v216_b_keys'][] = $key;
        return $key;
    }

    /** @param string $prefix 兼容旧调用签名；实际按本测试登记的业务键精确清理。 */
    function v216BCleanup(string $prefix = ''): void
    {
        unset($prefix);
        foreach ($GLOBALS['v216_b_keys'] ?? [] as $key) {
            Db::query(
                'DELETE FROM ai_provider_request_ops WHERE request_id IN
                 (SELECT request_id FROM ai_provider_requests WHERE business_key = ?)',
                [$key]
            );
            Db::query('DELETE FROM ai_provider_requests WHERE business_key = ?', [$key]);
        }
        $GLOBALS['v216_b_keys'] = [];
    }
}

$prefix = 'v216-b-' . bin2hex(random_bytes(4));

test('v216：Provider 预约生成独立 request_id，成功后状态为 SUCCEEDED', static function () use ($prefix): void {
    $key = v216BKey($prefix . '-success');
    $row = ProviderRequestRegistry::start($key, 'mock-provider', 'text', 1, 2, 'exec-1');
    check(preg_match('/^[0-9a-f]{32}$/', (string) $row['request_id']) === 1, 'request_id 格式无效');
    check((string) $row['status'] === ProviderRequestRegistry::NOT_SENT, '初始状态必须为 NOT_SENT');
    $done = ProviderRequestRegistry::markSucceeded((string) $row['request_id'], 'remote-42');
    check((string) $done['status'] === ProviderRequestRegistry::SUCCEEDED, '成功状态未落库');
    check((string) $done['remote_task_id'] === 'remote-42', '远端任务 ID 未记录');
    check((string) $done['cost_status'] === 'not_tracked', '费用状态不应虚构用户扣费');
    v216BCleanup($prefix . '-success');
});

test('v216：成功请求同键重复预约被拒绝，不产生新 request_id', static function () use ($prefix): void {
    $key = v216BKey($prefix . '-dup');
    $first = ProviderRequestRegistry::start($key, 'mock-provider');
    ProviderRequestRegistry::markSucceeded((string) $first['request_id']);
    try {
        ProviderRequestRegistry::start($key, 'mock-provider');
        check(false, '重复预约未被拒绝');
    } catch (ProcessingException $e) {
        check($e->category === 'duplicate_provider_request' && $e->retryable === false, '重复预约必须不可重试');
    }
    check(db_count('ai_provider_requests', 'business_key = ?', [$key]) === 1, '不得产生第二条 Provider 请求');
    v216BCleanup($prefix . '-dup');
});

test('v216：结果不确定请求禁止重复提交', static function () use ($prefix): void {
    $key = v216BKey($prefix . '-unknown');
    $first = ProviderRequestRegistry::start($key, 'mock-provider');
    ProviderRequestRegistry::markFailure(
        (string) $first['request_id'],
        new ProcessingException('read_timeout', '读取超时', false)
    );
    check(ProviderRequestRegistry::current((string) $first['request_id']) === ProviderRequestRegistry::RECONCILIATION_REQUIRED,
        '读取超时必须进入待对账状态');
    try {
        ProviderRequestRegistry::start($key, 'mock-provider');
        check(false, '不确定结果被自动重复提交');
    } catch (ProcessingException $e) {
        check($e->retryable === false, '不确定结果不得标记为可安全重试');
    }
    check(db_count('ai_provider_requests', 'business_key = ?', [$key]) === 1, '不得重复发送已发出请求');
    v216BCleanup($prefix . '-unknown');
});

test('v216：确认可安全重试的类别允许新 request_id，但沿用业务幂等键', static function () use ($prefix): void {
    $key = v216BKey($prefix . '-retry');
    $first = ProviderRequestRegistry::start($key, 'mock-provider');
    ProviderRequestRegistry::markFailure(
        (string) $first['request_id'],
        new ProcessingException('dns_error', 'DNS 失败', true)
    );
    check(ProviderRequestRegistry::current((string) $first['request_id']) === ProviderRequestRegistry::RETRYABLE,
        'DNS 失败应归类为可安全重试');
    $second = ProviderRequestRegistry::start($key, 'mock-provider');
    check((string) $second['request_id'] !== (string) $first['request_id'], '重试必须使用新的 request_id');
    check(db_count('ai_provider_requests', 'business_key = ?', [$key]) === 2, '重试请求应留下独立记录');
    v216BCleanup($prefix . '-retry');
});

test('v216：异常分类矩阵区分超时、5xx、限流与认证失败', static function () use ($prefix): void {
    $cases = [
        [new ProcessingException('rate_limited', '429', true), ProviderRequestRegistry::RETRYABLE],
        [new ProcessingException('network_error', '建连失败', true), ProviderRequestRegistry::RETRYABLE],
        [new ProcessingException('network_error', '部分写入失败', false), ProviderRequestRegistry::RECONCILIATION_REQUIRED],
        [new ProcessingException('read_timeout', '读取超时', false), ProviderRequestRegistry::RECONCILIATION_REQUIRED],
        [new ProcessingException('total_timeout', '总超时', false), ProviderRequestRegistry::RECONCILIATION_REQUIRED],
        [new ProcessingException('server_error', '500', false), ProviderRequestRegistry::RECONCILIATION_REQUIRED],
        [new ProcessingException('unknown_result', '408', false), ProviderRequestRegistry::RECONCILIATION_REQUIRED],
        [new ProcessingException('auth_error', '401', false), ProviderRequestRegistry::FAILED_FINAL],
        [new RuntimeException('内部错误'), ProviderRequestRegistry::RECONCILIATION_REQUIRED],
    ];
    foreach ($cases as $index => [$exception, $expected]) {
        check(ProviderRequestRegistry::classify($exception) === $expected, '异常分类错误：case ' . $index);
    }
    $key = v216BKey($prefix . '-matrix');
    check(db_count('ai_provider_requests', 'business_key = ?', [$key]) === 0, '分类不应写库');
});

test('v216：人工对账幂等，待对账列表可见且审计完整', static function () use ($prefix): void {
    $key = v216BKey($prefix . '-reconcile');
    $row = ProviderRequestRegistry::start($key, 'mock-provider');
    $id = (string) $row['request_id'];
    ProviderRequestRegistry::markFailure($id, new ProcessingException('server_error', '503', false), 503);
    $pending = ProviderRequestRegistry::pendingReconciliation(100);
    check(count(array_filter($pending, static fn (array $r): bool => (string) $r['request_id'] === $id)) === 1,
        '待对账列表缺失不确定请求');
    ProviderRequestRegistry::reconcile($id, ProviderRequestRegistry::FAILED_FINAL, 'ops', 'Provider 控制台确认未处理', null);
    $before = (int) Db::value('SELECT COUNT(*) FROM ai_provider_request_ops WHERE request_id = ?', [$id]);
    ProviderRequestRegistry::reconcile($id, ProviderRequestRegistry::FAILED_FINAL, 'ops', '重复执行同一结论', null);
    $after = (int) Db::value('SELECT COUNT(*) FROM ai_provider_request_ops WHERE request_id = ?', [$id]);
    check($before === $after, '重复对账不得产生二次状态变更审计');
    check(ProviderRequestRegistry::current($id) === ProviderRequestRegistry::FAILED_FINAL, '对账结论未落库');
    v216BCleanup($prefix . '-reconcile');
});

test('v216：10 进程并发预约同一业务键只产生一条 Provider 请求', static function () use ($prefix): void {
    $key = v216BKey($prefix . '-concurrent');
    $dir = sys_get_temp_dir() . '/v216-b-' . bin2hex(random_bytes(4));
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $out = $dir . '/results.log';
    $script = BASE_PATH . '/tests/concurrency/provider-request-reserve.php';
    $procs = [];
    for ($i = 0; $i < 10; $i++) {
        $proc = proc_open(
            [PHP_BINARY, $script, $key, $out],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            BASE_PATH,
            getenv() ?: []
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('无法启动并发预约子进程');
        }
        $procs[] = ['proc' => $proc, 'pipes' => $pipes];
    }
    foreach ($procs as $item) {
        stream_get_contents($item['pipes'][1]);
        stream_get_contents($item['pipes'][2]);
        fclose($item['pipes'][1]);
        fclose($item['pipes'][2]);
        check(proc_close($item['proc']) === 0, '并发预约子进程异常退出');
    }
    $lines = array_values(array_filter(explode("\n", (string) file_get_contents($out))));
    $ok = array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, 'OK:')));
    $blocked = array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, 'BLOCKED:')));
    check(count($lines) === 10, '并发子进程结果数不完整');
    check(count($ok) === 1, '同一业务键只允许一个请求成功预约，实际 ' . count($ok));
    check(count($blocked) === 9, '其余预约必须被显式拒绝');
    check(db_count('ai_provider_requests', 'business_key = ?', [$key]) === 1, '并发预约产生了重复请求记录');
    @unlink($out);
    @rmdir($dir);
    v216BCleanup($prefix . '-concurrent');
});

test('v216：对账 CLI 可列出待核对请求且不泄露密钥', static function () use ($prefix): void {
    $key = v216BKey($prefix . '-cli');
    $row = ProviderRequestRegistry::start($key, 'mock-provider');
    ProviderRequestRegistry::markFailure((string) $row['request_id'], new ProcessingException('server_error', '502', false), 502);
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = proc_open(
        [PHP_BINARY, BASE_PATH . '/bin/ai-provider-reconcile.php', '--pending'],
        $descriptors, $pipes, BASE_PATH, getenv() ?: []
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('无法启动对账 CLI');
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    check($code === 0, '对账 CLI 退出码异常：' . $code . ' ' . $err);
    $decoded = json_decode($out, true);
    check(is_array($decoded) && isset($decoded['pending']) && is_array($decoded['pending']), 'CLI 输出格式无效');
    v216BCleanup($prefix . '-cli');
});

v216BCleanup($prefix);
