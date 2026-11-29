<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\Monitoring\MetricsCollector;

/**
 * v2.1.3 Phase 4：监控告警闭环测试。
 * 通过真实 CLI 子进程 + 临时状态/日志文件验证采集、阈值、去重、恢复、重试与脱敏。
 */

if (!function_exists('v213AlertDir')) {
    function v213AlertDir(): string
    {
        $dir = sys_get_temp_dir() . '/yxt-alert-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        return $dir;
    }

    /** @return array{code:int,out:string,err:string,dir:string,log:string,summary:array} */
    function v213AlertRun(string $dir, array $metrics, array $state, array $env = [], string $channel = 'log'): array
    {
        $snapshot = $dir . '/snapshot.json';
        $stateFile = $dir . '/state.json';
        $logFile = $dir . '/alerts.jsonl';
        file_put_contents($snapshot, (string) json_encode(['captured_at' => '2026-11-29T00:00:00+08:00', 'metrics' => $metrics]));
        file_put_contents($stateFile, (string) json_encode($state));
        @unlink($logFile);

        $baseEnv = getenv() ?: [];
        $baseEnv = array_merge($baseEnv, [
            'ALERT_CONSISTENCY_ANOMALIES' => '999999',
            'ALERT_ACCOUNTING_ANOMALIES' => '999999',
            'ALERT_DISK_FREE_PERCENT' => '0',
            'ALERT_FAILURE_RATE' => '1',
            'ALERT_QUEUE_DEPTH' => '100',
            'ALERT_BACKUP_STALE_HOURS' => '999999',
        ], $env);

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, BASE_PATH . '/bin/alert-dispatcher.php', '--snapshot=' . $snapshot, '--state=' . $stateFile, '--log=' . $logFile, '--channel=' . $channel],
            $descriptors, $pipes, BASE_PATH, $baseEnv
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('无法启动告警调度器');
        }
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return [
            'code' => $code, 'out' => $out, 'err' => $err, 'dir' => $dir, 'log' => $logFile,
            'summary' => json_decode($out, true) ?: [],
            'state_after' => json_decode((string) file_get_contents($stateFile), true) ?: [],
        ];
    }

    function v213LogLines(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $lines = array_filter(explode("\n", (string) file_get_contents($file)), static fn (string $l): bool => trim($l) !== '');
        return array_map(static function (string $l): array {
            return json_decode($l, true) ?: [];
        }, $lines);
    }
}

$normalMetrics = [
    'ai_workflow_queue_depth' => 3,
    'ai_workflow_completed_total' => 10,
    'ai_workflow_failed_total' => 0,
    'ai_workflow_lease_expired_now' => 0,
    'ai_worker_stale_heartbeat_total' => 0,
    'ai_provider_error_total' => 1,
    'ai_workflow_timeout_total' => 0,
    'ai_workflow_oldest_processing_seconds' => 10,
    'ai_workflow_deadlock_total' => 0,
];

test('V213：正常指标不触发告警', function () use ($normalMetrics): void {
    $dir = v213AlertDir();
    $r = v213AlertRun($dir, $normalMetrics, ['alerts' => [], 'provider_consecutive' => 0, 'provider_error_last' => 1]);
    check($r['code'] === 0, '正常指标下告警调度器应成功退出');
    check(v213LogLines($r['log']) === [], '正常指标不应产生告警记录');
});

test('V214：processing 长期运行 / Provider 超时率 / 死锁 / 租约过期告警可触发', function () use ($normalMetrics): void {
    $cases = [
        ['processing_stalled', ['ai_workflow_oldest_processing_seconds' => 3600], []],
        ['provider_timeout_rate', ['ai_workflow_timeout_total' => 3], []],
        ['database_deadlock', ['ai_workflow_deadlock_total' => 2], []],
        ['lease_expired', ['ai_workflow_lease_expired_now' => 2], ['lease-expired-duration']],
    ];
    foreach ($cases as [$rule, $extraMetrics, $flags]) {
        $dir = v213AlertDir();
        $state = ['alerts' => [], 'provider_consecutive' => 0, 'provider_error_last' => 1];
        if (in_array('lease-expired-duration', $flags, true)) {
            // 租约过期规则有 5 分钟持续时间窗口，需先处于 observing 状态。
            $key = substr(hash('sha256', 'lease_expired'), 0, 16);
            $state['alerts'][$key] = [
                'status' => 'observing', 'since' => time() - 3600, 'level' => 'P1',
                'rule' => 'lease_expired', 'message' => '租约过期未回收',
            ];
        }
        $r = v213AlertRun($dir, array_merge($normalMetrics, $extraMetrics), $state, []);
        check($r['code'] === 0, $rule . '：调度器应成功退出');
        $key = substr(hash('sha256', $rule), 0, 16);
        $hit = array_values(array_filter(v213LogLines($r['log']), static fn (array $l): bool =>
            ($l['dedup_key'] ?? '') === $key && ($l['status'] ?? '') === 'firing' && ($l['delivered'] ?? false) === true));
        check(count($hit) === 1, $rule . '：应有一条真实送达的告警记录');
    }
});

test('V213：超阈值触发告警并真实送达', function () use ($normalMetrics): void {
    $dir = v213AlertDir();
    $key = substr(hash('sha256', 'ai_queue_backlog'), 0, 16);
    $state = [
        'alerts' => [$key => ['status' => 'observing', 'since' => time() - 3600, 'level' => 'P2', 'rule' => 'ai_queue_backlog', 'message' => 'AI 队列持续积压']],
        'provider_consecutive' => 0,
        'provider_error_last' => 1,
    ];
    $r = v213AlertRun($dir, array_merge($normalMetrics, ['ai_workflow_queue_depth' => 500]), $state);
    check($r['code'] === 0, '告警发送成功应退出 0');
    $lines = v213LogLines($r['log']);
    $hit = array_values(array_filter($lines, static fn (array $l): bool => ($l['rule'] ?? '') === 'ai_queue_backlog' && ($l['status'] ?? '') === 'firing'));
    check(count($hit) === 1, '应有一条队列积压告警送达记录');
    check(($hit[0]['delivered'] ?? false) === true, '送达记录应标记为 delivered');
    check(($hit[0]['dedup_key'] ?? '') === $key, '去重键应稳定可复核');
});

test('V213：同一告警去重，重复评估不再轰炸', function () use ($normalMetrics): void {
    $dir = v213AlertDir();
    $key = substr(hash('sha256', 'ai_queue_backlog'), 0, 16);
    $state = [
        'alerts' => [$key => ['status' => 'observing', 'since' => time() - 3600, 'level' => 'P2', 'rule' => 'ai_queue_backlog', 'message' => 'AI 队列持续积压']],
        'provider_consecutive' => 0,
        'provider_error_last' => 1,
    ];
    $first = v213AlertRun($dir, array_merge($normalMetrics, ['ai_workflow_queue_depth' => 500]), $state);
    $stateAfter = $first['state_after'];
    file_put_contents($dir . '/state.json', (string) json_encode($stateAfter));
    $second = v213AlertRun($dir, array_merge($normalMetrics, ['ai_workflow_queue_depth' => 500]), $stateAfter);
    $lines = v213LogLines($second['log']);
    $hits = array_values(array_filter($lines, static fn (array $l): bool => ($l['rule'] ?? '') === 'ai_queue_backlog' && ($l['status'] ?? '') === 'firing'));
    check(count($hits) === 0, '同一告警在 firing 状态不得重复发送');
});

test('V213：故障恢复后发送恢复通知', function () use ($normalMetrics): void {
    $dir = v213AlertDir();
    $key = substr(hash('sha256', 'ai_queue_backlog'), 0, 16);
    $state = [
        'alerts' => [$key => ['status' => 'observing', 'since' => time() - 3600, 'level' => 'P2', 'rule' => 'ai_queue_backlog', 'message' => 'AI 队列持续积压']],
        'provider_consecutive' => 0,
        'provider_error_last' => 1,
    ];
    $first = v213AlertRun($dir, array_merge($normalMetrics, ['ai_workflow_queue_depth' => 500]), $state);
    $stateAfter = $first['state_after'];
    file_put_contents($dir . '/state.json', (string) json_encode($stateAfter));
    $recovered = v213AlertRun($dir, $normalMetrics, $stateAfter);
    $lines = v213LogLines($recovered['log']);
    $hits = array_values(array_filter($lines, static fn (array $l): bool => ($l['rule'] ?? '') === 'ai_queue_backlog' && ($l['status'] ?? '') === 'recovered'));
    check(count($hits) === 1, '恢复后应发送一条恢复通知');
    check(($hits[0]['delivered'] ?? false) === true, '恢复通知应真实送达');
});

test('V213：通道失败执行重试且不影响核心业务', function () use ($normalMetrics): void {
    $dir = v213AlertDir();
    $key = substr(hash('sha256', 'ai_queue_backlog'), 0, 16);
    $state = [
        'alerts' => [$key => ['status' => 'observing', 'since' => time() - 3600, 'level' => 'P2', 'rule' => 'ai_queue_backlog', 'message' => 'AI 队列持续积压']],
        'provider_consecutive' => 0,
        'provider_error_last' => 1,
    ];
    $r = v213AlertRun($dir, array_merge($normalMetrics, ['ai_workflow_queue_depth' => 500]), $state, [], 'none');
    check($r['code'] === 1, '发送失败时 CLI 必须返回非零，不得当成功');
    check(($r['summary']['failed'] ?? 0) >= 1, '摘要应记录发送失败数');
    $attempts = $r['summary']['results'][0]['attempts'] ?? 0;
    check($attempts === 3, '应执行配置的 3 次重试');
    check((int) Db::value('SELECT 1') === 1, '告警通道故障不得影响数据库业务');
});

test('V213：告警事件不携带敏感字段或原始指标', function () use ($normalMetrics): void {
    $dir = v213AlertDir();
    $key = substr(hash('sha256', 'ai_queue_backlog'), 0, 16);
    $state = [
        'alerts' => [$key => ['status' => 'observing', 'since' => time() - 3600, 'level' => 'P2', 'rule' => 'ai_queue_backlog', 'message' => 'AI 队列持续积压']],
        'provider_consecutive' => 0,
        'provider_error_last' => 1,
    ];
    $metrics = array_merge($normalMetrics, [
        'ai_workflow_queue_depth' => 500,
        'user_email' => 'victim@example.com',
        'api_token' => 'supersecrettoken',
        'oral_transcript' => '隐私口述内容',
    ]);
    $r = v213AlertRun($dir, $metrics, $state);
    $raw = is_file($r['log']) ? (string) file_get_contents($r['log']) : '';
    check(!str_contains($raw, 'victim@example.com'), '日志不得包含用户邮箱');
    check(!str_contains($raw, 'supersecrettoken'), '日志不得包含访问令牌');
    check(!str_contains($raw, '隐私口述内容'), '日志不得包含口述正文');
});

test('V213：指标采集白名单过滤隐私字段', function () use ($normalMetrics): void {
    $snapshot = (string) json_encode([
        'captured_at' => '2026-11-29T00:00:00+08:00',
        'metrics' => $normalMetrics + ['user_email' => 'x@example.com', 'secret_key' => 'abc', 'archive_body' => '正文'],
    ]);
    $c = MetricsCollector::collect($snapshot);
    $keys = array_keys($c['metrics']);
    check(!in_array('user_email', $keys, true) && !in_array('secret_key', $keys, true) && !in_array('archive_body', $keys, true), '非数字/隐私指标必须被过滤');
    check(isset($c['system']['db_up'], $c['security']['workflow_consistency_anomalies']), '系统与安指标必须采集');
});
