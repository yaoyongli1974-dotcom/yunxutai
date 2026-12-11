#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 跨后端迁移 / 重平衡（存储池）。
 *
 * 把指定后端上的档案/媒体对象复制到目标后端，校验后更新归属；
 * 默认保留源对象（mirror），加 --delete-source 才在成功后删除源对象。
 *
 * 用法：
 *   php bin/storage-migrate-backends.php --from=1 --to=2              # dry-run
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --apply --limit=50
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --apply --type=archive
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --apply --delete-source
 *
 * 约束：
 * - 只处理 storage_driver='s3' 且 storage_backend_id 明确的行；
 * - 本地文件缺失时跳过并报错，不伪造远端迁移；
 * - PUT 后 HEAD 校验大小，失败不改归属；
 * - 源对象删除失败只记审计，不影响已完成的归属更新。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Audit;
use App\Core\Db;
use App\Core\ObjectStorage;
use App\Core\Storage;
use App\Services\StorageBackendService;
use App\Services\StorageRouter;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['from::', 'to::', 'apply', 'limit::', 'type::', 'delete-source', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "用法: php bin/storage-migrate-backends.php --from=ID --to=ID [--apply] [--limit=50] [--type=all|archive|media] [--delete-source]\n");
    exit(0);
}

$fromId = (int) ($options['from'] ?? 0);
$toId = (int) ($options['to'] ?? 0);
if ($fromId <= 0 || $toId <= 0) {
    fwrite(STDERR, "必须同时提供 --from=ID 与 --to=ID。\n");
    exit(1);
}
if ($fromId === $toId) {
    fwrite(STDERR, "--from 与 --to 不能相同。\n");
    exit(1);
}
$from = StorageBackendService::find($fromId);
$to = StorageBackendService::find($toId);
if ($from === null || $to === null) {
    fwrite(STDERR, "源或目标后端不存在。\n");
    exit(1);
}
if ((string) $to['status'] !== 'active') {
    fwrite(STDERR, "目标后端必须是 active 状态。\n");
    exit(1);
}

$apply = isset($options['apply']);
$limit = max(1, min(500, (int) ($options['limit'] ?? 50)));
$type = strtolower(trim((string) ($options['type'] ?? 'all')));
if (!in_array($type, ['all', 'archive', 'media'], true)) {
    fwrite(STDERR, "--type 仅支持 all|archive|media\n");
    exit(1);
}
$deleteSource = isset($options['delete-source']);

$rows = [];
if ($type === 'all' || $type === 'archive') {
    $rows['archive'] = Db::fetchAll(
        "SELECT id, storage_key, original_storage_key, file_size, original_size
         FROM archive_files
         WHERE storage_backend_id = ? AND storage_driver = 's3' AND deletion_status = 'active'
         ORDER BY id ASC LIMIT {$limit}",
        [$fromId]
    );
}
if ($type === 'all' || $type === 'media') {
    $rows['media'] = Db::fetchAll(
        "SELECT id, disk_path AS storage_key, NULL AS original_storage_key, size_bytes AS file_size, 0 AS original_size
         FROM media
         WHERE storage_backend_id = ? AND storage_driver = 's3' AND status <> 'hidden'
         ORDER BY id ASC LIMIT {$limit}",
        [$fromId]
    );
}

$count = 0;
$bytes = 0;
foreach ($rows as $list) {
    foreach ($list as $row) {
        $count++;
        $bytes += (int) $row['file_size'];
        if (!empty($row['original_storage_key'])) {
            $bytes += (int) $row['original_size'];
        }
    }
}
$toUsed = StorageBackendService::usedBytes($toId);
$toCapacity = $to['capacity_bytes'] === null ? null : (int) $to['capacity_bytes'];

fwrite(STDOUT, json_encode([
    'mode' => $apply ? 'apply' : 'dry-run',
    'from' => ['id' => $fromId, 'name' => $from['name'], 'status' => $from['status']],
    'to' => ['id' => $toId, 'name' => $to['name'], 'used_bytes' => $toUsed, 'capacity_bytes' => $toCapacity],
    'candidates' => $count,
    'candidate_bytes' => $bytes,
    'would_exceed_capacity' => $toCapacity !== null && ($toUsed + $bytes) > $toCapacity,
    'keep_source' => !$deleteSource,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");

if (!$apply) {
    fwrite(STDOUT, "dry-run：未上传、未写库。确认后加 --apply。\n");
    exit(0);
}

$stats = ['migrated' => 0, 'skipped' => 0, 'failed' => 0, 'source_deleted' => 0];

/**
 * @param array<string,mixed> $row
 * @param array<string,mixed> $to
 * @return array{ok:bool,error?:string}
 */
function migrateRow(string $kind, array $row, array $to, string $reservationKey, bool $deleteSource, array $from): array
{
    $sourceKey = (string) $row['storage_key'];
    $abs = Storage::absolute($sourceKey);
    if ($abs === null || !is_file($abs)) {
        return ['ok' => false, 'error' => 'E_LOCAL_MISSING'];
    }
    $size = (int) filesize($abs);
    $targetKey = ObjectStorage::objectKey($sourceKey, $to);
    try {
        ObjectStorage::putObject($sourceKey, $abs, 'application/octet-stream', $to);
        $head = ObjectStorage::headObject($sourceKey, $to);
        if ($head['status'] !== 'exists' || (int) $head['size'] !== $size) {
            return ['ok' => false, 'error' => 'E_TARGET_VERIFY'];
        }
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'E_TARGET_UPLOAD'];
    }

    if (!empty($row['original_storage_key'])) {
        $originalKey = (string) $row['original_storage_key'];
        $originalAbs = Storage::absolute($originalKey);
        if ($originalAbs !== null && is_file($originalAbs)) {
            try {
                ObjectStorage::putObject($originalKey, $originalAbs, 'application/octet-stream', $to);
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => 'E_ORIGINAL_UPLOAD'];
            }
        }
    }

    $table = $kind === 'archive' ? 'archive_files' : 'media';
    $update = ['storage_backend_id' => (int) $to['id'], 'storage_driver' => 's3'];
    if ($kind === 'archive') {
        $update['object_key'] = $targetKey;
        $update['remote_sync_status'] = 'synced';
    }
    Db::update($table, $update, 'id = ? AND storage_backend_id = ?', [(int) $row['id'], (int) $from['id']]);

    $sourceDeleted = false;
    if ($deleteSource) {
        $result = ObjectStorage::deleteObjectResult($sourceKey, $from);
        if ($result['status'] === 'deleted' || $result['status'] === 'not_found') {
            $sourceDeleted = true;
        }
        if (!empty($row['original_storage_key'])) {
            ObjectStorage::deleteObjectResult((string) $row['original_storage_key'], $from);
        }
    }
    Db::query('DELETE FROM storage_reservations WHERE reservation_key = ?', [$reservationKey]);

    Audit::log('storage.backends.migrated', $table, (int) $row['id'], [
        'from_backend' => (int) $from['id'],
        'to_backend' => (int) $to['id'],
        'source_key' => $sourceKey,
        'target_key' => $targetKey,
        'source_deleted' => $sourceDeleted,
    ], 0);

    return ['ok' => true];
}

foreach ($rows as $kind => $list) {
    foreach ($list as $row) {
        $reservationKey = 'migrate:' . $kind . ':' . (int) $row['id'];
        $bytes = (int) $row['file_size'];
        if (!empty($row['original_storage_key'])) {
            $bytes += (int) $row['original_size'];
        }
        Db::query('DELETE FROM storage_reservations WHERE reservation_key = ?', [$reservationKey]);
        Db::insert('storage_reservations', [
            'reservation_key' => $reservationKey,
            'owner_type' => 'family',
            'owner_id' => 0,
            'resource_scope' => 'migration',
            'resource_id' => (int) $row['id'],
            'bytes' => 0,
            'backend_bytes' => $bytes,
            'status' => 'held',
            'expires_at' => date('Y-m-d H:i:s', time() + 900),
        ]);
        if (!StorageRouter::reserveOn($toId, $reservationKey, $bytes)) {
            Db::query('DELETE FROM storage_reservations WHERE reservation_key = ?', [$reservationKey]);
            $stats['skipped']++;
            fwrite(STDOUT, "SKIP {$kind} id={$row['id']} E_TARGET_CAPACITY\n");
            continue;
        }

        $result = migrateRow($kind, $row, $to, $reservationKey, $deleteSource, $from);
        Db::query('DELETE FROM storage_reservations WHERE reservation_key = ?', [$reservationKey]);
        if ($result['ok']) {
            $stats['migrated']++;
            fwrite(STDOUT, "OK {$kind} id={$row['id']}\n");
        } else {
            $stats['failed']++;
            fwrite(STDOUT, "FAIL {$kind} id={$row['id']} {$result['error']}\n");
            Audit::log('storage.backends.migrate_failed', $kind === 'archive' ? 'archive_files' : 'media', (int) $row['id'], [
                'from_backend' => $fromId,
                'to_backend' => $toId,
                'error_code' => $result['error'],
            ], 0);
        }
    }
}

fwrite(STDOUT, json_encode($stats, JSON_UNESCAPED_UNICODE) . "\n");
exit($stats['failed'] > 0 ? 1 : 0);
