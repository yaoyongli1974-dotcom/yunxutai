<?php
declare(strict_types=1);

namespace App\Core;

final class Storage
{
    public static function uploadsPath(string $relative = ''): string
    {
        $base = (string) config('storage.uploads_path');
        return $relative === '' ? $base : $base . '/' . ltrim($relative, '/');
    }

    /**
     * 校验并保存上传文件。返回相对 storage/uploads 的路径与元数据。
     *
     * @return array{disk_path:string, original_name:string, mime:string, size_bytes:int, kind:string}
     */
    public static function storeUpload(array $file, string $expectedKind = 'photo'): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException(422, match ($file['error'] ?? null) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => '文件超过服务器允许的大小',
                UPLOAD_ERR_PARTIAL => '文件上传不完整，请重试',
                default => '文件上传失败',
            });
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new HttpException(422, '无效的上传文件');
        }

        $size = (int) ($file['size'] ?? 0);
        $max = $expectedKind === 'video'
            ? (int) config('uploads.video_max_bytes')
            : (int) config('uploads.max_bytes');
        if ($size <= 0 || $size > $max) {
            throw new HttpException(422, '文件大小超出限制');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmp);
        $allowed = (array) config('uploads.allowed', []);
        if (!isset($allowed[$mime])) {
            throw new HttpException(422, '不支持的文件类型');
        }
        // v2.1.6 专项 D：图片必须同时通过真实签名/解码校验，禁止扩展名伪装与脚本内容。
        if (str_starts_with($mime, 'image/')) {
            FilePathPolicy::assertFileContent($tmp, $mime);
        }

        $kind = self::kindFromMime($mime);
        if ($kind !== $expectedKind && !($expectedKind === 'photo' && $kind === 'photo')) {
            throw new HttpException(422, '文件类型与所属分类不符');
        }

        $extension = $allowed[$mime];
        $subdir = date('Y/m');
        $directory = self::uploadsPath($subdir);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建上传目录');
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $extension;
        $target = $directory . '/' . $filename;
        if (!move_uploaded_file($tmp, $target)) {
            throw new \RuntimeException('保存上传文件失败');
        }
        @chmod($target, 0640);

        return [
            'disk_path' => $subdir . '/' . $filename,
            'original_name' => mb_substr(basename((string) ($file['name'] ?? 'file')), 0, 200),
            'mime' => $mime,
            'size_bytes' => $size,
            'kind' => $kind,
        ];
    }

    /**
     * 数字档案上传：沿用统一 MIME 白名单与随机文件名，返回 SHA-256 供完整性校验。
     * JPEG 在 GD 可用时重编码以清理 EXIF 等敏感元数据；失败时保留原文件而不中断上传。
     *
     * @return array{disk_path:string, original_name:string, mime:string, size_bytes:int, sha256:string, kind:string, original_sha256:string, original_size_bytes:int, original_storage_key:string|null, original_kept:bool, processed_sha256:string, processing_method:string, processing_library:string|null, processing_params:string|null}
     */
    public static function storeArchiveUpload(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException(422, match ($file['error'] ?? null) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => '文件超过服务器允许的大小',
                UPLOAD_ERR_PARTIAL => '文件上传不完整，请重试',
                default => '文件上传失败',
            });
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new HttpException(422, '无效的上传文件');
        }
        if ((int) ($file['size'] ?? 0) <= 0) {
            throw new HttpException(422, '不支持的文件类型');
        }
        return self::storeArchiveFile($tmp, (string) ($file['name'] ?? 'file'), true);
    }

    /**
     * 将已存在的本地文件（如分片合并结果）按档案上传规则落盘并归一化。
     * 与普通上传共用 MIME 白名单、JPEG 原始副本与完整性校验逻辑。
     *
     * @return array{disk_path:string, original_name:string, mime:string, size_bytes:int, sha256:string, kind:string, original_sha256:string, original_size_bytes:int, original_storage_key:string|null, original_kept:bool, processed_sha256:string, processing_method:string, processing_library:string|null, processing_params:string|null}
     */
    public static function storeArchiveFile(string $sourcePath, string $originalName, bool $uploaded = false): array
    {
        if ($sourcePath === '' || !is_file($sourcePath)) {
            throw new HttpException(422, '无效的上传文件');
        }
        $size = (int) filesize($sourcePath);
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($sourcePath);
        $allowed = (array) config('uploads.allowed', []);
        if (!isset($allowed[$mime]) || $size <= 0) {
            throw new HttpException(422, '不支持的文件类型');
        }
        $max = str_starts_with($mime, 'video/')
            ? (int) config('uploads.video_max_bytes')
            : (int) config('uploads.max_bytes');
        if ($size > $max) {
            throw new HttpException(422, '文件大小超出限制');
        }

        $subdir = 'archives/' . date('Y/m');
        $directory = self::uploadsPath($subdir);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建上传目录');
        }
        $target = $directory . '/' . bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
        $moved = $uploaded ? move_uploaded_file($sourcePath, $target) : rename($sourcePath, $target);
        if (!$moved) {
            throw new \RuntimeException('保存上传文件失败');
        }
        @chmod($target, 0640);

        // 先记录用户实际上传字节的哈希，再做任何服务端归一化/重新编码。
        $originalSha256 = (string) hash_file('sha256', $target);
        $originalSize = (int) filesize($target);
        $method = 'none';
        $library = null;
        $params = null;
        $originalStorageKey = null;
        $originalKept = false;

        if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
            $image = @imagecreatefromjpeg($target);
            if ($image === false) {
                @unlink($target);
                throw new HttpException(422, '图片内容无效或已损坏');
            }
            // v2.1.2：原始字节必须可追溯。复制/校验失败即中止整个上传，
            // 禁止继续重新编码覆盖目标文件，避免用户原始文件被永久破坏。
            $originalDir = self::uploadsPath('archives/original/' . date('Y/m'));
            if (!is_dir($originalDir) && !mkdir($originalDir, 0775, true) && !is_dir($originalDir)) {
                @unlink($target);
                throw new \RuntimeException('无法创建原始档案目录，上传已中止');
            }
            $originalPath = $originalDir . '/' . bin2hex(random_bytes(16)) . '.jpg';
            if (!copy($target, $originalPath)) {
                @unlink($target);
                @unlink($originalPath);
                throw new \RuntimeException('保存原始档案副本失败，上传已中止');
            }
            @chmod($originalPath, 0640);
            if (!hash_equals($originalSha256, (string) hash_file('sha256', $originalPath))) {
                @unlink($target);
                @unlink($originalPath);
                throw new \RuntimeException('原始档案副本校验失败，上传已中止');
            }
            $originalStorageKey = 'archives/original/' . date('Y/m') . '/' . basename($originalPath);
            $originalKept = true;
            if (imagejpeg($image, $target, 88) === false) {
                imagedestroy($image);
                @unlink($target);
                self::delete($originalStorageKey);
                throw new \RuntimeException('处理后文件生成失败，上传已中止');
            }
            imagedestroy($image);
            $method = 'jpeg_reencode_gd';
            $library = function_exists('gd_info') ? 'GD ' . (string) (gd_info()['GD Version'] ?? '') : 'GD';
            $params = 'quality=88';
        }

        // MIME 白名单之外再做文件签名校验。getimagesize 对 GIF89a+HTML 多态文件仍返回 true，
        // 因此对 GIF 追加 GD 真实解码；JPEG 已在归一化时解码，PNG 等沿用 getimagesize。
        $decodedGif = null;
        if ($mime === 'image/gif' && function_exists('imagecreatefromgif')) {
            $decodedGif = @imagecreatefromgif($target);
        }
        $invalid = ($decodedGif !== null && $decodedGif === false)
            || (str_starts_with($mime, 'image/') && @getimagesize($target) === false);
        if ($invalid) {
            @unlink($target);
            if ($originalStorageKey !== null) {
                self::delete($originalStorageKey);
            }
            throw new HttpException(422, '图片内容无效或已损坏');
        }
        if ($decodedGif instanceof \GdImage) {
            imagedestroy($decodedGif);
        }

        $processedSha256 = (string) hash_file('sha256', $target);

        return [
            'disk_path' => $subdir . '/' . basename($target),
            'original_name' => mb_substr(basename($originalName), 0, 200),
            'mime' => $mime,
            'size_bytes' => (int) filesize($target),
            // 兼容字段：表示当前可下载（处理后）文件的哈希。
            'sha256' => $processedSha256,
            'kind' => self::kindFromMime($mime),
            'original_sha256' => $originalSha256,
            'original_size_bytes' => $originalSize,
            'original_storage_key' => $originalStorageKey,
            'original_kept' => $originalKept,
            'processed_sha256' => $processedSha256,
            'processing_method' => $method,
            'processing_library' => $library,
            'processing_params' => $params,
        ];
    }

    public static function kindFromMime(string $mime): string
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

    /**
     * 身份核验材料：单独存放于 Web 根之外，仅平台管理员可下载。
     *
     * @return array{disk_path:string, original_name:string, mime:string, size_bytes:int}
     */
    public static function storeVerificationDocument(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException(422, match ($file['error'] ?? null) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => '材料文件超过服务器允许的大小',
                UPLOAD_ERR_PARTIAL => '材料上传不完整，请重试',
                default => '材料上传失败，请重新选择文件',
            });
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new HttpException(422, '无效的上传文件');
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > 10 * 1024 * 1024) {
            throw new HttpException(422, '核验材料不能超过 10MB');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmp);
        $allowed = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        ];
        if (!isset($allowed[$mime])) {
            throw new HttpException(422, '核验材料仅支持 JPG、PNG、WebP 或 PDF');
        }

        $subdir = date('Y/m');
        $directory = self::verificationPath($subdir);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建核验材料目录');
        }

        $filename = bin2hex(random_bytes(20)) . '.' . $allowed[$mime];
        $target = $directory . '/' . $filename;
        if (!move_uploaded_file($tmp, $target)) {
            throw new \RuntimeException('保存核验材料失败');
        }
        @chmod($target, 0640);

        return [
            'disk_path' => $subdir . '/' . $filename,
            'original_name' => mb_substr(basename((string) ($file['name'] ?? 'material')), 0, 190),
            'mime' => $mime,
            'size_bytes' => $size,
        ];
    }

    public static function verificationPath(string $relative = ''): string
    {
        $base = (string) config('storage.verification_path');
        return $relative === '' ? $base : $base . '/' . ltrim($relative, '/');
    }

    public static function verificationAbsolute(?string $relative): ?string
    {
        if (!$relative) {
            return null;
        }
        try {
            return FilePathPolicy::resolveExisting(self::verificationPath(), $relative, 10 * 1024 * 1024);
        } catch (HttpException) {
            return null;
        }
    }

    public static function deleteVerification(?string $relative): void
    {
        if (!$relative) {
            return;
        }
        try {
            FilePathPolicy::deleteExisting(self::verificationPath(), $relative);
        } catch (HttpException) {
            // 兼容既有调用：非法路径视为无可删除对象。
        }
    }

    /**
     * 保存服务端生成的文件（AI 修复图、视频、档案），不经过用户上传校验。
     *
     * @return array{disk_path:string, original_name:string, mime:string, size_bytes:int}
     */
    public static function storeGeneratedBytes(string $bytes, string $extension, string $mime, string $originalName): array
    {
        $subdir = 'ai/' . date('Y/m');
        $directory = self::uploadsPath($subdir);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建 AI 输出目录');
        }
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower($extension)) ?: 'bin';
        $filename = 'ai-' . bin2hex(random_bytes(18)) . '.' . $extension;
        $target = $directory . '/' . $filename;
        if (file_put_contents($target, $bytes, LOCK_EX) === false) {
            throw new \RuntimeException('保存 AI 输出失败');
        }
        @chmod($target, 0640);

        return [
            'disk_path' => $subdir . '/' . $filename,
            'original_name' => mb_substr($originalName, 0, 200),
            'mime' => $mime,
            'size_bytes' => strlen($bytes),
        ];
    }

    /**
     * @return array{disk_path:string, original_name:string, mime:string, size_bytes:int}
     */
    public static function storeGeneratedFile(string $sourcePath, string $extension, string $mime, string $originalName): array
    {
        if (!is_file($sourcePath)) {
            throw new \RuntimeException('生成文件不存在');
        }
        $bytes = file_get_contents($sourcePath);
        if ($bytes === false) {
            throw new \RuntimeException('读取生成文件失败');
        }
        @unlink($sourcePath);
        return self::storeGeneratedBytes($bytes, $extension, $mime, $originalName);
    }

    public static function delete(?string $relative): void
    {
        if (!$relative) {
            return;
        }
        try {
            FilePathPolicy::deleteExisting(self::uploadsPath(), $relative);
        } catch (HttpException) {
            // 兼容既有调用：非法路径视为无可删除对象。
        }
    }

    public static function absolute(?string $relative): ?string
    {
        if (!$relative) {
            return null;
        }
        try {
            $limit = max((int) config('uploads.video_max_bytes'), (int) config('uploads.chunk_max_bytes', 209715200));
            return FilePathPolicy::resolveExisting(
                self::uploadsPath(),
                $relative,
                $limit
            );
        } catch (HttpException) {
            return null;
        }
    }

    public const MODE_LOCAL = 'local';
    public const MODE_MIRROR = 'mirror';
    public const MODE_OBJECT_PRIMARY = 'object_primary';

    public const REMOTE_LOCAL_ONLY = 'local_only';
    public const REMOTE_SYNCED = 'synced';
    public const REMOTE_PENDING = 'pending';

    /**
     * 当前存储语义：
     * - local：本地是唯一权威副本，不依赖 OSS；
     * - mirror：本地与远端都是预期副本（当前默认的 s3 行为，本地保留）；
     * - object_primary：对象存储为权威副本（v2.7.1 尚未完成读取/回收链路，配置即拒绝）。
     */
    public static function mode(): string
    {
        $configured = strtolower(trim((string) config('storage.mode', '')));
        if ($configured !== '') {
            return $configured;
        }
        return ObjectStorage::isEnabled() ? self::MODE_MIRROR : self::MODE_LOCAL;
    }

    /** @throws \RuntimeException 当配置了本版本尚未实现的存储语义时明确失败。 */
    public static function assertSupportedMode(): string
    {
        return self::assertModeSupported(self::mode());
    }

    /** @throws \RuntimeException 校验任意候选模式（配置加载前的显式校验与测试入口）。 */
    public static function assertModeSupported(string $mode): string
    {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, [self::MODE_LOCAL, self::MODE_MIRROR], true)) {
            throw new \RuntimeException(
                'E_STORAGE_MODE_UNSUPPORTED：当前版本只支持 local / mirror，object_primary 的对象读取、'
                . '本地回收与故障降级链路尚未实现，拒绝以该模式启动上传'
            );
        }
        return $mode;
    }

    public static function mediaDriver(): string
    {
        return ObjectStorage::isEnabled() ? 's3' : 'local';
    }

    /**
     * 本地删除结果，供统一删除编排区分“已删除 / 本就不存在 / 非法路径”。
     *
     * @return array{status:string,error:string} status: deleted|missing|invalid
     */
    public static function localDeleteResult(string $relative): array
    {
        if ($relative === '') {
            return ['status' => 'missing', 'error' => ''];
        }
        try {
            $removed = FilePathPolicy::deleteExisting(self::uploadsPath(), $relative);
            return ['status' => $removed ? 'deleted' : 'missing', 'error' => ''];
        } catch (HttpException $e) {
            return ['status' => 'invalid', 'error' => 'E_PATH_INVALID'];
        }
    }

    /** @param array<string,mixed>|null $backend */
    public static function syncMediaToObjectStorage(string $diskPath, string $mime, ?array $backend = null): string
    {
        if (!ObjectStorage::isEnabled($backend)) {
            return 'local';
        }
        $abs = self::absolute($diskPath);
        if ($abs === null) {
            return 'local';
        }
        ObjectStorage::putObject($diskPath, $abs, $mime, $backend);
        return 's3';
    }

    /**
     * 统一媒体同步结果：mirror 模式远端失败不阻断本地权威副本，但必须留下可追踪状态。
     *
     * @return array{driver:string,remote_sync_status:string,object_key:?string,backend_id:?int,error:?string}
     */
    public static function syncMediaResult(string $diskPath, string $mime, ?array $backend = null): array
    {
        // 显式指定池后端时，该后端本身就是同步目标，不再依赖全局 storage.mode。
        $legacyMode = $backend === null ? self::assertSupportedMode() : self::MODE_MIRROR;
        if ($legacyMode !== self::MODE_MIRROR || !ObjectStorage::isEnabled($backend)) {
            return [
                'driver' => 'local',
                'remote_sync_status' => self::REMOTE_LOCAL_ONLY,
                'object_key' => null,
                // 未实际写入对象存储时不得归属后端，否则容量核算会向空桶计费。
                'backend_id' => null,
                'error' => null,
            ];
        }
        try {
            self::syncMediaToObjectStorage($diskPath, $mime, $backend);
            return [
                'driver' => 's3',
                'remote_sync_status' => 'synced',
                'object_key' => ObjectStorage::objectKey($diskPath, $backend),
                'backend_id' => $backend !== null ? (int) $backend['id'] : null,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            error_log('object storage mirror sync failed [' . $diskPath . ']: ' . $e->getMessage());
            return [
                'driver' => 'local',
                'remote_sync_status' => 'pending',
                'object_key' => null,
                // 失败时不得把文件记到该后端，否则容量核算会向空桶计费并阻断后续迁移。
                'backend_id' => null,
                'error' => mb_substr($e->getMessage(), 0, 200),
            ];
        }
    }

    public static function serveMediaResponse(
        string $diskPath,
        string $storageDriver,
        string $mime,
        string $originalName,
        string $disposition = 'inline',
        ?array $backend = null
    ): Response {
        if ($storageDriver === 's3' && ObjectStorage::isEnabled($backend)) {
            $ttl = (int) config('storage.s3.presign_ttl', 300);
            $signed = ObjectStorage::presignedGetUrl($diskPath, $ttl, null, null, $backend);
            return Response::redirect($signed, 302)
                ->withHeader('Cache-Control', 'private, no-store')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }

        $path = self::absolute($diskPath);
        if ($path === null) {
            throw new HttpException(404, '文件不存在');
        }

        $fallbackName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName) ?: 'file';
        $encodedName = rawurlencode($originalName);

        return Response::file($path, $mime, 200, [
            'Content-Disposition' => sprintf("%s; filename=\"%s\"; filename*=UTF-8''%s", $disposition, $fallbackName, $encodedName),
            'Cache-Control' => 'no-store, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
