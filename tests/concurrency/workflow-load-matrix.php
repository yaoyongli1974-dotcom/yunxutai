<?php
declare(strict_types=1);

/**
 * v2.1.4 并发容量编排器。必须在隔离 jidian_test_* 库、演示（Mock）Provider 下运行。
 * 用法：DB_DATABASE=jidian_test_v214_load_1 php tests/concurrency/workflow-load-matrix.php --tasks=100 --workers=1 --tag=1w-100
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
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

$options = getopt('', ['tasks:', 'workers:', 'tag:', 'deadline:']);
$tasks = max(1, (int) ($options['tasks'] ?? 100));
$workers = max(1, min(8, (int) ($options['workers'] ?? 1)));
$tag = preg_replace('/[^a-z0-9_-]/i', '', (string) ($options['tag'] ?? ($workers . 'w-' . $tasks))) ?: 'load';
$deadline = (int) ($options['deadline'] ?? (time() + 900));
$scriptStartedAt = microtime(true);

// 本轮任务的精确范围：tag 写入 create() 的 input_json；只允许 [a-z0-9_-]，仍需转义 LIKE 通配符。
$escapedTag = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $tag);
$likePattern = '%' . $escapedTag . '%';
$scopeWhere = "input_json LIKE ? ESCAPE '\\\\'";

$logDir = BASE_PATH . '/storage/logs/v214/load-' . $tag;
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
    AiWorkflowService::create($user, $familyId, 'extract_facts', [
        // v2.1.7：tag 写入 input_json，便于用 input_json LIKE '%<tag>%' 精确对账本轮任务。
        'text' => 'v2.1.7 并发容量测试资料 round=' . $tag . ' #' . $i . '：1990年3月，父亲从北方迁往南方。',
    ], 'v214-load-' . $tag . '-' . $i);
}
$seedSeconds = microtime(true) - $seedStart;
// 播种后确定本轮任务 ID 集合，Worker 日志与所有不变量均按此集合过滤，绝不混入历史轮次/整库数据。
$scopedIds = array_fill_keys(
    array_map('intval', array_column(
        Db::fetchAll('SELECT id FROM ai_workflows WHERE ' . $scopeWhere, [$likePattern]),
        'id'
    )),
    true
);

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
            '--round-tag=' . $tag, '--pid-file=' . $pidFiles[$i],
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
        if (is_array($identity) && isset($identity['worker_id'], $identity['pid'], $identity['script'], $identity['round_tag'])) {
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
            [$likePattern]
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
    [$likePattern]
);
$openOnCompleted = (int) Db::value(
    "SELECT COUNT(*) FROM ai_workflow_steps s JOIN ai_workflows w ON w.id = s.workflow_id
     WHERE w.status = 'completed' AND s.status IN ('queued','processing') AND w." . $scopeWhere,
    [$likePattern]
);
$duplicateExecutions = Db::fetchAll(
    "SELECT t.execution_id, COUNT(DISTINCT t.workflow_id, t.step_id) AS cnt
     FROM ai_workflow_step_transitions t JOIN ai_workflows w ON w.id = t.workflow_id
     WHERE t.execution_id IS NOT NULL AND w." . $scopeWhere . "
     GROUP BY t.execution_id HAVING cnt > 1",
    [$likePattern]
);
$orphanTerminal = (int) Db::value(
    "SELECT COUNT(*) FROM ai_workflow_steps s JOIN ai_workflows w ON w.id = s.workflow_id
     WHERE s.status IN ('completed','awaiting_review','failed','cancelled') AND w." . $scopeWhere . "
     AND NOT EXISTS (SELECT 1 FROM ai_workflow_step_transitions t WHERE t.step_id = s.id)",
    [$likePattern]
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
    [$likePattern]
);
$counts = Db::fetch(
    "SELECT SUM(status = 'completed') AS completed, SUM(status = 'failed') AS failed,
            SUM(status = 'processing') AS processing, SUM(status = 'queued') AS queued
     FROM ai_workflows WHERE " . $scopeWhere,
    [$likePattern]
) ?? [];
$countsGlobal = Db::fetch(
    "SELECT SUM(status = 'completed') AS completed, SUM(status = 'failed') AS failed,
            SUM(status = 'processing') AS processing, SUM(status = 'queued') AS queued
     FROM ai_workflows"
) ?? [];

$createdTasks = (int) Db::value('SELECT COUNT(*) FROM ai_workflows WHERE ' . $scopeWhere, [$likePattern]);
$unfinishedTasks = (int) Db::value(
    'SELECT COUNT(*) FROM ai_workflows WHERE ' . $scopeWhere . " AND status IN ('queued','processing')",
    [$likePattern]
);
$scopedStatusCounts = Db::fetch(
    'SELECT status, COUNT(*) AS cnt FROM ai_workflows WHERE ' . $scopeWhere . ' GROUP BY status',
    [$likePattern]
) ?? [];
$accountedTasks = $completedEvents + $failedEvents + $unfinishedTasks;
$statsExplanation = [
    'scope' => 'input_json LIKE \'%' . $tag . '%\'',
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

$result = [
    'tag' => $tag,
    'started_at' => date('c', (int) $scriptStartedAt),
    'finished_at' => date('c'),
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
        [$likePattern]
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
    'invariants' => [
        'multiple_processing_steps' => count($multiProcessing),
        'multiple_processing_steps_peak_sampled' => $multiProcessingPeak,
        'workflows_claimed_by_multiple_workers' => $multipleWorkersPerWorkflow,
        'open_steps_on_completed_workflows' => $openOnCompleted,
        'duplicate_execution_submissions' => count($duplicateExecutions),
        'terminal_steps_without_history' => $orphanTerminal,
        'illegal_state_audit_rows' => (int) Db::value(
            "SELECT COUNT(*) FROM audit_logs WHERE action = 'ai.workflow.illegal_step_state'
             AND target_id IN (SELECT id FROM ai_workflows WHERE " . $scopeWhere . ')',
            [$likePattern]
        ),
        'worker_exit_codes' => $exitCodes,
    ],
    'errors_sample' => array_slice(array_unique($errors), 0, 10),
    'worker_log_dir' => $logDir,
    'worker_registry' => [
        'path' => $registryPath,
        'complete' => $registryComplete,
        'workers' => $identities,
    ],
    'stats_explanation' => $statsExplanation,
];
$json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
file_put_contents(BASE_PATH . '/storage/logs/v214/load-' . $tag . '.json', $json . "\n");
echo $json . "\n";

$bad = $multiProcessing !== [] || $multiProcessingPeak > 0 || $multipleWorkersPerWorkflow > 0
    || $openOnCompleted > 0 || $duplicateExecutions !== []
    || $orphanTerminal > 0 || in_array(1, $exitCodes, true)
    || !$registryComplete; // v2.1.7：注册表不完整时编排器无法核对 Worker 身份
exit($bad ? 1 : 0);
