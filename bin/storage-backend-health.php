#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 存储池健康巡检 + 探针残留治理（v2.8）。
 *
 * 巡检链路：PUT -> HEAD -> GET(长度+SHA-256) -> DELETE 确认。
 * - active 后端执行完整读写探针；
 * - draining 后端只做只读探测（不制造新对象）；
 * - disabled 后端不探测，健康状态保持 unknown；
 * - 删除失败进入 cleanup_pending，不等于健康。
 *
 * 用法：
 *   php bin/storage-backend-health.php                  # 巡检全部可用后端
 *   php bin/storage-backend-health.php --json
 *   php bin/storage-backend-health.php --active-only
 *   php bin/storage-backend-health.php --cleanup-probes            # 残留清理 dry-run
 *   php bin/storage-backend-health.php --cleanup-probes --apply    # 真实清理
 *   php bin/storage-backend-health.php --cleanup-probes --backend=2 --apply
 *
 * 退出码：0 全部健康且无待清理；1 存在非健康状态；2 参数错误。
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

$options = getopt('', ['json', 'active-only', 'cleanup-probes', 'apply', 'backend::', 'limit::', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "用法: php bin/storage-backend-health.php [--json] [--active-only]\n     php bin/storage-backend-health.php --cleanup-probes [--apply] [--backend=ID] [--limit=100]\n");
    exit(0);
}

$json = isset($options['json']);
$backendId = (int) ($options['backend'] ?? 0);
$limit = max(1, min(500, (int) ($options['limit'] ?? 100)));

if (isset($options['cleanup-probes'])) {
    $apply = isset($options['apply']);
    $ids = $backendId > 0
        ? [$backendId]
        : array_map(static fn (array $row): int => (int) $row['id'], Db::fetchAll('SELECT id FROM storage_backends ORDER BY id'));
    $report = [];
    $failed = 0;
    foreach ($ids as $id) {
        $result = StorageBackendService::cleanupProbeResidue($id, $apply, $limit);
        $failed += $result['failed'];
        $report[] = ['backend_id' => $id] + $result;
    }
    $payload = ['mode' => $apply ? 'apply' : 'dry-run', 'backends' => $report, 'failed' => $failed];
    if ($json) {
        fwrite(STDOUT, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    } else {
        foreach ($report as $item) {
            fwrite(STDOUT, sprintf(
                "backend #%d：候选 %d，删除 %d，失败 %d%s\n",
                $item['backend_id'],
                $item['candidates'],
                $item['deleted'],
                $item['failed'],
                $apply ? '' : '（dry-run，未删除）'
            ));
        }
    }
    exit($failed > 0 ? 1 : 0);
}

$statuses = isset($options['active-only']) ? ['active'] : ['active', 'draining'];
$placeholders = implode(',', array_fill(0, count($statuses), '?'));
$rows = Db::fetchAll(
    "SELECT id, name, provider, status FROM storage_backends
     WHERE status IN ({$placeholders}) ORDER BY priority ASC, id ASC",
    $statuses
);

$results = [];
$failed = 0;
$counts = ['healthy' => 0, 'degraded' => 0, 'unhealthy' => 0, 'cleanup_pending' => 0, 'unknown' => 0, 'failed' => 0];
foreach ($rows as $row) {
    $result = StorageBackendService::test((int) $row['id']);
    $health = (string) $result['status'];
    $counts[$health] = ($counts[$health] ?? 0) + 1;
    $ok = $health === 'healthy';
    if (!$ok) {
        $failed++;
    }
    $results[] = [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'provider' => (string) $row['provider'],
        'status' => (string) $row['status'],
        'health' => $health,
        'mode' => (string) ($result['mode'] ?? ''),
        'probe_key' => (string) ($result['probe_key'] ?? ''),
        'message' => (string) $result['message'],
    ];
    Audit::log('storage.backend_health', 'storage_backend', (int) $row['id'], [
        'health' => $health,
        'mode' => (string) ($result['mode'] ?? ''),
        'message' => mb_substr((string) $result['message'], 0, 300),
    ]);
}

if ($json) {
    fwrite(STDOUT, json_encode([
        'checked' => count($results),
        'failed' => $failed,
        'counts' => $counts,
        'backends' => $results,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
} else {
    if ($results === []) {
        fwrite(STDOUT, "没有需要巡检的存储后端\n");
    }
    foreach ($results as $r) {
        fwrite(STDOUT, sprintf(
            "%s #%d %s [%s/%s] %s\n",
            $r['health'] === 'healthy' ? 'PASS' : strtoupper($r['health']),
            $r['id'],
            $r['name'],
            $r['provider'],
            $r['status'],
            $r['message']
        ));
    }
    fwrite(STDOUT, sprintf(
        "巡检完成：%d 个后端，健康 %d，非健康 %d（degraded %d / cleanup_pending %d / unhealthy %d / unknown %d）\n",
        count($results),
        $counts['healthy'],
        $failed,
        $counts['degraded'],
        $counts['cleanup_pending'],
        $counts['unhealthy'],
        $counts['unknown']
    ));
}

exit($failed > 0 ? 1 : 0);
