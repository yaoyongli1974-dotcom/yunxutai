<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\ObjectStorage;
use App\Core\Policy;
use App\Core\Storage;
use RuntimeException;

/**
 * 数字档案统一存储编排（v2.7.1）。
 *
 * 所有档案文件入口（普通上传、分片合并、导入/重试）必须经过本服务，
 * 禁止在 Controller 或单个 Service 中各自拼接“落盘 + 对象存储同步 + 容量记账”。
 *
 * 生命周期：
 *   1. 资源级授权与存储模式校验；
 *   2. 容量预留（storage_reservations，并发安全，幂等键）；
 *   3. 本地落盘（MIME/签名/EXIF 归一化，见 Storage）；
 *   4. 校验实际大小与 SHA-256；
 *   5. 按模式同步远端（local / mirror）；
 *   6. 短事务写入 archive_files + archive_file_processing + Audit；
 *   7. 提交容量预留；任一步失败则回收文件并释放预留。
 */
final class ArchiveStorageService
{
    public const MIRROR_PENDING = 'pending';
    public const MIRROR_SYNCED = 'synced';
    public const REMOTE_LOCAL_ONLY = 'local_only';

    /**
     * 普通表单上传入口。
     *
     * @param array<string,mixed>|null $user
     * @param array<string,mixed> $upload  $_FILES 单项
     * @return array<string,mixed>
     */
    public static function storeUploaded(?array $user, int $archiveId, array $upload, ?string $idempotencyKey = null): array
    {
        $archive = self::archiveForUpload($user, $archiveId);
        $declaredSize = max(1, (int) ($upload['size'] ?? 0));
        $key = $idempotencyKey ?: ('archive:' . $archiveId . ':' . bin2hex(random_bytes(12)));

        EntitlementService::assertCanWrite('family', (int) $archive['family_id'], $declaredSize);
        $reservation = StorageQuotaService::reserve(
            'family',
            (int) $archive['family_id'],
            $declaredSize,
            $key,
            'archive',
            3600,
            $archiveId
        );

        try {
            $stored = Storage::storeArchiveUpload($upload);
            return self::persist($user, $archive, $stored, $key);
        } catch (\Throwable $e) {
            if (empty($reservation['reused'])) {
                StorageQuotaService::releaseReservation($key, 'upload_failed');
            }
            throw $e;
        }
    }

    /**
     * 已落盘临时文件入口（分片合并结果、导入文件、重试）。
     *
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>
     */
    public static function storeFromPath(
        ?array $user,
        int $archiveId,
        string $sourcePath,
        string $originalName,
        string $idempotencyKey,
        int $declaredSize = 0
    ): array {
        $archive = self::archiveForUpload($user, $archiveId);
        $size = $declaredSize > 0 ? $declaredSize : (is_file($sourcePath) ? (int) filesize($sourcePath) : 0);

        EntitlementService::assertCanWrite('family', (int) $archive['family_id'], max(1, $size));
        $reservation = StorageQuotaService::reserve(
            'family',
            (int) $archive['family_id'],
            max(1, $size),
            $idempotencyKey,
            'archive',
            3600,
            $archiveId
        );

        try {
            $stored = Storage::storeArchiveFile($sourcePath, $originalName, false);
            return self::persist($user, $archive, $stored, $idempotencyKey);
        } catch (\Throwable $e) {
            if (empty($reservation['reused'])) {
                StorageQuotaService::releaseReservation($idempotencyKey, 'upload_failed');
            }
            throw $e;
        }
    }

    /**
     * 幂等查询：同一上传键已完成时直接返回原记录，避免重复回调产生重复档案。
     *
     * @return array<string,mixed>|null
     */
    public static function completedResult(string $reservationKey): ?array
    {
        $reservation = StorageQuotaService::reservation($reservationKey);
        if ($reservation === null || (string) $reservation['status'] !== 'committed' || empty($reservation['resource_id'])) {
            return null;
        }
        $file = Db::fetch('SELECT * FROM archive_files WHERE id = ? LIMIT 1', [(int) $reservation['resource_id']]);
        if ($file === null) {
            return null;
        }
        return [
            'id' => (int) $file['id'],
            'disk_path' => (string) $file['storage_key'],
            'original_name' => (string) $file['original_filename'],
            'mime' => (string) $file['mime_type'],
            'size_bytes' => (int) $file['file_size'],
            'sha256' => (string) $file['sha256'],
            'kind' => Storage::kindFromMime((string) $file['mime_type']),
            'storage_driver' => (string) ($file['storage_driver'] ?? 'local'),
            'remote_sync_status' => (string) ($file['remote_sync_status'] ?? 'local_only'),
            'idempotent_replay' => true,
        ];
    }

    /**
     * @param array<string,mixed> $archive
     * @param array<string,mixed> $stored
     * @return array<string,mixed>
     */
    private static function persist(?array $user, array $archive, array $stored, string $reservationKey): array
    {
        $archiveId = (int) $archive['id'];
        $diskPath = (string) $stored['disk_path'];

        // 完整性校验：大小必须与落盘结果一致，SHA-256 必须可复核。
        $abs = Storage::absolute($diskPath);
        if ($abs === null) {
            self::compensate($stored, null);
            throw new RuntimeException('E_STORAGE_VERIFY：落盘文件不可访问');
        }
        $actualSize = (int) filesize($abs);
        if ($actualSize !== (int) $stored['size_bytes'] || $actualSize <= 0) {
            self::compensate($stored, null);
            throw new RuntimeException('E_STORAGE_VERIFY：文件大小与元数据不一致');
        }
        $actualSha = (string) hash_file('sha256', $abs);
        if (!hash_equals((string) $stored['sha256'], $actualSha)) {
            self::compensate($stored, null);
            throw new RuntimeException('E_STORAGE_VERIFY：文件校验和不一致');
        }

        $size = (int) $stored['size_bytes'];
        $backend = null;
        $sync = null;
        if (StorageRouter::hasPool()) {
            $candidates = StorageRouter::candidates($size);
            if ($candidates === []) {
                self::compensate($stored, null);
                throw new RuntimeException('E_STORAGE_POOL_FULL：存储池没有可容纳该文件的容量');
            }
            $fallback = null;
            $fallbackSync = null;
            foreach ($candidates as $candidate) {
                $attempt = Storage::syncMediaResult($diskPath, (string) $stored['mime'], $candidate);
                if ($attempt['remote_sync_status'] !== Storage::REMOTE_PENDING) {
                    $backend = $candidate;
                    $sync = $attempt;
                    break;
                }
                if ($fallbackSync === null) {
                    $fallback = $candidate;
                    $fallbackSync = $attempt;
                }
            }
            if ($sync === null) {
                $backend = $fallback;
                $sync = $fallbackSync;
            }
        } else {
            $sync = Storage::syncMediaResult($diskPath, (string) $stored['mime']);
        }
        $driver = $sync['driver'];
        $remoteStatus = $sync['remote_sync_status'];
        $objectKey = $sync['object_key'];
        $syncError = $sync['error'];
        $backendId = $backend !== null ? (int) $backend['id'] : null;

        try {
            $fileId = Db::transaction(static function () use ($stored, $archiveId, $user, $driver, $remoteStatus, $objectKey, $backendId): int {
                $id = Db::insert('archive_files', [
                    'archive_id' => $archiveId,
                    'storage_key' => $stored['disk_path'],
                    'storage_driver' => $driver,
                    'storage_backend_id' => $backendId,
                    'remote_sync_status' => $remoteStatus,
                    'object_key' => $objectKey,
                    'deletion_status' => 'active',
                    'original_filename' => $stored['original_name'],
                    'mime_type' => $stored['mime'],
                    'file_size' => $stored['size_bytes'],
                    'sha256' => $stored['sha256'],
                    'file_role' => 'original',
                    'processing_status' => 'ready',
                    'original_sha256' => $stored['original_sha256'],
                    'original_size' => $stored['original_size_bytes'],
                    'original_storage_key' => $stored['original_storage_key'],
                    'processed_sha256' => $stored['processed_sha256'],
                    'processing_method' => $stored['processing_method'],
                    'processing_library' => $stored['processing_library'],
                    'processing_params' => $stored['processing_params'],
                    'processed_at' => date('Y-m-d H:i:s'),
                    'original_kept' => $stored['original_kept'] ? 1 : 0,
                    'verified' => 1,
                ]);
                Db::insert('archive_file_processing', [
                    'archive_file_id' => $id,
                    'original_sha256' => $stored['original_sha256'],
                    'processed_sha256' => $stored['processed_sha256'],
                    'original_size' => $stored['original_size_bytes'],
                    'processed_size' => $stored['size_bytes'],
                    'processing_method' => $stored['processing_method'],
                    'processing_library' => $stored['processing_library'],
                    'processing_params' => $stored['processing_params'],
                    'worker_id' => PHP_SAPI === 'cli' ? 'cli' : 'web',
                    'verified' => 1,
                ]);
                Audit::log('archive.file.upload', 'archive_file', $id, [
                    'archive_id' => $archiveId,
                    'sha256' => $stored['sha256'],
                    'original_sha256' => $stored['original_sha256'],
                    'processed_sha256' => $stored['processed_sha256'],
                    'processing_method' => $stored['processing_method'],
                    'storage_driver' => $driver,
                    'remote_sync_status' => $remoteStatus,
                ], $user === null ? 0 : (int) $user['id']);
                return $id;
            });
        } catch (\Throwable $e) {
            // 数据库失败：回收本地与远端，释放预留，禁止“用户看到成功但文件丢失”。
            self::compensate($stored, $remoteStatus === self::MIRROR_SYNCED ? $diskPath : null, $backend);
            throw $e;
        }

        // 预留转正式占用。失败时保留 held 状态，由过期回收兜底；实际用量始终由真实文件重新统计。
        try {
            StorageQuotaService::commitReservation($reservationKey, $fileId);
        } catch (\Throwable $e) {
            error_log('reservation commit failed [' . $reservationKey . ']: ' . $e->getMessage());
            Audit::log('quota.reservation_commit_failed', 'storage_reservation', null, [
                'reservation_key' => $reservationKey,
                'archive_file_id' => $fileId,
            ], $user === null ? 0 : (int) $user['id']);
        }

        return $stored + [
            'id' => $fileId,
            'file_size' => (int) $stored['size_bytes'],
            'deletion_status' => 'active',
            'storage_driver' => $driver,
            'remote_sync_status' => $remoteStatus,
            'object_key' => $objectKey,
            'storage_backend_id' => $backendId,
            'remote_sync_error' => $syncError,
        ];
    }

    /** @param array<string,mixed> $stored */
    private static function compensate(array $stored, ?string $remoteDiskPath, ?array $backend = null): void
    {
        Storage::delete((string) $stored['disk_path']);
        if (!empty($stored['original_storage_key'])) {
            Storage::delete((string) $stored['original_storage_key']);
        }
        if ($remoteDiskPath !== null && ObjectStorage::isEnabled($backend)) {
            try {
                $result = ObjectStorage::deleteObjectResult($remoteDiskPath, $backend);
                if (in_array($result['status'], ['failed', 'unknown'], true)) {
                    error_log('object storage compensation pending [' . $remoteDiskPath . ']: ' . $result['status']);
                }
            } catch (\Throwable $e) {
                error_log('object storage compensation failed [' . $remoteDiskPath . ']: ' . $e->getMessage());
            }
        }
    }

    /**
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>
     */
    private static function archiveForUpload(?array $user, int $archiveId): array
    {
        $archive = ArchiveService::getVisible($user, $archiveId);
        if ($archive === null) {
            throw new HttpException(404, '档案不存在');
        }
        if ((string) ($archive['status'] ?? 'active') === 'deleted') {
            throw new HttpException(409, '档案已删除，不能继续上传');
        }
        Policy::require('archive.upload', ['family_id' => (int) $archive['family_id']], $user);
        $ownership = ResourceOwnershipService::forArchive($archiveId);
        if ($ownership === null || $ownership['orphan_risk']) {
            throw new HttpException(409, '档案归属不完整，无法确定容量与计费主体');
        }
        Storage::assertSupportedMode();
        return $archive;
    }
}
