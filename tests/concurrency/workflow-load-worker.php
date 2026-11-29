<?php
declare(strict_types=1);

/**
 * v2.1.4 压力测试 Worker：只连接由环境变量指定的隔离 jidian_test_* 数据库。
 * 用法：DB_DATABASE=jidian_test_v214_load php tests/concurrency/workflow-load-worker.php --id=1 --log=/path/worker-1.jsonl
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\AiWorkflowService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}
$dbName = (string) config('db.database');
if (!preg_match('/^jidian_test(_[a-z0-9_]+)?$/', $dbName)) {
    fwrite(STDERR, '拒绝在非隔离测试库执行压力测试：' . $dbName . "\n");
    exit(1);
}

$options = getopt('', ['id:', 'log:', 'deadline:']);
$workerId = 'v214-load-' . ((string) ($options['id'] ?? '0'));
$logFile = (string) ($options['log'] ?? '');
$deadline = (int) ($options['deadline'] ?? (time() + 600));
if ($logFile === '') {
    fwrite(STDERR, "缺少 --log\n");
    exit(1);
}

$stats = ['claimed' => 0, 'succeeded' => 0, 'failed' => 0, 'idle_cycles' => 0];
while (time() < $deadline) {
    try {
        $claimed = AiWorkflowService::claimStrict($workerId, 1);
    } catch (Throwable $e) {
        file_put_contents($logFile, json_encode([
            'worker' => $workerId, 'event' => 'claim_error',
            'error' => mb_substr($e->getMessage(), 0, 160),
        ]) . "\n", FILE_APPEND);
        break;
    }
    if ($claimed === []) {
        $stats['idle_cycles']++;
        if ($stats['idle_cycles'] >= 15) {
            break;
        }
        usleep(50000);
        continue;
    }
    $stats['idle_cycles'] = 0;
    foreach ($claimed as $task) {
        $start = microtime(true);
        $stats['claimed']++;
        try {
            AiWorkflowService::process((int) $task['id'], $workerId, (int) $task['lock_version']);
            $stats['succeeded']++;
            $event = 'completed';
        } catch (Throwable $e) {
            $stats['failed']++;
            $event = 'failed';
        }
        file_put_contents($logFile, json_encode([
            'worker' => $workerId,
            'event' => $event,
            'workflow_id' => (int) $task['id'],
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
            'error' => $event === 'failed' ? mb_substr($e->getMessage(), 0, 160) : null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
    }
}
file_put_contents($logFile, json_encode(['worker' => $workerId, 'event' => 'stopped'] + $stats) . "\n", FILE_APPEND);
exit(0);
