<?php
declare(strict_types=1);

/**
 * v2.1.7 专项 G：长时间连续容量运行编排器（含真实 Worker 崩溃注入与租约恢复取证）。
 *
 * 不重新实现队列：每轮复用既有 workflow-load-matrix.php（真实 create/claimStrict/process + 独立 Worker 进程）。
 * 用法：DB_DATABASE=jidian_test_v217_long php tests/concurrency/workflow-long-running.php \
 *   --duration=1800 --tasks=1000 --workers=8 --tag=v217-long --crash-injection=require
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Release\EvidenceReport;
use App\Release\WorkerCrashInjection;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}
$dbName = (string) config('db.database');
if (!preg_match('/^jidian_test(_[a-z0-9_]+)?$/', $dbName)) {
    fwrite(STDERR, '拒绝在非隔离测试库执行长时间压测：' . $dbName . "\n");
    exit(1);
}
if ((string) config('ai.provider') !== 'demo') {
    fwrite(STDERR, "长时间压测只允许 Mock/Demo Provider\n");
    exit(1);
}

$options = getopt('', ['duration:', 'tasks:', 'workers:', 'tag:', 'crash-injection:']);
$duration = max(60, (int) ($options['duration'] ?? 1800));
$tasks = max(1, (int) ($options['tasks'] ?? 1000));
$workers = max(1, min(8, (int) ($options['workers'] ?? 8)));
$tag = preg_replace('/[^a-z0-9_-]/i', '', (string) ($options['tag'] ?? 'v217-long')) ?: 'v217-long';
$crashMode = strtolower((string) ($options['crash-injection'] ?? 'require'));
if (!in_array($crashMode, ['require', 'off'], true)) {
    fwrite(STDERR, '--crash-injection 只接受 require 或 off，当前：' . $crashMode . "\n");
    exit(1);
}
$crashRequired = $crashMode === 'require';
$startedAt = time();
$deadline = $startedAt + $duration;

$outDir = BASE_PATH . '/storage/logs/v218/long-running-' . $tag;
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    throw new RuntimeException('无法创建长时间压测日志目录');
}
$runId = (string) (getenv('GITHUB_RUN_ID') ?: '');
$gitCommit = '';
$gitOutput = [];
$gitCode = 0;
@exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse HEAD 2>/dev/null', $gitOutput, $gitCode);
if ($gitCode === 0 && isset($gitOutput[0]) && preg_match('/^[0-9a-f]{40}$/', trim($gitOutput[0])) === 1) {
    $gitCommit = trim($gitOutput[0]);
}
$branch = '';
$gitOutput = [];
$gitCode = 0;
@exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse --abbrev-ref HEAD 2>/dev/null', $gitOutput, $gitCode);
if ($gitCode === 0 && isset($gitOutput[0]) && trim($gitOutput[0]) !== '') {
    $branch = trim($gitOutput[0]);
}

/** @return array<string,mixed>|null */
function loadRoundReport(string $roundId): ?array
{
    $path = BASE_PATH . '/storage/logs/v218/rounds/' . $roundId . '/round-report.json';
    $raw = is_file($path) ? file_get_contents($path) : false;
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : null;
}

/** 从注册表中找到数字 id 匹配的 Worker 记录。 */
function findWorkerById(array $workers, int $numericId): ?array
{
    foreach ($workers as $worker) {
        if (!is_array($worker)) {
            continue;
        }
        $workerId = (string) ($worker['worker_id'] ?? '');
        if (preg_match('/^v214-load-(\d+)(?:-|$)/', $workerId, $m) === 1 && (int) $m[1] === $numericId) {
            return $worker;
        }
    }
    return null;
}

/**
 * 在目标 Worker 的 JSONL 日志中找一个仍在处理的 workflow：有 claimed 事件、尚无 completed/failed，
 * 且数据库状态仍为 processing、locked_by 是该 Worker、该 Worker 尚未推进任何步骤到 processing。
 * 避免误杀已完成任务，也避免重跑时留下两个不同 worker_id 的步骤执行历史。
 */
function findInFlightWorkflow(string $logPath, string $workerId, int $timeoutSeconds = 30): ?int
{
    $start = microtime(true);
    while (true) {
        $claimedIds = [];
        $finishedIds = [];
        foreach (file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (!is_array($row) || (string) ($row['worker'] ?? '') !== $workerId) {
                continue;
            }
            $workflowId = (int) ($row['workflow_id'] ?? 0);
            if ($workflowId <= 0) {
                continue;
            }
            $event = (string) ($row['event'] ?? '');
            if ($event === 'claimed') {
                $claimedIds[$workflowId] = true;
            } elseif ($event === 'completed' || $event === 'failed') {
                $finishedIds[$workflowId] = true;
            }
        }
        foreach (array_keys($claimedIds) as $workflowId) {
            if (isset($finishedIds[$workflowId])) {
                continue;
            }
            try {
                $row = Db::fetch('SELECT status, locked_by FROM ai_workflows WHERE id = ? LIMIT 1', [$workflowId]);
            } catch (Throwable) {
                return null;
            }
            if ($row === null || (string) $row['status'] !== 'processing'
                || (string) ($row['locked_by'] ?? '') !== $workerId) {
                continue;
            }
            // 选一个刚领取、尚未进入步骤执行的任务：这样崩溃后由其他 Worker 重做时，
            // 不会因同一流程步骤留下两个不同 worker_id 的 processing 历史而被误判为重复执行。
            $ownProcessingSteps = (int) Db::value(
                "SELECT COUNT(*) FROM ai_workflow_step_transitions
                 WHERE workflow_id = ? AND new_status = 'processing' AND worker_id = ?",
                [$workflowId, $workerId]
            );
            if ($ownProcessingSteps === 0) {
                return (int) $workflowId;
            }
        }
        if ((microtime(true) - $start) >= $timeoutSeconds) {
            return null;
        }
        usleep(100000);
    }
}

/**
 * 第 2 轮崩溃注入：核对真实进程身份 -> 确认在途任务 -> SIGTERM 并确认退出 -> 取证租约恢复。
 * 任何一步失败都留下完整证据，绝不伪装 PASS。
 *
 * @return array<string,mixed>
 */
function runCrashInjection(string $roundTag, string $roundId, string $scriptPath, string $dbName): array
{
    $logDir = BASE_PATH . '/storage/logs/v218/rounds/' . $roundId;
    $registryPath = $logDir . '/worker-registry.json';
    $evidence = [
        'registry_path' => $registryPath,
        'registry_complete' => false,
        'worker_id' => null,
        'worker_pid' => null,
        'round_tag' => $roundTag,
        'round_id' => $roundId,
        'pid_reuse_detected' => false,
        'crash_injection' => 'FAIL',
        'identity_verified' => false,
        'in_flight_workflow_id' => null,
        'process_exit_confirmed' => false,
        'lease_recovered' => false,
        'reclaimed_by_other_worker' => false,
        'terminal_state_verified' => false,
        'signal' => null,
        'lease_recovery' => null,
        'reason' => null,
    ];
    $fail = static function (string $reason) use (&$evidence): array {
        $evidence['reason'] = $reason;
        return $evidence;
    };

    $start = microtime(true);
    $registry = [];
    while (microtime(true) - $start < 15) {
        $registry = WorkerCrashInjection::readRegistry($registryPath);
        if ($registry !== []) {
            break;
        }
        usleep(100000);
    }
    if ($registry === []) {
        return $fail('worker registry missing or invalid');
    }
    $registryWorkers = is_array($registry['workers'] ?? null) ? $registry['workers'] : [];
    $evidence['registry_complete'] = (bool) ($registry['complete'] ?? false);
    if (!$evidence['registry_complete']) {
        return $fail('worker registry incomplete');
    }
    $worker = findWorkerById($registryWorkers, 3);
    if ($worker === null) {
        return $fail('worker with numeric id 3 not found in registry');
    }
    $evidence['worker_id'] = (string) ($worker['worker_id'] ?? '');
    $evidence['worker_pid'] = (int) ($worker['pid'] ?? 0);
    if (!WorkerCrashInjection::verifyIdentity($worker, $scriptPath, $roundTag, $roundId)) {
        return $fail('worker identity verification failed (round_id / PID fingerprint mismatch)');
    }
    $evidence['identity_verified'] = true;

    $workflowId = findInFlightWorkflow($logDir . '/worker-3.jsonl', $evidence['worker_id'], 30);
    if ($workflowId === null) {
        return $fail('no in-flight workflow observed in worker-3 log');
    }
    $evidence['in_flight_workflow_id'] = $workflowId;

    $signal = WorkerCrashInjection::signalAndWait($worker, $scriptPath, $roundTag, 15, $roundId);
    $evidence['signal'] = $signal;
    $evidence['pid_reuse_detected'] = (bool) ($signal['pid_reuse_detected'] ?? false);
    $evidence['process_exit_confirmed'] = (bool) ($signal['process_exit_confirmed'] ?? false);
    if (($signal['status'] ?? 'FAIL') !== 'PASS') {
        return $fail('SIGTERM / exit confirmation failed: ' . (string) ($signal['reason'] ?? 'unknown'));
    }

    $recovery = WorkerCrashInjection::inspectLeaseRecovery($dbName, $workflowId, $evidence['worker_id'], 120);
    $evidence['lease_recovery'] = $recovery;
    $evidence['lease_recovered'] = (bool) ($recovery['lease_recovered'] ?? false);
    $evidence['reclaimed_by_other_worker'] = (bool) ($recovery['reclaimed_by_other_worker'] ?? false);
    $evidence['terminal_state_verified'] = (bool) ($recovery['terminal_state_verified'] ?? false);
    if (($recovery['status'] ?? 'FAIL') !== 'PASS') {
        return $fail('lease recovery verification failed: ' . (string) ($recovery['reason'] ?? 'unknown'));
    }
    $evidence['crash_injection'] = 'PASS';
    return $evidence;
}

$workerScript = realpath(BASE_PATH . '/tests/concurrency/workflow-load-worker.php');
$workerScript = is_string($workerScript) && $workerScript !== ''
    ? $workerScript
    : BASE_PATH . '/tests/concurrency/workflow-load-worker.php';
$rounds = [];
$roundIdentityMismatch = false;
$workerIdentities = [];
$workerCrashInjection = [
    'mode' => $crashMode,
    'worker_id' => null,
    'worker_pid' => null,
    'round_tag' => null,
    'round_id' => null,
    'pid_reuse_detected' => false,
    'crash_injection' => $crashRequired ? 'FAIL' : 'NOT_EXERCISED',
    'process_exit_confirmed' => false,
    'lease_recovered' => false,
    'reclaimed_by_other_worker' => false,
    'terminal_state_verified' => false,
    'reason' => $crashRequired ? 'round 2 crash injection not executed' : 'disabled via --crash-injection=off',
];
$round = 1;

while (time() < $deadline) {
    $roundTag = $tag . '-r' . $round;
    // 每轮独立 UUID，round tag 仅作标签，绝不参与统计或身份判定。
    $roundId = EvidenceReport::newRoundId();
    $roundStartedAt = time();
    $roundDeadline = min(time() + 300, $deadline);
    $stdout = $outDir . '/round-' . $round . '.stdout';
    $stderr = $outDir . '/round-' . $round . '.stderr';
    $env = getenv();
    $env['DB_DATABASE'] = $dbName;
    $env['AI_PROVIDER'] = 'demo';
    if ($round === 2 && $crashRequired) {
        // 让崩溃 Worker 的租约在 inspectLeaseRecovery 的等待窗口内真实过期（配置下限 60 秒）。
        $env['AI_WORKER_LEASE_SECONDS'] = '60';
        // 其余健康 Worker 保持存活，确保在租约到期后由既有 recoverExpired() 真实重新领取。
        $env['AI_WORKER_KEEP_ALIVE'] = '1';
        // 3 号 Worker 首个任务保持 800ms 在途，供取证脚本确认真实租约归属。
        $env['AI_WORKER_SLOW_FIRST_TASK'] = '1';
        // 显式声明即将被真实终止的 Worker；编排器只豁免其退出码，不伪造崩溃证据。
        $env['AI_WORKER_EXPECTED_CRASH_ID'] = '3';
        $env['AI_WORKER_EXPECTED_CRASH_ROUND'] = $roundId;
    }
    $process = proc_open(
        [
            PHP_BINARY, BASE_PATH . '/tests/concurrency/workflow-load-matrix.php',
            '--tasks=' . $tasks, '--workers=' . $workers,
            '--tag=' . $roundTag, '--round-id=' . $roundId, '--deadline=' . $roundDeadline,
        ],
        [1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($process)) {
        throw new RuntimeException('无法启动第 ' . $round . ' 轮容量编排器');
    }

    $crashEvidence = null;
    if ($round === 2 && $crashRequired) {
        $crashEvidence = runCrashInjection($roundTag, $roundId, $workerScript, $dbName);
        foreach ([
            'worker_id', 'worker_pid', 'round_tag', 'round_id', 'identity_verified', 'pid_reuse_detected', 'crash_injection',
            'process_exit_confirmed', 'lease_recovered', 'reclaimed_by_other_worker',
            'terminal_state_verified', 'reason',
        ] as $key) {
            if (array_key_exists($key, $crashEvidence)) {
                $workerCrashInjection[$key] = $crashEvidence[$key];
            }
        }
        $workerCrashInjection['evidence'] = $crashEvidence;
    }

    $exitCode = proc_close($process);
    $finishedAtRound = time();
    $report = loadRoundReport($roundId);
    if (is_array($report) && (string) ($report['round_id'] ?? '') !== $roundId) {
        fwrite(STDERR, "第 {$round} 轮报告 round_id 不匹配，疑似跨轮次污染\n");
        $roundIdentityMismatch = true;
    }
    if (is_array($report) && (string) ($report['status'] ?? '') !== 'PASS') {
        fwrite(STDERR, "第 {$round} 轮报告状态非 PASS\n");
        $roundIdentityMismatch = true;
    }
    if ($workerIdentities === [] && is_array($report['worker_registry']['workers'] ?? null)) {
        $workerIdentities = $report['worker_registry']['workers'];
    }
    $rounds[] = [
        'round' => $round,
        'tag' => $roundTag,
        'round_id' => $roundId,
        'started_at' => date(DATE_ATOM, $roundStartedAt),
        'finished_at' => date(DATE_ATOM, $finishedAtRound),
        'exit_code' => $exitCode,
        'worker_crash_injected' => $crashEvidence !== null && (bool) ($crashEvidence['process_exit_confirmed'] ?? false),
        'worker_crash_injection' => $crashEvidence,
        'worker_identities' => is_array($report['worker_registry']['workers'] ?? null)
            ? $report['worker_registry']['workers'] : [],
        'report' => $report,
    ];
    fwrite(STDERR, sprintf(
        "第 %d 轮结束：exit=%d completed=%s\n",
        $round,
        $exitCode,
        $report['workflow_counts']['completed'] ?? 'n/a'
    ));

    if ($exitCode !== 0) {
        break;
    }
    $round++;
}

$completed = 0;
$failed = 0;
$claimed = 0;
$p95 = [];
$p99 = [];
$throughput = [];
$allInvariantsOk = true;
$allReportsValid = true;
$allExitCodesZero = true;
$allTaskEventsPresent = true;
$allStatsBalanced = true;
$allRegistriesComplete = true;
$fullRoundPresent = false;
$dbVersions = [];
foreach ($rounds as $entry) {
    $report = $entry['report'] ?? null;
    if (!is_array($report)) {
        $allReportsValid = false;
        continue;
    }
    if ((int) ($report['tasks'] ?? 0) >= 1000 && (int) ($report['workers'] ?? 0) >= 8) {
        $fullRoundPresent = true;
    }
    if ((int) ($entry['exit_code'] ?? -1) !== 0) {
        $allExitCodesZero = false;
    }
    $taskEvents = $report['task_events'] ?? null;
    if (!is_array($taskEvents)
        || !array_key_exists('completed', $taskEvents)
        || !array_key_exists('failed', $taskEvents)
        || !array_key_exists('claimed', $taskEvents)) {
        $allTaskEventsPresent = false;
    }
    if ((bool) ($report['stats_explanation']['balanced'] ?? false) !== true) {
        $allStatsBalanced = false;
    }
    if ((bool) ($report['worker_registry']['complete'] ?? false) !== true) {
        $allRegistriesComplete = false;
    }
    // workflow_counts 是整库累计值；每轮新增量使用 Worker 事件，避免重复计数。
    $completed += (int) ($report['task_events']['completed'] ?? 0);
    $failed += (int) ($report['task_events']['failed'] ?? 0);
    $claimed += (int) ($report['task_events']['claimed'] ?? 0);
    if (isset($report['duration_ms']['p95'])) {
        $p95[] = (int) $report['duration_ms']['p95'];
    }
    if (isset($report['duration_ms']['p99'])) {
        $p99[] = (int) $report['duration_ms']['p99'];
    }
    if (isset($report['throughput_tasks_per_second'])) {
        $throughput[] = (float) $report['throughput_tasks_per_second'];
    }
    if (isset($report['db_version'])) {
        $dbVersions[(string) $report['db_version']] = true;
    }
    $invariants = $report['invariants'] ?? [];
    foreach ([
        'multiple_processing_steps', 'workflows_claimed_by_multiple_workers',
        'open_steps_on_completed_workflows', 'duplicate_execution_submissions',
        'terminal_steps_without_history', 'illegal_state_audit_rows',
    ] as $key) {
        $value = $invariants[$key] ?? null;
        if (is_array($value) ? $value !== [] : (int) $value > 0) {
            $allInvariantsOk = false;
        }
    }
    if ((int) ($invariants['multiple_processing_steps_peak_sampled'] ?? 0) > 0) {
        $allInvariantsOk = false;
    }
}

$finishedAt = time();
$actualDuration = $finishedAt - $startedAt;
$maxP95 = $p95 === [] ? null : max($p95);
$maxP99 = $p99 === [] ? null : max($p99);
$minThroughput = $throughput === [] ? null : min($throughput);
$maxThroughput = $throughput === [] ? null : max($throughput);
$metricsComputable = $maxP95 !== null && $maxP99 !== null
    && $minThroughput !== null && $maxThroughput !== null;

$leaseRecoveryPass = !$crashRequired
    || ((bool) ($workerCrashInjection['lease_recovered'] ?? false)
        && (bool) ($workerCrashInjection['reclaimed_by_other_worker'] ?? false)
        && (bool) ($workerCrashInjection['terminal_state_verified'] ?? false));
$crashInjectionPass = !$crashRequired || ($workerCrashInjection['crash_injection'] ?? 'FAIL') === 'PASS';

$notExercised = [
    '真实 Provider 网络超时（Demo Provider 无网络调用）',
    '生产 Webhook 不可用与真实告警风暴',
    '存储卷不可用时长的真实故障',
    '磁盘空间耗尽的真实故障',
    '系统时间异常',
    'MySQL 8.4（本地仅 MariaDB 11.8.9）',
];
if ($crashRequired) {
    $notExercised[] = 'SIGKILL 强制终止（本测试使用 SIGTERM）';
    $notExercised[] = '租约恢复失败后的告警升级与人工介入路径';
} else {
    $notExercised[] = 'Worker 崩溃注入与租约恢复验证（--crash-injection=off）';
}

$failureReasons = [];
$require = static function (bool $ok, string $reason) use (&$failureReasons): void {
    if (!$ok) {
        $failureReasons[] = $reason;
    }
};
$require($actualDuration >= $duration, '实际时长不足');
$require(count($rounds) >= 2, '有效轮次少于 2');
$require($fullRoundPresent, '缺少完整规模轮次');
$require($allReportsValid, '轮次报告无效');
$require(!$roundIdentityMismatch, '轮次 round_id 不一致或报告状态非 PASS');
$require($allExitCodesZero, '存在非零退出码轮次');
$require($allTaskEventsPresent, '任务事件统计缺失');
$require($allInvariantsOk, '状态机不变量失败');
$require($allStatsBalanced, '轮次统计不平衡');
$require($allRegistriesComplete, 'Worker 注册表不完整');
$require($metricsComputable, '性能指标不可计算');
$require($dbVersions !== [], '缺少数据库版本信息');
$require($gitCommit !== '' && $branch !== '', 'Git 身份不可确认');
$require($leaseRecoveryPass, '租约恢复证据不足');
$require($crashInjectionPass, 'Worker 崩溃注入未通过');
$require(!(bool) ($workerCrashInjection['pid_reuse_detected'] ?? false), '检测到 PID 复用');
$pass = $failureReasons === [];

$summary = [
    'tool' => 'tests/concurrency/workflow-long-running.php',
    'version' => APP_VERSION,
    'target_version' => APP_VERSION,
    'git_commit' => $gitCommit,
    'branch' => $branch,
    'run_id' => $runId,
    'test_duration' => $actualDuration,
    'failure_reasons' => $failureReasons,
    'v218' => true,
    'database' => $dbName,
    'db_versions' => array_keys($dbVersions),
    'php_version' => PHP_VERSION,
    'generated_at' => date(DATE_ATOM, $finishedAt),
    'started_at' => date(DATE_ATOM, $startedAt),
    'finished_at' => date(DATE_ATOM, $finishedAt),
    'requested_duration_seconds' => $duration,
    'actual_duration_seconds' => $actualDuration,
    'tasks_per_round' => $tasks,
    'workers_per_round' => $workers,
    'crash_injection_mode' => $crashMode,
    'rounds' => $rounds,
    'worker_identities' => $workerIdentities,
    'totals' => [
        'completed' => $completed,
        'failed' => $failed,
        'claimed' => $claimed,
        'max_p95_ms' => $maxP95,
        'max_p99_ms' => $maxP99,
        'min_throughput_per_second' => $minThroughput,
        'max_throughput_per_second' => $maxThroughput,
    ],
    'worker_crash_injection' => $workerCrashInjection,
    'all_invariants_ok' => $allInvariantsOk,
    'not_exercised' => $notExercised,
    'status' => $pass ? 'PASS' : 'FAIL',
];
$path = $outDir . '/long-running-report.json';
try {
    EvidenceReport::write($path, $summary, false);
} catch (Throwable $e) {
    fwrite(STDERR, '长时间容量报告写入/身份校验失败：' . $e->getMessage() . "\n");
    exit(1);
}
fwrite(STDOUT, $summary['status'] . ' 长时间容量报告：' . $path . "\n");
exit($summary['status'] === 'PASS' ? 0 : 1);
