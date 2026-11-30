<?php
declare(strict_types=1);

/**
 * v2.1.4 压力测试 Worker：只连接由环境变量指定的隔离 jidian_test_* 数据库。
 * v2.1.7：新增 --round-tag / --pid-file，供崩溃注入核对真实进程身份；
 * 空闲时周期性调用既有 recoverExpired()，让被终止 Worker 的租约由既有 API 回收。
 * 用法：DB_DATABASE=jidian_test_v214_load php tests/concurrency/workflow-load-worker.php \
 *   --id=1 --log=/path/worker-1.jsonl --round-tag=v216-long-r2 --pid-file=/path/worker-1.pid.json
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Release\EvidenceReport;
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

$options = getopt('', ['id:', 'log:', 'deadline:', 'round-tag:', 'round-id:', 'pid-file:']);
$id = (string) ($options['id'] ?? '0');
$roundTag = preg_replace('/[^a-z0-9_-]/i', '', (string) ($options['round-tag'] ?? '')) ?? '';
$roundId = (string) ($options['round-id'] ?? '');
if (!EvidenceReport::isUuid($roundId)) {
    fwrite(STDERR, 'Worker 缺少合法 round-id（UUID v4）' . "\n");
    exit(1);
}
// 兼容旧调用：未传 --round-tag 时保持 v214-load-<id> 格式。
$workerId = 'v214-load-' . $id . ($roundTag !== '' ? '-' . $roundTag : '');
$logFile = (string) ($options['log'] ?? '');
$pidFile = (string) ($options['pid-file'] ?? '');
$deadline = (int) ($options['deadline'] ?? (time() + 600));
// 故障注入轮次：空闲 Worker 保持存活至 deadline，以便在崩溃 Worker 租约到期后由既有 API 重新领取。
$keepAlive = getenv('AI_WORKER_KEEP_ALIVE') === '1';
if ($logFile === '') {
    fwrite(STDERR, "缺少 --log\n");
    exit(1);
}

$pid = (int) getmypid();
$script = realpath(__FILE__);
$script = is_string($script) && $script !== '' ? $script : __FILE__;
$startedAt = date(DATE_ATOM);
$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
// 进程指纹：/proc/<pid>/stat 字段 22（starttime）+ 内核 boot_id，用于检测 PID 复用。
$procStartTime = static function (int $pid): ?string {
    $raw = @file_get_contents('/proc/' . $pid . '/stat');
    if (!is_string($raw)) {
        return null;
    }
    $close = strrpos($raw, ')');
    if ($close === false) {
        return null;
    }
    $fields = preg_split('/\s+/', trim(substr($raw, $close + 1))) ?: [];
    return isset($fields[19]) && $fields[19] !== '' ? $fields[19] : null;
};
$bootIdRaw = @file_get_contents('/proc/sys/kernel/random/boot_id');
$bootId = is_string($bootIdRaw) ? trim($bootIdRaw) : '';
$startTime = $procStartTime($pid);
$identityNonce = bin2hex(random_bytes(16));
$append = static function (array $event) use ($logFile, $flags): void {
    file_put_contents($logFile, json_encode($event, $flags) . "\n", FILE_APPEND);
};

// 原子写入身份文件：编排器在启动后立即用它构造 worker-registry.json。
if ($pidFile !== '') {
    $identity = [
        'worker_id' => $workerId,
        'pid' => $pid,
        'script' => $script,
        'round_tag' => $roundTag,
        'round_id' => $roundId,
        'proc_starttime' => $startTime,
        'boot_id' => $bootId,
        'identity_nonce' => $identityNonce,
        'started_at' => $startedAt,
    ];
    $tmp = $pidFile . '.tmp.' . $pid;
    if (@file_put_contents($tmp, (string) json_encode($identity, $flags) . "\n", LOCK_EX) === false
        || !@rename($tmp, $pidFile)) {
        @unlink($tmp);
        fwrite(STDERR, '无法写入 Worker 身份文件：' . $pidFile . "\n");
    }
}
$append([
    'worker' => $workerId,
    'event' => 'started',
    'pid' => $pid,
    'script' => $script,
    'round_tag' => $roundTag,
    'round_id' => $roundId,
    'proc_starttime' => $startTime,
    'boot_id' => $bootId,
    'identity_nonce' => $identityNonce,
    'started_at' => $startedAt,
]);

$stats = ['claimed' => 0, 'succeeded' => 0, 'failed' => 0, 'idle_cycles' => 0, 'lease_recovery_runs' => 0];
while (time() < $deadline) {
    try {
        $claimed = AiWorkflowService::claimStrict($workerId, 1, $roundId !== '' ? $roundId : null);
    } catch (Throwable $e) {
        file_put_contents($logFile, json_encode([
            'worker' => $workerId, 'event' => 'claim_error',
            'error' => mb_substr($e->getMessage(), 0, 160),
        ], $flags) . "\n", FILE_APPEND);
        break;
    }
    if ($claimed === []) {
        $stats['idle_cycles']++;
        // 既有租约恢复 API：空闲时周期性调用，崩溃 Worker 的租约因此可被其他 Worker 回收。
        if ($stats['idle_cycles'] % 10 === 0) {
            try {
                $recovered = AiWorkflowService::recoverExpired();
                $stats['lease_recovery_runs']++;
                $append([
                    'worker' => $workerId,
                    'event' => 'lease_recovery',
                    'expired' => (int) ($recovered['expired'] ?? 0),
                    'requeued' => (int) ($recovered['requeued'] ?? 0),
                    'idle_cycles' => $stats['idle_cycles'],
                    'at' => date(DATE_ATOM),
                ]);
            } catch (Throwable $e) {
                $append([
                    'worker' => $workerId,
                    'event' => 'lease_recovery_error',
                    'error' => mb_substr($e->getMessage(), 0, 160),
                    'at' => date(DATE_ATOM),
                ]);
            }
        }
        if (!$keepAlive && $stats['idle_cycles'] >= 15) {
            break;
        }
        usleep(50000);
        continue;
    }
    $stats['idle_cycles'] = 0;
    foreach ($claimed as $task) {
        $start = microtime(true);
        $stats['claimed']++;
        $append([
            'worker' => $workerId,
            'event' => 'claimed',
            'workflow_id' => (int) $task['id'],
            'lock_version' => (int) $task['lock_version'],
            'pid' => $pid,
            'round_tag' => $roundTag,
            'round_id' => $roundId,
            'proc_starttime' => $startTime,
            'claimed_at' => date(DATE_ATOM),
        ]);
        // 故障注入 fixture：仅 3 号 Worker 的首个任务在 claim 后人为持有 800ms，
        // 让取证脚本能在真实租约生效后、步骤执行前确认在途任务；不修改任何业务 API。
        if ($id === '3' && $stats['claimed'] === 1 && getenv('AI_WORKER_SLOW_FIRST_TASK') === '1') {
            $append([
                'worker' => $workerId,
                'event' => 'simulated_long_task',
                'workflow_id' => (int) $task['id'],
                'at' => date(DATE_ATOM),
            ]);
            usleep(800000);
        }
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
