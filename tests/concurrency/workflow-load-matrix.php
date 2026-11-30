<?php
declare(strict_types=1);

/**
 * v2.1.4 并发容量编排器。必须在隔离 jidian_test_* 库、演示（Mock）Provider 下运行。
 * 用法：DB_DATABASE=jidian_test_v214_load_1 php tests/concurrency/workflow-load-matrix.php --tasks=100 --workers=1 --tag=1w-100
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Release\EvidenceReport;
use App\Services\AiWorkflowService;
use App\Services\FamilyService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}
$dbName = (string) config('db.database');
if (!preg_match('/^jidian_test(_[a-z0-9_]+)?$/', $dbName)) {
    fwrite(STDERR, '拒绝在非隔离测试库执行压力测试：' . $dbName . "\n");
    exit(1);
}
if ((string) config('ai.provider') !== 'demo') {
    fwrite(STDERR, '压力测试只允许 Mock/Demo Provider，当前：' . (string) config('ai.provider') . "\n");
    exit(1);
}

$options = getopt('', ['tasks:', 'workers:', 'tag:', 'deadline:', 'round-id:']);
$tasks = max(1, (int) ($options['tasks'] ?? 100));
$workers = max(1, min(8, (int) ($options['workers'] ?? 1)));
$tag = preg_replace('/[^a-z0-9_-]/i', '', (string) ($options['tag'] ?? ($workers . 'w-' . $tasks))) ?: 'load';
$deadline = (int) ($options['deadline'] ?? (time() + 900));
$scriptStartedAt = microtime(true);

// v2.1.8：每轮使用不可预测的 UUID v4 round_id，绝不依赖可读 tag 作为轮次身份。
$roundId = (string) ($options['round-id'] ?? '');
if ($roundId === '') {
    $roundId = EvidenceReport::newRoundId();
}
if (!EvidenceReport::isUuid($roundId)) {
    fwrite(STDERR, 'round-id 必须是不可预测的 UUID v4：' . $roundId . "\n");
    exit(1);
}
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
$runId = (string) (getenv('GITHUB_RUN_ID') ?: '');
// 崩溃注入轮次：编排器显式声明将被真实 SIGTERM 终止的 Worker；其非零退出码不算测试失败。
// 该声明只放宽 Worker 退出码检查，不替代 WorkerCrashInjection 的独立身份/租约/终态取证。
$expectedCrashId = (string) (getenv('AI_WORKER_EXPECTED_CRASH_ID') ?: '');
$expectedCrashRound = (string) (getenv('AI_WORKER_EXPECTED_CRASH_ROUND') ?: '');
if ($expectedCrashRound !== '' && $expectedCrashRound !== $roundId) {
    $expectedCrashId = '';
}
if ($expectedCrashId !== '' && preg_match('/^\d+$/', $expectedCrashId) !== 1) {
    $expectedCrashId = '';
}

// 精确范围：专用列 round_id 保存不可预测 UUID，使用等值查询；不再依赖 input_json LIKE。
$scopeWhere = 'round_id = ?';
$scopeParam = [$roundId];

$logDir = BASE_PATH . '/storage/logs/v218/rounds/' . $roundId;
if (!is_dir($logDir) && !mkdir($logDir, 0775, true) && !is_dir($logDir)) {
    throw new RuntimeException('无法创建测试日志目录：' . $logDir);
}
foreach (glob($logDir . '/*') ?: [] as $oldFile) {
    if (is_file($oldFile) && !unlink($oldFile)) {
        throw new RuntimeException('无法清理旧的测试日志：' . $oldFile);
    }
}

// ---------- 播种：真实 create() 入口，演示家族 / 演示用户 ----------
$demoRow = Db::fetch("SELECT id FROM users WHERE email = 'demo@example.com' LIMIT 1");
if ($demoRow === null) {
    throw new RuntimeException('隔离测试库缺少演示用户，请先执行 bin/install.php --fresh --demo');
}
$user = ['id' => (int) $demoRow['id']];
$seed = Db::fetch(
    "SELECT fm.family_id AS family_id FROM family_members fm
     WHERE fm.user_id = ? AND fm.status = 'active' AND fm.role IN ('owner','admin') LIMIT 1",
    [$user['id']]
);
$familyId = $seed === null
    ? FamilyService::create($user, 'v214 并发测试家族', 'v214-load-' . $tag)
    : (int) $seed['family_id'];
$seedStart = microtime(true);
for ($i = 0; $i < $tasks; $i++) {
    $newId = AiWorkflowService::create($user, $familyId, 'extract_facts', [
        // tag 仅用于人类可读标签；轮次身份只由 round_id 决定。
        'text' => 'v2.1.8 并发容量测试资料 label=' . $tag . ' #' . $i . '：1990年3月，父亲从北方迁往南方。',
        'round_id' => $roundId,
    ], 'v218-' . $roundId . '-' . $i);
    // 立即绑定轮次身份；该 UPDATE 只影响本轮刚创建的隔离测试任务。
    Db::update('ai_workflows', ['round_id' => $roundId], 'id = ?', [$newId]);
}
$seedSeconds = microtime(true) - $seedStart;
// 播种后按 round_id 精确确定本轮任务 ID 集合；Worker 日志与不变量均按此集合过滤。
$scopedIds = array_fill_keys(
    array_map('intval', array_column(
        Db::fetchAll('SELECT id FROM ai_workflows WHERE ' . $scopeWhere, $scopeParam),
        'id'
    )),
    true
);
if (count($scopedIds) !== $tasks) {
    fwrite(STDERR, '本轮任务数不等于播种数（可能存在轮次污染）：' . count($scopedIds) . ' / ' . $tasks . "\n");
    exit(1);
}

// ---------- 启动真实独立 Worker 进程 ----------
$procs = [];
$workerLogs = [];
$pidFiles = [];
$workerScript = realpath(__DIR__ . '/workflow-load-worker.php');
$workerScript = is_string($workerScript) && $workerScript !== '' ? $workerScript : __DIR__ . '/workflow-load-worker.php';
for ($i = 1; $i <= $workers; $i++) {
    $log = $logDir . '/worker-' . $i . '.jsonl';
    $workerLogs[$i] = $log;
    $pidFiles[$i] = $logDir . '/worker-' . $i . '.pid.json';
    $handle = proc_open(
        [
            PHP_BINARY, $workerScript,
            '--id=' . $i, '--log=' . $log, '--deadline=' . $deadline,
            '--round-tag=' . $tag, '--round-id=' . $roundId, '--pid-file=' . $pidFiles[$i],
        ],
        [1 => ['file', $logDir . '/worker-' . $i . '.stdout', 'a'], 2 => ['file', $logDir . '/worker-' . $i . '.stderr', 'a']],
        $pipes
    );
    if (!is_resource($handle)) {
        throw new RuntimeException('无法启动 Worker ' . $i);
    }
    $procs[$i] = $handle;
}

// ---------- Worker 注册表：必须在监控循环之前写出，供编排器核对真实进程身份 ----------
$registryPath = $logDir . '/worker-registry.json';
$identities = [];
for ($attempt = 0; $attempt < 50; $attempt++) {
    $identities = [];
    foreach ($pidFiles as $pidFile) {
        $raw = is_file($pidFile) ? @file_get_contents($pidFile) : false;
        $identity = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($identity) && isset($identity['worker_id'], $identity['pid'], $identity['script'], $identity['round_tag'])
            && (string) ($identity['round_id'] ?? '') === $roundId
            && is_int($identity['pid'] ?? null) && $identity['pid'] > 0) {
            $identities[] = $identity;
        }
    }
    if (count($identities) === $workers) {
        break;
    }
    usleep(100000);
}
$registryComplete = count($identities) === $workers;
$registry = [
    'round_id' => $roundId,
    'round_tag' => $tag,
    'expected' => $workers,
    'complete' => $registryComplete,
    'written_at' => date(DATE_ATOM),
    'workers' => $identities,
];
file_put_contents($registryPath, (string) json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);

$loadPeak = 0.0;
$rssPeak = 0;
$dbPeak = 0;
$multiProcessingPeak = 0;
while (true) {
    $running = 0;
    foreach ($procs as $handle) {
        $status = proc_get_status($handle);
        if ($status['running']) {
            $running++;
        }
    }
    if ($running === 0) {
        break;
    }
    $load = (float) (explode(' ', (string) @file_get_contents('/proc/loadavg'))[0] ?? 0);
    $loadPeak = max($loadPeak, $load);
    foreach ($procs as $handle) {
        $pid = (int) (proc_get_status($handle)['pid'] ?? 0);
        $stat = $pid > 0 ? (string) @file_get_contents('/proc/' . $pid . '/status') : '';
        if (preg_match('/VmRSS:\s+(\d+)\s+kB/', $stat, $m)) {
            $rssPeak = max($rssPeak, (int) $m[1] * 1024);
        }
    }
    try {
        $statusRow = Db::fetch("SHOW GLOBAL STATUS LIKE 'Threads_connected'");
        if ($statusRow !== null) {
            $dbPeak = max($dbPeak, (int) array_values($statusRow)[1]);
        }
        $multiProcessingPeak = max($multiProcessingPeak, (int) Db::value(
            "SELECT COUNT(*) FROM (SELECT s.workflow_id FROM ai_workflow_steps s
             JOIN ai_workflows w ON w.id = s.workflow_id
             WHERE s.status = 'processing' AND w." . $scopeWhere . "
             GROUP BY s.workflow_id HAVING COUNT(*) > 1) x",
            $scopeParam
        ));
    } catch (Throwable $e) {
        // 采样失败不影响测试结果
    }
    usleep(100000);
}
$exitCodes = [];
foreach ($procs as $i => $handle) {
    $exitCodes[$i] = proc_close($handle);
}

// ---------- 汇总真实指标 ----------
$durations = [];
$errors = [];
$completedEvents = 0;
$failedEvents = 0;
$claimedEvents = 0;
foreach ($workerLogs as $log) {
    foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $row = json_decode($line, true);
        if (!is_array($row) || !isset($scopedIds[(int) ($row['workflow_id'] ?? 0)])) {
            continue;
        }
        if (($row['event'] ?? '') === 'completed') {
            $completedEvents++;
            $durations[] = (int) ($row['duration_ms'] ?? 0);
        } elseif (($row['event'] ?? '') === 'failed') {
            $failedEvents++;
            $errors[] = mb_substr((string) ($row['error'] ?? ''), 0, 120);
        } elseif (($row['event'] ?? '') === 'claimed') {
            $claimedEvents++;
        }
    }
}
sort($durations);
$percentile = static function (array $values, float $p): int {
    if ($values === []) {
        return 0;
    }
    $index = (int) ceil($p / 100 * count($values)) - 1;
    return (int) $values[max(0, min(count($values) - 1, $index))];
};
$sumMs = array_sum($durations);

// 所有不变量与统计只覆盖本轮任务（w.input_json 含本轮 tag），整库累计值单列，避免历史轮次污染。
$multiProcessing = Db::fetchAll(
    "SELECT s.workflow_id, COUNT(*) AS cnt FROM ai_workflow_steps s
     JOIN ai_workflows w ON w.id = s.workflow_id
     WHERE s.status = 'processing' AND w." . $scopeWhere . "
     GROUP BY s.workflow_id HAVING cnt > 1",
    $scopeParam
);
$openOnCompleted = (int) Db::value(
    "SELECT COUNT(*) FROM ai_workflow_steps s JOIN ai_workflows w ON w.id = s.workflow_id
     WHERE w.status = 'completed' AND s.status IN ('queued','processing') AND w." . $scopeWhere,
    $scopeParam
);
$duplicateExecutions = Db::fetchAll(
    "SELECT t.execution_id, COUNT(DISTINCT t.workflow_id, t.step_id) AS cnt
     FROM ai_workflow_step_transitions t JOIN ai_workflows w ON w.id = t.workflow_id
     WHERE t.execution_id IS NOT NULL AND w." . $scopeWhere . "
     GROUP BY t.execution_id HAVING cnt > 1",
    $scopeParam
);
$orphanTerminal = (int) Db::value(
    "SELECT COUNT(*) FROM ai_workflow_steps s JOIN ai_workflows w ON w.id = s.workflow_id
     WHERE s.status IN ('completed','awaiting_review','failed','cancelled') AND w." . $scopeWhere . "
     AND NOT EXISTS (SELECT 1 FROM ai_workflow_step_transitions t WHERE t.step_id = s.id)",
    $scopeParam
);
$multipleWorkersPerWorkflow = (int) Db::value(
    "SELECT COUNT(*) FROM (SELECT t.workflow_id FROM ai_workflow_step_transitions t
     JOIN ai_workflows w ON w.id = t.workflow_id
     WHERE t.new_status = 'processing' AND t.worker_id IS NOT NULL AND w." . $scopeWhere . "
     AND t.workflow_id NOT IN (
         SELECT target_id FROM audit_logs
         WHERE action = 'ai.workflow.lease_expired' AND target_type = 'ai_workflow'
     )
     GROUP BY t.workflow_id HAVING COUNT(DISTINCT t.worker_id) > 1) x",
    $scopeParam
);
$counts = Db::fetch(
    "SELECT SUM(status = 'completed') AS completed, SUM(status = 'failed') AS failed,
            SUM(status = 'processing') AS processing, SUM(status = 'queued') AS queued
     FROM ai_workflows WHERE " . $scopeWhere,
    $scopeParam
) ?? [];
$countsGlobal = Db::fetch(
    "SELECT SUM(status = 'completed') AS completed, SUM(status = 'failed') AS failed,
            SUM(status = 'processing') AS processing, SUM(status = 'queued') AS queued
     FROM ai_workflows"
) ?? [];

$createdTasks = (int) Db::value('SELECT COUNT(*) FROM ai_workflows WHERE ' . $scopeWhere, $scopeParam);
$unfinishedTasks = (int) Db::value(
    'SELECT COUNT(*) FROM ai_workflows WHERE ' . $scopeWhere . " AND status IN ('queued','processing')",
    $scopeParam
);
$scopedStatusCounts = Db::fetch(
    'SELECT status, COUNT(*) AS cnt FROM ai_workflows WHERE ' . $scopeWhere . ' GROUP BY status',
    $scopeParam
) ?? [];
$accountedTasks = $completedEvents + $failedEvents + $unfinishedTasks;
$statsExplanation = [
    'scope' => 'round_id = \'' . $roundId . '\'',
    'created_tasks' => $createdTasks,
    'completed_events' => $completedEvents,
    'failed_events' => $failedEvents,
    'claimed_events' => $claimedEvents,
    'unfinished_queued_processing' => $unfinishedTasks,
    'accounted_tasks' => $accountedTasks,
    'balanced' => $accountedTasks === $createdTasks,
    'scoped_status_counts' => $scopedStatusCounts,
    'explanation' => 'created_tasks 应等于本轮 completed_events + failed_events + 仍处于 queued/processing 的任务数；'
        . 'claimed_events 为领取事件数，可能大于终态事件数（重试/崩溃回收），不作为对账项。',
];

$invariantFailures = [
    'multiple_processing_steps' => count($multiProcessing),
    'multiple_processing_steps_peak_sampled' => $multiProcessingPeak,
    'workflows_claimed_by_multiple_workers' => $multipleWorkersPerWorkflow,
    'open_steps_on_completed_workflows' => $openOnCompleted,
    'duplicate_execution_submissions' => count($duplicateExecutions),
    'terminal_steps_without_history' => $orphanTerminal,
    'illegal_state_audit_rows' => (int) Db::value(
        "SELECT COUNT(*) FROM audit_logs WHERE action = 'ai.workflow.illegal_step_state'
         AND target_id IN (SELECT id FROM ai_workflows WHERE " . $scopeWhere . ')',
        $scopeParam
    ),
];
$failureReasons = [];
foreach ($invariantFailures as $name => $value) {
    if ($value > 0) {
        $failureReasons[] = $name . '=' . $value;
    }
}
$expectedCrashExitCode = null;
foreach ($exitCodes as $workerId => $code) {
    if ((int) $code === 0) {
        continue;
    }
    if ($expectedCrashId !== '' && (string) $workerId === $expectedCrashId) {
        $expectedCrashExitCode = (int) $code;
        continue;
    }
    $failureReasons[] = 'worker_' . $workerId . '_exit_code=' . $code;
}
if (!$registryComplete) {
    $failureReasons[] = 'worker_registry_incomplete';
}
if (!$statsExplanation['balanced']) {
    $failureReasons[] = 'stats_not_balanced';
}
if ($gitCommit === '' || $branch === '') {
    $failureReasons[] = 'git_identity_not_confirmed';
}
$status = $failureReasons === [] ? 'PASS' : 'FAIL';
$finishedAt = microtime(true);

$result = [
    'tool' => 'tests/concurrency/workflow-load-matrix.php',
    'version' => APP_VERSION,
    'git_commit' => $gitCommit,
    'branch' => $branch,
    'run_id' => $runId,
    'round_id' => $roundId,
    'round_tag' => $tag,
    'expected_crash' => $expectedCrashId === ''
        ? null
        : ['worker_id' => $expectedCrashId, 'exit_code' => $expectedCrashExitCode,
           'note' => '编排器显式声明的崩溃注入 Worker；证据必须由 WorkerCrashInjection 独立核对'],
    'generated_at' => date(DATE_ATOM, (int) $finishedAt),
    'test_duration' => round($finishedAt - $scriptStartedAt, 3),
    'status' => $status,
    'failure_reasons' => $failureReasons,
    'tag' => $tag,
    'started_at' => date('c', (int) $scriptStartedAt),
    'finished_at' => date('c', (int) $finishedAt),
    'database' => $dbName,
    'db_version' => (string) Db::value('SELECT VERSION()'),
    'php_version' => PHP_VERSION,
    'provider' => (string) config('ai.provider'),
    'tasks' => $tasks,
    'workers' => $workers,
    'created_tasks' => $createdTasks,
    'claimed_events' => $claimedEvents,
    'seed_seconds' => round($seedSeconds, 3),
    'workflow_counts' => [
        'completed' => (int) ($counts['completed'] ?? 0),
        'failed' => (int) ($counts['failed'] ?? 0),
        'processing' => (int) ($counts['processing'] ?? 0),
        'queued' => (int) ($counts['queued'] ?? 0),
    ],
    'workflow_counts_global' => [
        'completed' => (int) ($countsGlobal['completed'] ?? 0),
        'failed' => (int) ($countsGlobal['failed'] ?? 0),
        'processing' => (int) ($countsGlobal['processing'] ?? 0),
        'queued' => (int) ($countsGlobal['queued'] ?? 0),
    ],
    'task_events' => ['completed' => $completedEvents, 'failed' => $failedEvents, 'claimed' => $claimedEvents],
    'retry_count_total' => (int) Db::value(
        'SELECT COALESCE(SUM(retry_count),0) FROM ai_workflows WHERE ' . $scopeWhere,
        $scopeParam
    ),
    'duration_ms' => [
        'total' => $sumMs,
        'average' => $durations === [] ? 0 : (int) round($sumMs / count($durations)),
        'p50' => $percentile($durations, 50),
        'p95' => $percentile($durations, 95),
        'p99' => $percentile($durations, 99),
        'max' => $durations === [] ? 0 : max($durations),
    ],
    'throughput_tasks_per_second' => $sumMs > 0 ? round($completedEvents * 1000 / $sumMs, 2) : 0,
    'resources' => [
        'load_peak' => round($loadPeak, 2),
        'worker_rss_peak_bytes' => $rssPeak,
        'db_connections_peak' => $dbPeak,
    ],
    'invariants' => $invariantFailures + ['worker_exit_codes' => $exitCodes],
    'errors_sample' => array_slice(array_unique($errors), 0, 10),
    'worker_log_dir' => $logDir,
    'worker_registry' => [
        'path' => $registryPath,
        'complete' => $registryComplete,
        'workers' => $identities,
    ],
    'stats_explanation' => $statsExplanation,
];
try {
    EvidenceReport::write($logDir . '/round-report.json', $result, true);
} catch (Throwable $e) {
    fwrite(STDERR, '报告写入/身份校验失败：' . $e->getMessage() . "\n");
    exit(1);
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
exit($status === 'PASS' ? 0 : 1);
