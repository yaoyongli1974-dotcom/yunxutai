<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\ObjectStorage;
use App\Core\Storage;

/**
 * 远端同步补偿（v2.8）。
 *
 * 上传时对象存储不可用/超时会以 remote_sync_status=pending 入库；
 * 本服务由 archive-cleanup 定时调用，按文件记录的后端重试“处理后文件 + 原始副本”，
 * 成功置 synced，失败保留 pending，绝不删除本地权威副本。
 */
final class StorageSyncService
{
    /**
     * @return array{scanned:int,synced:int,pending:int,skipped:int}
     */
    public static function retryPending(int $limit = 20): array
    {
        $limit = max(1, min(200, $limit));
        $rows = Db::fetchAll(
            "SELECT * FROM archive_files
             WHERE deletion_status = 'active'
               AND remote_sync_status IN ('pending', 'local_only')
               AND storage_driver = 's3'
             ORDER BY id ASC LIMIT {$limit}"
        );

        $stats = ['scanned' => count($rows), 'synced' => 0, 'pending' => 0, 'skipped' => 0];
        foreach ($rows as $row) {
            $fileId = (int) $row['id'];
            $backendId = (int) ($row['storage_backend_id'] ?? 0);
            $backend = $backendId > 0 ? StorageBackendService::find($backendId) : null;
            if ($backendId > 0 && $backend === null) {
                // 后端记录丢失：保持 pending，等待人工修复，不回退旧配置。
                $stats['skipped']++;
                continue;
            }
            if (!ObjectStorage::isEnabled($backend)) {
                $stats['skipped']++;
                continue;
            }

            $size = (int) $row['file_size'] + (int) ($row['original_size'] ?? 0);
            $key = 'sync:' . $fileId;
            $reserved = false;
            if ($backend !== null) {
                $reserved = self::holdBackend($backend, $key, max(1, $size), $row)
                    && StorageRouter::reserveOn($backendId, $key, max(1, $size));
                if (!$reserved) {
                    $stats['skipped']++;
                    continue;
                }
            }

            try {
                $status = self::syncRow($row, $backend);
                if ($status === 'synced') {
                    $stats['synced']++;
                } else {
                    $stats['pending']++;
                }
            } catch (\Throwable $e) {
                error_log('storage sync retry failed [file_id=' . $fileId . ']: ' . $e->getMessage());
                $stats['pending']++;
            } finally {
                if ($reserved) {
                    Db::query('DELETE FROM storage_reservations WHERE reservation_key = ?', [$key]);
                }
            }
        }
        return $stats;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed>|null $backend
     */
    private static function syncRow(array $row, ?array $backend): string
    {
        $fileId = (int) $row['id'];
        $diskPath = (string) $row['storage_key'];
        $abs = Storage::absolute($diskPath);
        if ($abs === null) {
            Audit::log('storage.sync_missing_local', 'archive_file', $fileId, ['storage_key' => $diskPath]);
            return 'pending';
        }

        $processed = Storage::syncMediaResult($diskPath, (string) $row['mime_type'], $backend);
        $ok = $processed['remote_sync_status'] !== Storage::REMOTE_PENDING;
        $error = $processed['error'];

        $originalKey = (string) ($row['original_storage_key'] ?? '');
        if ($ok && $originalKey !== '') {
            $originalAbs = Storage::absolute($originalKey);
            if ($originalAbs === null) {
                $ok = false;
                $error = 'E_ORIGINAL_MISSING';
            } else {
                try {
                    ObjectStorage::putObject($originalKey, $originalAbs, (string) $row['mime_type'], $backend);
                } catch (\Throwable $e) {
                    $ok = false;
                    $error = $e->getMessage();
                }
            }
        }

        if (!$ok) {
            Audit::log('storage.sync_retry_failed', 'archive_file', $fileId, [
                'backend_id' => $backend !== null ? (int) $backend['id'] : null,
                'error' => mb_substr((string) $error, 0, 300),
            ]);
            return 'pending';
        }

        Db::update('archive_files', [
            'storage_driver' => 's3',
            'storage_backend_id' => $backend !== null ? (int) $backend['id'] : null,
            'remote_sync_status' => 'synced',
            'object_key' => $processed['object_key'],
        ], 'id = ?', [$fileId]);
        Audit::log('storage.sync_recovered', 'archive_file', $fileId, [
            'backend_id' => $backend !== null ? (int) $backend['id'] : null,
            'object_key' => $processed['object_key'],
        ]);
        return 'synced';
    }

    /**
     * 为重试创建一条独立的后端容量预留行（不参与 owner 配额统计）。
     *
     * @param array<string,mixed> $backend
     * @param array<string,mixed> $row
     */
    private static function holdBackend(array $backend, string $key, int $bytes, array $row): bool
    {
        $existing = Db::fetch('SELECT * FROM storage_reservations WHERE reservation_key = ? LIMIT 1', [$key]);
        if ($existing !== null) {
            if ((string) $existing['status'] === 'held') {
                return true;
            }
            Db::query('DELETE FROM storage_reservations WHERE reservation_key = ?', [$key]);
        }
        $archiveId = (int) $row['archive_id'];
        $familyId = (int) (Db::value('SELECT family_id FROM archives WHERE id = ? LIMIT 1', [$archiveId]) ?? 0);
        Db::insert('storage_reservations', [
            'reservation_key' => $key,
            'owner_type' => 'family',
            'owner_id' => $familyId,
            'resource_scope' => 'sync',
            'resource_id' => (int) $row['id'],
            'bytes' => $bytes,
            'status' => 'held',
            'expires_at' => date('Y-m-d H:i:s', time() + 600),
        ]);
        return true;
    }
}
