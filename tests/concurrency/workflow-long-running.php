<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 G：长时间连续容量运行编排器。
 *
 * 不重新实现队列：每轮复用既有 workflow-load-matrix.php（真实 create/claimStrict/process + 独立 Worker 进程）。
 * 用法：DB_DATABASE=jidian_test_v216_long php tests/concurrency/workflow-long-running.php \
 *   --duration=1800 --tasks=1000 --workers=8 --tag=v216-long
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;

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

$options = getopt('', ['duration:', 'tasks:', 'workers:', 'tag:']);
$duration = max(60, (int) ($options['duration'] ?? 1800));
$tasks = max(1, (int) ($options['tasks'] ?? 1000));
$workers = max(1, min(8, (int) ($options['workers'] ?? 8)));
$tag = preg_replace('/[^a-z0-9_-]/i', '', (string) ($options['tag'] ?? 'v216-long')) ?: 'v216-long';
$startedAt = time();
$deadline = $startedAt + $duration;

$outDir = BASE_PATH . '/storage/logs/v216/long-running-' . $tag;
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    throw new RuntimeException('无法创建长时间压测日志目录');
}

/** @return array<string,mixed>|null */
function loadRoundReport(string $tag): ?array
{
    $path = BASE_PATH . '/storage/logs/v214/load-' . $tag . '.json';
    $raw = is_file($path) ? file_get_contents($path) : false;
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : null;
}

/** 在第 2 轮中途终止 1 个 Worker，验证其余 Worker 继续与租约恢复。 */
function killWorker(string $roundTag): bool
{
    for ($attempt = 0; $attempt < 300; $attempt++) {
        $lines = [];
        exec('pgrep -af "workflow-load-worker.php" 2>/dev/null', $lines);
        foreach ($lines as $line) {
            if (str_contains($line, '--id=3') && str_contains($line, $roundTag) && preg_match('/^\s*(\d+)/', $line, $m) === 1) {
                exec('kill -TERM ' . escapeshellarg($m[1]) . ' 2>/dev/null');
                return true;
            }
        }
        usleep(100000);
    }
    return false;
}

$rounds = [];
$workerCrashInjected = false;
$round = 1;

while (time() < $deadline) {
    $roundTag = $tag . '-r' . $round;
    $roundDeadline = min(time() + 300, $deadline);
    $stdout = $outDir . '/round-' . $round . '.stdout';
    $stderr = $outDir . '/round-' . $round . '.stderr';
    $env = getenv();
    $env['DB_DATABASE'] = $dbName;
    $env['AI_PROVIDER'] = 'demo';
    $process = proc_open(
        [
            PHP_BINARY, BASE_PATH . '/tests/concurrency/workflow-load-matrix.php',
            '--tasks=' . $tasks, '--workers=' . $workers,
            '--tag=' . $roundTag, '--deadline=' . $roundDeadline,
        ],
        [1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($process)) {
        throw new RuntimeException('无法启动第 ' . $round . ' 轮容量编排器');
    }

    $crashResult = null;
    if ($round === 2) {
        $crashResult = killWorker($roundTag);
        $workerCrashInjected = $crashResult;
    }

    $exitCode = proc_close($process);
    $report = loadRoundReport($roundTag);
    $rounds[] = [
        'round' => $round,
        'tag' => $roundTag,
        'exit_code' => $exitCode,
        'worker_crash_injected' => $crashResult,
        'report' => $report,
    ];
    fwrite(STDERR, sprintf("第 %d 轮结束：exit=%d completed=%s\n", $round, $exitCode, $report['workflow_counts']['completed'] ?? 'n/a'));

    if ($exitCode !== 0) {
        break;
    }
    $round++;
}

$completed = 0;
$failed = 0;
$p95 = [];
$p99 = [];
$throughput = [];
$allInvariantsOk = true;
$dbVersions = [];
foreach ($rounds as $entry) {
    $report = $entry['report'] ?? [];
    // workflow_counts 是整库累计值；每轮新增量使用 Worker 事件，避免重复计数。
    $completed += (int) ($report['task_events']['completed'] ?? 0);
    $failed += (int) ($report['task_events']['failed'] ?? 0);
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
    foreach (['multiple_processing_steps', 'workflows_claimed_by_multiple_workers', 'open_steps_on_completed_workflows', 'duplicate_execution_submissions', 'terminal_steps_without_history'] as $key) {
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
$summary = [
    'tool' => 'tests/concurrency/workflow-long-running.php',
    'v216' => true,
    'database' => $dbName,
    'db_versions' => array_keys($dbVersions),
    'php_version' => PHP_VERSION,
    'started_at' => date(DATE_ATOM, $startedAt),
    'finished_at' => date(DATE_ATOM, $finishedAt),
    'requested_duration_seconds' => $duration,
    'actual_duration_seconds' => $finishedAt - $startedAt,
    'tasks_per_round' => $tasks,
    'workers_per_round' => $workers,
    'rounds' => $rounds,
    'totals' => [
        'completed' => $completed,
        'failed' => $failed,
        'max_p95_ms' => $p95 === [] ? null : max($p95),
        'max_p99_ms' => $p99 === [] ? null : max($p99),
        'min_throughput_per_second' => $throughput === [] ? null : min($throughput),
        'max_throughput_per_second' => $throughput === [] ? null : max($throughput),
    ],
    'worker_crash_injection' => $workerCrashInjected,
    'all_invariants_ok' => $allInvariantsOk,
    'not_exercised' => [
        '真实 Provider 网络超时（Demo Provider 无网络调用）',
        '生产 Webhook 不可用与真实告警风暴',
        '存储卷不可用时长的真实故障',
        '磁盘空间耗尽的真实故障',
        '系统时间异常',
        'MySQL 8.4（本地仅 MariaDB 11.8.9）',
    ],
    'status' => (($finishedAt - $startedAt) >= $duration && $allInvariantsOk && $rounds !== []) ? 'PASS' : 'FAIL',
];
$path = $outDir . '/long-running-report.json';
file_put_contents($path, (string) json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
fwrite(STDOUT, $summary['status'] . ' 长时间容量报告：' . $path . "\n");
Db::value('SELECT 1');
exit($summary['status'] === 'PASS' ? 0 : 1);
