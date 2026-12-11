#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 存储池健康巡检（v2.8）。
 *
 * 对每个 active/draining 后端执行一次真实 PUT + DELETE 探针，
 * 验证密钥同时具备读写权限，结果写回 storage_backends.last_health_*。
 *
 * 用法：
 *   php bin/storage-backend-health.php            # 巡检全部可用后端
 *   php bin/storage-backend-health.php --json     # 机器可读输出
 *   php bin/storage-backend-health.php --active-only
 *
 * 退出码：全部健康 0；任一失败 1；无后端 0（不视为故障）。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Audit;
use App\Core\Db;
use App\Services\StorageBackendService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['json', 'active-only', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "用法: php bin/storage-backend-health.php [--json] [--active-only]\n");
    exit(0);
}

$json = isset($options['json']);
$statuses = isset($options['active-only']) ? ['active'] : ['active', 'draining'];
$placeholders = implode(',', array_fill(0, count($statuses), '?'));
$rows = Db::fetchAll(
    "SELECT id, name, provider, status FROM storage_backends
     WHERE status IN ({$placeholders}) ORDER BY priority ASC, id ASC",
    $statuses
);

$results = [];
$failed = 0;
foreach ($rows as $row) {
    $result = StorageBackendService::test((int) $row['id']);
    $ok = $result['status'] === 'healthy';
    if (!$ok) {
        $failed++;
    }
    $results[] = [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'provider' => (string) $row['provider'],
        'status' => (string) $row['status'],
        'health' => $result['status'],
        'message' => $result['message'],
    ];
    Audit::log('storage.backend_health', 'storage_backend', (int) $row['id'], [
        'health' => $result['status'],
        'message' => mb_substr((string) $result['message'], 0, 300),
    ]);
}

if ($json) {
    fwrite(STDOUT, json_encode([
        'checked' => count($results),
        'failed' => $failed,
        'backends' => $results,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
} else {
    if ($results === []) {
        fwrite(STDOUT, "没有需要巡检的存储后端\n");
    }
    foreach ($results as $r) {
        fwrite(STDOUT, sprintf(
            "%s #%d %s [%s] %s\n",
            $r['health'] === 'healthy' ? 'PASS' : 'FAIL',
            $r['id'],
            $r['name'],
            $r['provider'],
            $r['message']
        ));
    }
    fwrite(STDOUT, sprintf("巡检完成：%d 个后端，失败 %d 个\n", count($results), $failed));
}

exit($failed > 0 ? 1 : 0);
