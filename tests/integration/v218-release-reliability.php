<?php
declare(strict_types=1);

/**
 * v2.1.8 专项：轮次身份不可碰撞、证据报告完整性、崩溃取证负向测试与门禁判定。
 *
 * 所有夹具只写入系统临时目录或 jidian_test 隔离库，并在 finally 中清理；
 * 本文件不是发布证据，不会写入 storage/logs/v218/ci。
 */

use App\Core\Db;
use App\Release\EvidenceReport;
use App\Release\ReleaseIdentity;
use App\Release\WorkerCrashInjection;

$sha = (string) exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse HEAD');
check(preg_match('/^[0-9a-f]{40}$/', $sha) === 1, '测试需要真实 40 位 HEAD SHA');

test('V218-A：round_id 是不可预测的 UUID v4，碰撞不可接受', function (): void {
    $ids = [];
    for ($i = 0; $i < 200; $i++) {
        $id = EvidenceReport::newRoundId();
        check(EvidenceReport::isUuid($id), '轮次 ID 必须是 UUID v4：' . $id);
        check(!isset($ids[$id]), '轮次 ID 碰撞：' . $id);
        $ids[$id] = true;
    }
    foreach (['v216-long-r2', '', '00000000-0000-1000-8000-000000000000', str_repeat('x', 36)] as $bad) {
        check(!EvidenceReport::isUuid($bad), '非 v4 UUID 不得作为 round_id：' . $bad);
    }
});

test('V218-B：证据报告字段、状态与原因必须自洽且原子落盘', function (): void {
    $dir = sys_get_temp_dir() . '/v218-evidence-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    try {
        $valid = [
            'version' => APP_VERSION, 'git_commit' => str_repeat('a', 40), 'branch' => 'main',
            'run_id' => '12345', 'generated_at' => date(DATE_ATOM), 'test_duration' => 1.5,
            'status' => 'PASS', 'failure_reasons' => [], 'round_id' => EvidenceReport::newRoundId(),
        ];
        check(EvidenceReport::assertShape($valid, true)['status'] === 'PASS', '合法报告应 PASS');

        $missing = $valid;
        unset($missing['branch']);
        check(EvidenceReport::assertShape($missing, true)['status'] === 'FAIL', '缺少 branch 应 FAIL');
        $badSha = $valid;
        $badSha['git_commit'] = 'short';
        check(EvidenceReport::assertShape($badSha, true)['status'] === 'FAIL', 'SHA 不完整应 FAIL');
        $badVersion = $valid;
        $badVersion['version'] = 'v2.1.7';
        check(EvidenceReport::assertShape($badVersion, true)['status'] === 'FAIL', '版本与源码不一致应 FAIL');
        $badStatus = $valid;
        $badStatus['status'] = 'FAIL';
        check(EvidenceReport::assertShape($badStatus, true)['status'] === 'FAIL', 'FAIL 无失败原因应 FAIL');
        $passWithReasons = $valid;
        $passWithReasons['failure_reasons'] = ['x'];
        check(EvidenceReport::assertShape($passWithReasons, true)['status'] === 'FAIL', 'PASS 携带失败原因应 FAIL');
        $noRound = $valid;
        unset($noRound['round_id']);
        check(EvidenceReport::assertShape($noRound, true)['status'] === 'FAIL', '轮次报告缺 round_id 应 FAIL');

        $path = $dir . '/round-report.json';
        EvidenceReport::write($path, $valid, true);
        $written = json_decode((string) file_get_contents($path), true);
        check(is_array($written) && ($written['round_id'] ?? null) === $valid['round_id'], '原子写入后应可回读 round_id');
        check(glob($dir . '/.round-report.json.tmp.*') === [], '不得残留临时文件');
    } finally {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

test('V218-C：严格 round_id 统计不受重复标签、特殊字符及历史数据污染', function (): void {
    $roundA = EvidenceReport::newRoundId();
    $roundB = EvidenceReport::newRoundId();
    $label = 'v218scope' . bin2hex(random_bytes(4));
    // 特殊字符必须进入 input_json，但不得影响 round_id 精确匹配。
    $weird = '<script>"\'&%_\\';
    $familyId = (int) Db::value('SELECT id FROM families LIMIT 1');
    $userId = (int) Db::value('SELECT id FROM users LIMIT 1');
    check($familyId > 0 && $userId > 0, '测试库需要 demo family/user');

    $ids = [];
    $insert = static function (string $roundId, string $status) use ($label, $weird, $familyId, $userId, &$ids): void {
        $ids[] = (int) Db::insert('ai_workflows', [
            'family_id' => $familyId,
            'workflow_type' => 'v218_scope_test',
            'status' => $status,
            'idempotency_key' => hash('sha256', 'v218-scope-' . bin2hex(random_bytes(16))),
            'input_json' => json_encode(['label' => $label, 'weird' => $weird, 'round_id' => $roundId], JSON_UNESCAPED_UNICODE),
            'created_by' => $userId,
            'round_id' => $roundId,
        ]);
    };
    try {
        $insert($roundA, 'completed');
        $insert($roundA, 'failed');
        $insert($roundB, 'completed');
        $insert('', 'completed'); // 历史数据：round_id 为空但标签相同

        $scopedA = Db::fetchAll('SELECT status FROM ai_workflows WHERE round_id = ?', [$roundA]);
        $scopedB = Db::fetchAll('SELECT status FROM ai_workflows WHERE round_id = ?', [$roundB]);
        check(count($scopedA) === 2, '本轮必须严格为 2 条：' . count($scopedA));
        check(count($scopedB) === 1, '其他轮次不得混入本轮：' . count($scopedB));
        $weirdRow = Db::fetch('SELECT input_json FROM ai_workflows WHERE round_id = ? LIMIT 1', [$roundA]);
        check(is_array($weirdRow) && (json_decode((string) $weirdRow['input_json'], true)['weird'] ?? null) === $weird,
            '特殊字符应原样保存且不影响轮次身份');
        $likeCount = (int) Db::value('SELECT COUNT(*) FROM ai_workflows WHERE input_json LIKE ?', ['%' . $label . '%']);
        check($likeCount >= 4, 'LIKE 会把历史与相似标签一并命中，不可用于轮次统计：' . $likeCount);
        $completedA = (int) Db::value("SELECT COUNT(*) FROM ai_workflows WHERE round_id = ? AND status = 'completed'", [$roundA]);
        check($completedA === 1, '完成数必须限定本轮：' . $completedA);
    } finally {
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            Db::query('DELETE FROM ai_workflows WHERE id IN (' . $marks . ')', $ids);
        }
    }
});

test('V218-D：并发轮次各自隔离，互不统计对方数据', function (): void {
    $roundA = EvidenceReport::newRoundId();
    $roundB = EvidenceReport::newRoundId();
    $template = <<<'PHP'
define('BASE_PATH', '%%BASE%%');
require '%%BOOTSTRAP%%';
$u = (int) \App\Core\Db::value('SELECT id FROM users LIMIT 1');
$f = (int) \App\Core\Db::value('SELECT id FROM families LIMIT 1');
for ($i = 0; $i < 12; $i++) {
    \App\Core\Db::insert('ai_workflows', [
        'family_id' => $f, 'workflow_type' => 'v218_concurrent', 'status' => 'completed',
        'idempotency_key' => hash('sha256', bin2hex(random_bytes(16))),
        'input_json' => '{}', 'created_by' => $u, 'round_id' => '%%ROUND%%',
    ]);
}
PHP;
    $bootstrap = BASE_PATH . '/app/bootstrap.php';
    // 同时启动两个独立进程，模拟并发轮次写入。
    $handles = [];
    foreach ([$roundA, $roundB] as $roundId) {
        $code = str_replace(['%%BASE%%', '%%BOOTSTRAP%%', '%%ROUND%%'], [BASE_PATH, $bootstrap, $roundId], $template);
        $handles[] = proc_open([PHP_BINARY, '-r', $code], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    }
    foreach ($handles as $handle) {
        check(is_resource($handle), '无法启动并发轮次进程');
    }
    foreach ($handles as $handle) {
        check(proc_close($handle) === 0, '并发轮次进程退出码非 0');
    }
    try {
        $a = (int) Db::value('SELECT COUNT(*) FROM ai_workflows WHERE round_id = ?', [$roundA]);
        $b = (int) Db::value('SELECT COUNT(*) FROM ai_workflows WHERE round_id = ?', [$roundB]);
        check($a === 12 && $b === 12, '并发轮次必须各自精确 12 条，实际 A=' . $a . ' B=' . $b);
        $cross = (int) Db::value('SELECT COUNT(*) FROM ai_workflows WHERE round_id = ? AND workflow_type <> ?', [$roundA, 'v218_concurrent']);
        check($cross === 0, '不得统计其他类型/轮次任务');
    } finally {
        $marks = implode(',', array_fill(0, 2, '?'));
        Db::query('DELETE FROM ai_workflows WHERE round_id IN (' . $marks . ')', [$roundA, $roundB]);
    }
});

test('V218-E：进程身份无法确认时禁止发信号，PID 复用/身份篡改必须拒绝', function (): void {
    $script = realpath(BASE_PATH . '/tests/concurrency/workflow-load-worker.php');
    $script = is_string($script) ? $script : BASE_PATH . '/tests/concurrency/workflow-load-worker.php';
    $roundId = EvidenceReport::newRoundId();
    $fingerprint = WorkerCrashInjection::procFingerprint(getmypid());
    check(is_array($fingerprint) && ($fingerprint['starttime'] ?? '') !== '', '应能读取当前进程指纹');
    $base = [
        'worker_id' => 'v214-load-3-v218-test', 'pid' => getmypid(), 'script' => $script,
        'round_tag' => 'v218-test', 'round_id' => $roundId,
        'proc_starttime' => $fingerprint['starttime'], 'boot_id' => $fingerprint['boot_id'],
    ];
    // 注册表损坏
    check(WorkerCrashInjection::readRegistry(sys_get_temp_dir() . '/v218-no-such-registry-' . bin2hex(random_bytes(4))) === [], '损坏/缺失注册表应返回空数组');
    // 错误 PID、错误脚本、错误标签、错误 round_id、PID 复用（starttime 不匹配）
    foreach ([
        ['pid' => 99999999],
        ['script' => '/no/such/workflow-load-worker.php'],
        ['round_tag' => 'other-tag'],
        ['round_id' => EvidenceReport::newRoundId()],
        ['proc_starttime' => '0'],
        ['boot_id' => 'stale-boot-id'],
    ] as $mutation) {
        $bad = array_merge($base, $mutation);
        check(WorkerCrashInjection::verifyIdentity($bad, $script, 'v218-test', $roundId) === false,
            '身份不匹配必须拒绝：' . implode('=', array_keys($mutation)) . '=' . implode('=', array_values($mutation)));
    }
    // 身份不可信时不得发送终止信号
    $bad = array_merge($base, ['pid' => 99999999]);
    $result = WorkerCrashInjection::signalAndWait($bad, $script, 'v218-test', 1, $roundId);
    check($result['status'] === 'FAIL' && ($result['signal_sent'] ?? true) === false, '身份不可信时注入必须 FAIL 且不发信号');
    // 租约未过期与已过期的判定
    check(WorkerCrashInjection::leaseIsExpired(date(DATE_ATOM, time() + 600), time()) === false, '未来租约不得视为已过期');
    check(WorkerCrashInjection::leaseIsExpired(date(DATE_ATOM, time() - 10), time()) === true, '过期租约必须识别');
    check(WorkerCrashInjection::leaseIsExpired(null, time()) === false, '无租约不得视为已过期');
});

test('V218-F：崩溃恢复终态一致性拒绝重复终态与永久 processing', function (): void {
    $familyId = (int) Db::value('SELECT id FROM families LIMIT 1');
    $userId = (int) Db::value('SELECT id FROM users LIMIT 1');
    check($familyId > 0 && $userId > 0, '测试库需要 demo family/user');
    $ids = [];
    try {
        $workflowId = (int) Db::insert('ai_workflows', [
            'family_id' => $familyId, 'workflow_type' => 'v218_invariant_test', 'status' => 'completed',
            'idempotency_key' => hash('sha256', bin2hex(random_bytes(16))),
            'input_json' => '{}', 'created_by' => $userId, 'round_id' => EvidenceReport::newRoundId(),
        ]);
        $ids[] = $workflowId;
        foreach (['completed', 'failed'] as $status) {
            Db::insert('ai_workflow_status_history', [
                'workflow_id' => $workflowId, 'from_status' => 'processing', 'to_status' => $status,
                'worker_id' => 'v218-test', 'note' => 'test',
            ]);
        }
        $r = WorkerCrashInjection::inspectFinalInvariants($workflowId);
        check($r['status'] === 'FAIL' && $r['terminal_transitions'] >= 2, '重复终态必须 FAIL');

        $workflowId2 = (int) Db::insert('ai_workflows', [
            'family_id' => $familyId, 'workflow_type' => 'v218_invariant_test', 'status' => 'processing',
            'idempotency_key' => hash('sha256', bin2hex(random_bytes(16))),
            'input_json' => '{}', 'created_by' => $userId, 'round_id' => EvidenceReport::newRoundId(),
            'lease_until' => date('Y-m-d H:i:s', time() - 60),
        ]);
        $ids[] = $workflowId2;
        $r2 = WorkerCrashInjection::inspectFinalInvariants($workflowId2);
        check($r2['status'] === 'FAIL' && $r2['stuck_processing'] >= 1, '过期仍 processing 必须 FAIL');
    } finally {
        foreach ($ids as $id) {
            Db::query('DELETE FROM ai_workflow_status_history WHERE workflow_id = ?', [$id]);
        }
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            Db::query('DELETE FROM ai_workflows WHERE id IN (' . $marks . ')', $ids);
        }
    }
});

test('V218-G：非 GitHub Actions 环境不得生成本地 CI 证据', function (): void {
    $dir = sys_get_temp_dir() . '/v218-ci-refusal-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    try {
        $out = $dir . '/evidence.json';
        $cmd = 'env -u GITHUB_ACTIONS -u GITHUB_RUN_ID -u GITHUB_SHA '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/bin/ci-evidence.php')
            . ' --job=tests --job-id=local --php=8.4 --database=mysql:8.4'
            . ' --evidence-name=php84-mysql84 --out=' . escapeshellarg($out) . ' 2>&1';
        $lines = [];
        $code = 0;
        exec($cmd, $lines, $code);
        check($code !== 0, '非云端环境生成证据必须非零退出');
        check(!is_file($out), '非云端环境不得写出证据文件：' . implode(' ', $lines));
    } finally {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

test('V218-H：门禁三种判定不可降级，CONDITIONAL_GO 不得 production_ready', function (): void {
    $pass = static fn (): array => ['status' => 'PASS', 'detail' => 'ok'];
    $all = [
        'version_identity' => $pass(), 'source_identity' => $pass(), 'release_sha_binding' => $pass(),
        'clean_worktree' => $pass(), 'migration_status' => $pass(), 'four_matrix_ci' => $pass(),
        'capacity_long_running' => $pass(), 'worker_crash_recovery' => $pass(), 'backup_restore' => $pass(),
        'production_window' => $pass(),
    ];
    check(ReleaseIdentity::verdict($all)['verdict'] === 'GO', '全通过应 GO');
    $conditional = $all;
    $conditional['production_window'] = ['status' => 'NOT_VERIFIED', 'detail' => '未执行'];
    $v = ReleaseIdentity::verdict($conditional);
    check($v['verdict'] === 'CONDITIONAL_GO' && $v['production_ready'] === false, 'CONDITIONAL_GO 不得生产放行');
    foreach ([
        'four_matrix_ci', 'capacity_long_running', 'worker_crash_recovery', 'backup_restore', 'release_sha_binding',
    ] as $key) {
        $noGo = $all;
        $noGo[$key] = ['status' => 'NOT_VERIFIED', 'detail' => '证据缺失'];
        check(ReleaseIdentity::verdict($noGo)['verdict'] === 'NO_GO', $key . ' 缺失应 NO_GO');
    }
});

test('V218-I：版本身份与源码一致，其他版本必须拒绝', function (): void {
    $sources = ReleaseIdentity::versionSources(BASE_PATH);
    check($sources['all_present'] === true && $sources['all_equal'] === true, '三个版本来源必须一致');
    check(ReleaseIdentity::validateVersion(APP_VERSION, $sources)['status'] === 'PASS', '目标版本与源码一致应 PASS');
    foreach (['v2.1.7', 'v9.9.9', '2.1.8'] as $bad) {
        if ($bad === APP_VERSION) {
            continue;
        }
        check(ReleaseIdentity::validateVersion($bad, $sources)['status'] === 'FAIL', '版本不一致应 FAIL：' . $bad);
    }
});
