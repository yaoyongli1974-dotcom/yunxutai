<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\FilePathPolicy;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Storage;
use App\Models\Media;
use App\Models\Memorial;
use RuntimeException;

/**
 * 大文件分片断点续传服务（支持纪念馆媒体与数字档案馆，最大 200 MB）。
 * - 临时分片存放在 storage/uploads/.chunks/{uid}/part_{index}
 * - 支持断点查询已上传分片序号（status）与幂等重传
 * - 合并后严格通过 finfo 真实 MIME 校验与图片签名解码校验，按配额与对象存储配置落库
 */
final class ChunkUploadService
{
    public const DEFAULT_CHUNK_SIZE = 1048576; // 1 MiB

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $input
     * @return array{upload_uid:string,chunk_size:int,total_chunks:int,uploaded_chunks:list<int>}
     */
    public static function init(array $user, string $targetType, int $targetId, array $input): array
    {
        if (!in_array($targetType, ['memorial_media', 'archive_file'], true)) {
            throw new HttpException(422, '不支持的上传目标类型');
        }

        $totalSize = (int) ($input['total_size'] ?? 0);
        $maxBytes = (int) config('uploads.chunk_max_bytes', 209715200);
        if ($totalSize <= 0 || $totalSize > $maxBytes) {
            throw new HttpException(422, '文件大小超出分片上传允许范围（最大 ' . StorageQuotaService::formatBytes($maxBytes) . '）');
        }

        $originalName = mb_substr(basename(trim((string) ($input['filename'] ?? 'upload.bin'))), 0, 200) ?: 'upload.bin';
        $declaredMime = strtolower(trim((string) ($input['mime'] ?? 'application/octet-stream')));

        self::authorizeTarget($user, $targetType, $targetId, $totalSize);

        $chunkSize = max(65536, min(5242880, (int) ($input['chunk_size'] ?? self::DEFAULT_CHUNK_SIZE)));
        $totalChunks = max(1, (int) ceil($totalSize / $chunkSize));
        if ($totalChunks > 500) {
            throw new HttpException(422, '分片数量过多');
        }

        $uid = bin2hex(random_bytes(16));
        $meta = [];
        if ($targetType === 'memorial_media') {
            $kind = (string) ($input['kind'] ?? 'video');
            $visibility = (string) ($input['visibility'] ?? 'visitors');
            if (!in_array($kind, ['photo', 'video', 'audio', 'document'], true)) {
                $kind = 'video';
            }
            if (!in_array($visibility, ['visitors', 'members'], true)) {
                $visibility = 'visitors';
            }
            $meta = [
                'kind' => $kind,
                'visibility' => $visibility,
                'caption' => mb_substr(trim((string) ($input['caption'] ?? '')), 0, 255),
            ];
        }

        $dir = self::chunkDir($uid);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建分片缓存目录');
        }

        Db::insert('chunk_upload_sessions', [
            'upload_uid' => $uid,
            'user_id' => (int) $user['id'],
            'target_type' => $targetType,
            'target_id' => $targetId,
            'original_name' => $originalName,
            'mime' => mb_substr($declaredMime, 0, 120),
            'total_size' => $totalSize,
            'chunk_size' => $chunkSize,
            'total_chunks' => $totalChunks,
            'uploaded_chunks_json' => '[]',
            'meta_json' => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
            'status' => 'uploading',
            'expires_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);

        return [
            'upload_uid' => $uid,
            'chunk_size' => $chunkSize,
            'total_chunks' => $totalChunks,
            'uploaded_chunks' => [],
        ];
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function status(array $user, string $uid): array
    {
        $row = self::loadOwnedSession($user, $uid);
        return [
            'upload_uid' => (string) $row['upload_uid'],
            'status' => (string) $row['status'],
            'total_chunks' => (int) $row['total_chunks'],
            'chunk_size' => (int) $row['chunk_size'],
            'uploaded_chunks' => self::decodeChunks((string) ($row['uploaded_chunks_json'] ?? '[]')),
        ];
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $file
     * @return array{upload_uid:string,chunk_index:int,uploaded_chunks:list<int>}
     */
    public static function uploadPart(array $user, string $uid, int $chunkIndex, array $file): array
    {
        $row = self::loadOwnedSession($user, $uid);
        if ((string) $row['status'] !== 'uploading') {
            throw new HttpException(409, '上传会话已结束或已取消');
        }
        $totalChunks = (int) $row['total_chunks'];
        if ($chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            throw new HttpException(422, '分片序号越界');
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException(422, '分片文件接收失败');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || (!is_uploaded_file($tmp) && !is_file($tmp))) {
            throw new HttpException(422, '无效的分片临时文件');
        }
        $partSize = (int) filesize($tmp);
        if ($partSize <= 0 || $partSize > (int) $row['chunk_size'] + 4096) {
            throw new HttpException(422, '分片体积不合法');
        }

        $dir = self::chunkDir($uid);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('分片目录不可写');
        }
        $dest = $dir . '/part_' . $chunkIndex;
        $bytes = file_get_contents($tmp);
        if ($bytes === false || file_put_contents($dest, $bytes, LOCK_EX) === false) {
            throw new RuntimeException('写入分片文件失败');
        }
        @chmod($dest, 0640);

        $uploaded = Db::transaction(static function () use ($uid, $chunkIndex): array {
            $locked = Db::fetch('SELECT uploaded_chunks_json FROM chunk_upload_sessions WHERE upload_uid = ? LIMIT 1 FOR UPDATE', [$uid]);
            $list = self::decodeChunks((string) ($locked['uploaded_chunks_json'] ?? '[]'));
            if (!in_array($chunkIndex, $list, true)) {
                $list[] = $chunkIndex;
                sort($list);
            }
            Db::update('chunk_upload_sessions', [
                'uploaded_chunks_json' => json_encode($list),
            ], 'upload_uid = ?', [$uid]);
            return $list;
        });

        return [
            'upload_uid' => $uid,
            'chunk_index' => $chunkIndex,
            'uploaded_chunks' => $uploaded,
        ];
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function complete(array $user, string $uid): array
    {
        $row = self::loadOwnedSession($user, $uid);
        if ((string) $row['status'] !== 'uploading') {
            throw new HttpException(409, '上传会话不可合并');
        }

        $totalChunks = (int) $row['total_chunks'];
        $dir = self::chunkDir($uid);
        $mergedTmp = $dir . '/merged.tmp';
        $out = @fopen($mergedTmp, 'wb');
        if ($out === false) {
            throw new RuntimeException('无法创建合并文件');
        }

        $actualSize = 0;
        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $part = $dir . '/part_' . $i;
                if (!is_file($part)) {
                    throw new HttpException(422, "缺少第 {$i} 号分片，请继续断点上传后再合并");
                }
                $bytes = file_get_contents($part);
                if ($bytes === false) {
                    throw new RuntimeException("读取第 {$i} 号分片失败");
                }
                fwrite($out, $bytes);
                $actualSize += strlen($bytes);
            }
        } finally {
            fclose($out);
        }

        if ($actualSize !== (int) $row['total_size']) {
            @unlink($mergedTmp);
            throw new HttpException(422, '合并后文件大小与声明不一致');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($mergedTmp);
        $allowed = (array) config('uploads.allowed', []);
        if (!isset($allowed[$mime])) {
            @unlink($mergedTmp);
            throw new HttpException(422, '不支持的文件类型：' . $mime);
        }
        if (str_starts_with($mime, 'image/')) {
            try {
                FilePathPolicy::assertFileContent($mergedTmp, $mime);
            } catch (HttpException $e) {
                @unlink($mergedTmp);
                throw $e;
            }
        }

        $targetType = (string) $row['target_type'];
        $targetId = (int) $row['target_id'];
        $meta = json_decode((string) ($row['meta_json'] ?? '{}'), true);
        if (!is_array($meta)) {
            $meta = [];
        }

        $resultId = 0;
        if ($targetType === 'memorial_media') {
            // 合并耗时可能跨越配额变化，落库前按真实合并大小再复核一次。
            try {
                StorageQuotaService::assertCanUpload('user', (int) $user['id'], $actualSize);
            } catch (\Throwable $e) {
                @unlink($mergedTmp);
                throw $e;
            }
            $ext = (string) $allowed[$mime];
            $subdir = date('Y/m');
            $finalDir = Storage::uploadsPath($subdir);
            if (!is_dir($finalDir) && !mkdir($finalDir, 0775, true) && !is_dir($finalDir)) {
                @unlink($mergedTmp);
                throw new RuntimeException('无法创建目标目录');
            }
            $finalName = bin2hex(random_bytes(16)) . '.' . $ext;
            $finalAbs = $finalDir . '/' . $finalName;
            if (!rename($mergedTmp, $finalAbs)) {
                @unlink($mergedTmp);
                throw new RuntimeException('移动合并文件失败');
            }
            @chmod($finalAbs, 0640);
            $diskPath = $subdir . '/' . $finalName;

            $kind = self::kindFromMime($mime);
            $expectedKind = (string) ($meta['kind'] ?? $kind);
            if ($kind !== $expectedKind) {
                @unlink($finalAbs);
                throw new HttpException(422, '文件实际类型与所选分类不符');
            }
            $thumb = null;
            $transcoded = null;
            $duration = null;
            if ($kind === 'video') {
                $duration = MediaProcessingService::probeDuration($finalAbs);
                $thumb = MediaProcessingService::extractVideoThumbnail($finalAbs);
                $transcoded = MediaProcessingService::transcodeVideoForMobile($finalAbs);
            }
            $driver = Storage::syncMediaToObjectStorage($diskPath, $mime);
            $resultId = Media::create($targetId, (int) $user['id'], [
                'disk_path' => $diskPath,
                'storage_driver' => $driver,
                'thumbnail_disk_path' => $thumb,
                'transcoded_disk_path' => $transcoded,
                'duration_sec' => $duration,
                'original_name' => (string) $row['original_name'],
                'mime' => $mime,
                'size_bytes' => $actualSize,
            ], $kind, (string) ($meta['visibility'] ?? 'visitors'), (string) ($meta['caption'] ?? ''));
            StorageQuotaService::refreshUsage('user', (int) $user['id']);
        } else {
            $archive = ArchiveService::getVisible($user, $targetId);
            if ($archive === null) {
                @unlink($mergedTmp);
                throw new HttpException(404, '档案不存在');
            }
            try {
                StorageQuotaService::assertCanUpload('family', (int) $archive['family_id'], $actualSize);
            } catch (\Throwable $e) {
                @unlink($mergedTmp);
                throw $e;
            }

            // 与普通档案上传共用同一套落盘、EXIF 清理、原始副本与签名校验流程。
            $stored = Storage::storeArchiveFile($mergedTmp, (string) $row['original_name'], false);
            try {
                $driver = Storage::syncMediaToObjectStorage($stored['disk_path'], $stored['mime']);
                $resultId = Db::transaction(static function () use ($stored, $targetId, $driver, $user, $uid): int {
                    $id = Db::insert('archive_files', [
                        'archive_id' => $targetId,
                        'storage_key' => $stored['disk_path'],
                        'storage_driver' => $driver,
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
                        'archive_id' => $targetId,
                        'sha256' => $stored['sha256'],
                        'original_sha256' => $stored['original_sha256'],
                        'processed_sha256' => $stored['processed_sha256'],
                        'processing_method' => $stored['processing_method'],
                        'upload_uid' => $uid,
                    ], (int) $user['id']);
                    return $id;
                });
            } catch (\Throwable $e) {
                Storage::delete((string) $stored['disk_path']);
                if (!empty($stored['original_storage_key'])) {
                    Storage::delete((string) $stored['original_storage_key']);
                }
                throw $e;
            }
            StorageQuotaService::refreshUsage('family', (int) $archive['family_id']);
        }

        Db::update('chunk_upload_sessions', [
            'status' => 'completed',
            'completed_at' => date('Y-m-d H:i:s'),
        ], 'upload_uid = ?', [$uid]);
        self::removeDir($dir);

        Audit::log('chunk_upload.completed', $targetType, $resultId, [
            'upload_uid' => $uid,
            'size_bytes' => $actualSize,
            'total_chunks' => $totalChunks,
        ], (int) $user['id']);

        return [
            'upload_uid' => $uid,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'record_id' => $resultId,
            'size_bytes' => $actualSize,
        ];
    }

    /** @param array<string,mixed> $user */
    public static function abort(array $user, string $uid): void
    {
        $row = self::loadOwnedSession($user, $uid);
        if ((string) $row['status'] === 'uploading') {
            Db::update('chunk_upload_sessions', ['status' => 'aborted'], 'upload_uid = ?', [$uid]);
            self::removeDir(self::chunkDir($uid));
        }
    }

    /** @param array<string,mixed> $user */
    private static function authorizeTarget(array $user, string $targetType, int $targetId, int $totalSize): void
    {
        if ($targetType === 'memorial_media') {
            $memorial = Memorial::find($targetId);
            if ($memorial === null || !Policy::canView($memorial, $user) || !Policy::canEdit($memorial, $user)) {
                throw new HttpException(404, '纪念馆不存在或无上传权限');
            }
            StorageQuotaService::assertCanUpload('user', (int) $user['id'], $totalSize);
            return;
        }
        $archive = ArchiveService::getVisible($user, $targetId);
        if ($archive === null) {
            throw new HttpException(404, '档案不存在');
        }
        Policy::require('archive.upload', ['family_id' => (int) $archive['family_id']], $user);
        StorageQuotaService::assertCanUpload('family', (int) $archive['family_id'], $totalSize);
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private static function loadOwnedSession(array $user, string $uid): array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $uid) !== 1) {
            throw new HttpException(404, '分片上传会话不存在');
        }
        $row = Db::fetch('SELECT * FROM chunk_upload_sessions WHERE upload_uid = ? LIMIT 1', [$uid]);
        if ($row === null || (int) $row['user_id'] !== (int) $user['id']) {
            throw new HttpException(404, '分片上传会话不存在');
        }
        return $row;
    }

    /** @return list<int> */
    private static function decodeChunks(string $json): array
    {
        $arr = json_decode($json, true);
        if (!is_array($arr)) {
            return [];
        }
        return array_values(array_unique(array_map('intval', $arr)));
    }

    private static function chunkDir(string $uid): string
    {
        return Storage::uploadsPath('.chunks/' . $uid);
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($dir . '/' . $entry);
        }
        @rmdir($dir);
    }

    private static function kindFromMime(string $mime): string
    {
        if (str_starts_with($mime, 'image/')) {
            return 'photo';
        }
        if (str_starts_with($mime, 'video/')) {
            return 'video';
        }
        if (str_starts_with($mime, 'audio/')) {
            return 'audio';
        }
        return 'document';
    }
}
