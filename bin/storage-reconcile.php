#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 存储容量对账（v2.8，只读）。
 *
 * 对比“数据库登记对象”与“远端桶内真实对象”：
 * - orphan_remote：远端存在但数据库没有登记（绝不自动删除）；
 * - missing_remote：数据库登记但远端缺失；
 * - size_mismatch：同 Key 大小不一致；
 * - in_flight：迁移中的对象，单独列出，避免误判为孤儿。
 *
 * 本工具默认只输出报告，不执行任何删除。清理必须人工复核后走专门流程。
 *
 * 用法：
 *   php bin/storage-reconcile.php
 *   php bin/storage-reconcile.php --backend=2 --json
 *   php bin/storage-reconcile.php --output=storage/logs/reconcile-20261212.json
 *   php bin/storage-reconcile.php --strict      # 有差异时退出码 1
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Core\ObjectStorage;
use App\Services\StorageBackendService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['backend::', 'json', 'output::', 'strict', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "用法: php bin/storage-reconcile.php [--backend=ID] [--json] [--output=FILE] [--strict]\n");
    exit(0);
}

$backendId = (int) ($options['backend'] ?? 0);
$strict = isset($options['strict']);
$backends = $backendId > 0
    ? array_filter([StorageBackendService::find($backendId)])
    : StorageBackendService::activeBackends();

$report = [
    'generated_at' => date('c'),
    'mode' => 'read-only',
    'backends' => [],
    'totals' => ['db_objects' => 0, 'db_bytes' => 0, 'remote_objects' => 0, 'remote_bytes' => 0, 'orphan_remote' => 0, 'missing_remote' => 0, 'size_mismatch' => 0],
];

foreach ($backends as $backend) {
    $id = (int) $backend['id'];
    $db = [];
    $archiveRows = Db::fetchAll(
        "SELECT id, storage_key, file_size, sha256, original_storage_key, original_size, original_sha256
         FROM archive_files WHERE storage_backend_id = ? AND deletion_status = 'active'",
        [$id]
    );
    foreach ($archiveRows as $row) {
        $key = ObjectStorage::objectKey((string) $row['storage_key'], $backend);
        $db[$key] = ['type' => 'archive_file:main', 'id' => (int) $row['id'], 'size' => (int) $row['file_size'], 'sha256' => (string) $row['sha256']];
        if (!empty($row['original_storage_key'])) {
            $okey = ObjectStorage::objectKey((string) $row['original_storage_key'], $backend);
            $db[$okey] = ['type' => 'archive_file:original', 'id' => (int) $row['id'], 'size' => (int) $row['original_size'], 'sha256' => (string) ($row['original_sha256'] ?? '')];
        }
    }
    foreach (Db::fetchAll("SELECT id, disk_path, size_bytes FROM media WHERE storage_backend_id = ? AND status <> 'hidden'", [$id]) as $row) {
        $key = ObjectStorage::objectKey((string) $row['disk_path'], $backend);
        $db[$key] = ['type' => 'media', 'id' => (int) $row['id'], 'size' => (int) $row['size_bytes'], 'sha256' => ''];
    }

    $inFlight = [];
    foreach (Db::fetchAll(
        "SELECT target_key FROM storage_object_migrations
         WHERE target_backend_id = ? AND status IN ('pending','source_verified','target_uploaded','target_verified','metadata_committed','source_cleanup_pending','retryable_failed')",
        [$id]
    ) as $row) {
        $inFlight[(string) $row['target_key']] = true;
    }

    $prefix = trim((string) ($backend['object_prefix'] ?? ''), '/');
    $listed = ObjectStorage::listObjects($backend, $prefix, 1000, 20);
    $remote = [];
    foreach ($listed['objects'] as $object) {
        $remote[(string) $object['key']] = (int) $object['size'];
    }

    $orphans = [];
    $missing = [];
    $mismatch = [];
    foreach ($remote as $key => $size) {
        if (!isset($db[$key])) {
            $orphans[] = ['key' => $key, 'size' => $size, 'in_flight' => isset($inFlight[$key])];
            continue;
        }
        if ((int) $db[$key]['size'] !== $size) {
            $mismatch[] = ['key' => $key, 'db_size' => (int) $db[$key]['size'], 'remote_size' => $size, 'type' => $db[$key]['type'], 'id' => $db[$key]['id']];
        }
    }
    foreach ($db as $key => $meta) {
        if (!isset($remote[$key])) {
            $missing[] = ['key' => $key, 'size' => $meta['size'], 'type' => $meta['type'], 'id' => $meta['id'], 'in_flight' => isset($inFlight[$key])];
        }
    }

    $dbBytes = array_sum(array_column($db, 'size'));
    $remoteBytes = array_sum($remote);
    $entry = [
        'backend_id' => $id,
        'name' => (string) $backend['name'],
        'provider' => (string) $backend['provider'],
        'status' => (string) $backend['status'],
        'list_status' => (string) $listed['status'],
        'list_truncated' => (bool) $listed['truncated'],
        'list_error' => $listed['error'],
        'usage' => StorageBackendService::usageBreakdown($id),
        'db_objects' => count($db),
        'db_bytes' => $dbBytes,
        'remote_objects' => count($remote),
        'remote_bytes' => $remoteBytes,
        'orphan_remote' => count($orphans),
        'orphan_remote_bytes' => array_sum(array_column($orphans, 'size')),
        'missing_remote' => count($missing),
        'size_mismatch' => count($mismatch),
        'orphan_remote_sample' => array_slice($orphans, 0, 20),
        'missing_remote_sample' => array_slice($missing, 0, 20),
        'size_mismatch_sample' => array_slice($mismatch, 0, 20),
    ];
    $report['backends'][] = $entry;
    $report['totals']['db_objects'] += count($db);
    $report['totals']['db_bytes'] += $dbBytes;
    $report['totals']['remote_objects'] += count($remote);
    $report['totals']['remote_bytes'] += $remoteBytes;
    $report['totals']['orphan_remote'] += count($orphans);
    $report['totals']['missing_remote'] += count($missing);
    $report['totals']['size_mismatch'] += count($mismatch);
}

$json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
if ($json === false) {
    fwrite(STDERR, "报告序列化失败\n");
    exit(1);
}
if (!empty($options['output'])) {
    $path = (string) $options['output'];
    // 限制写入位置：只允许仓库内 storage/logs 下的相对路径，防止 ../ 覆盖任意文件。
    $logsDir = realpath(BASE_PATH . '/storage/logs');
    $resolved = $path;
    if (!str_starts_with($resolved, '/')) {
        $resolved = BASE_PATH . '/' . $resolved;
    }
    if ($logsDir === false || str_contains($path, '..')) {
        fwrite(STDERR, "报告路径非法：只允许写入 storage/logs 下的文件\n");
        exit(1);
    }
    $realTarget = realpath(dirname($resolved));
    if ($realTarget === false || !str_starts_with($realTarget, $logsDir)) {
        fwrite(STDERR, "报告路径非法：只允许写入 storage/logs 下的文件\n");
        exit(1);
    }
    if (@file_put_contents($resolved, $json . "\n") === false) {
        fwrite(STDERR, "无法写入报告：{$path}\n");
        exit(1);
    }
}
fwrite(STDOUT, $json . "\n");

$anomalies = $report['totals']['orphan_remote'] + $report['totals']['missing_remote'] + $report['totals']['size_mismatch'];
foreach ($report['backends'] as $entry) {
    if ($entry['list_status'] !== 'ok') {
        $anomalies++;
    }
}
if ($strict && $anomalies > 0) {
    exit(1);
}
exit(0);
