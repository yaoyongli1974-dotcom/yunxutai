<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\ObjectStorage;
use App\Core\Policy;
use App\Services\CosMultipartService;
use App\Services\StorageBackendService;
use RuntimeException;

/**
 * v3.2.0 Phase 2.1.2：COS Multipart 业务上传任务编排。
 *
 * 只复用既有低层 CosMultipartService（COS 原始 Multipart 协议）与 ArchiveStorageService
 * （授权、MIME/内容安全检查、SHA-256、正式 archive_files 登记、审计与配额提交），不重写任何一站。
 *
 * 生命周期（业务层）：
 *  INIT/UPLOADING/PARTS_UPLOADED -> COMPLETING -> VERIFYING -> SCANNING -> REGISTERING -> COMPLETED
 *  异常：FAILED / RECOVERY_REQUIRED / ABORTING / ABORTED / EXPIRED
 */
final class CosMultipartUploadService
{
    private const MAX_PARTS_HARD = 10000;
    private const MAX_RESUME_ATTEMPTS = 5;

    /**
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>
     */
    public static function create(?array $user, int $archiveId, array $input): array
    {
        if ($user === null) {
            throw new HttpException(401, '请先登录');
        }
        $filename = basename(trim((string) ($input['filename'] ?? '')));
        $mime = strtolower(trim((string) ($input['mime_type'] ?? '')));
        $size = (int) ($input['file_size'] ?? 0);
        $expectedSha = strtolower(trim((string) ($input['expected_sha256'] ?? '')));
        if ($filename === '' || $size <= 0) {
            throw new HttpException(422, '文件名和文件大小不能为空');
        }
        if ($expectedSha !== '' && preg_match('/^[a-f0-9]{64}$/', $expectedSha) !== 1) {
            throw new HttpException(422, 'expected_sha256 格式不正确');
        }
        $allowed = (array) config('uploads.allowed', []);
        if (!isset($allowed[$mime])) {
            throw new HttpException(422, '不支持的文件类型');
        }
        $maxBytes = str_starts_with($mime, 'video/')
            ? (int) config('uploads.video_max_bytes')
            : (int) config('uploads.max_bytes');
        // 不绕过现有 MIME 白名单和大小限制；Multipart 只解决传输可靠性，不放宽业务限制。
        if ($size > $maxBytes) {
            throw new HttpException(422, '文件大小超出业务上传限制');
        }

        $owner = ResourceOwnershipService::forArchive($archiveId);
        $archive = ArchiveService::getVisible($user, $archiveId);
        if ($owner === null || $owner['orphan_risk'] || $archive === null) {
            throw new HttpException(404, '档案不存在或归属不完整');
        }
        $familyId = (int) ($owner['family_id'] ?? $archive['family_id'] ?? 0);
        if ($familyId <= 0) {
            throw new HttpException(409, '档案归属不完整，无法确定容量与计费主体');
        }
        // 直接复用正式上传入口的授权链（可见性 + archive.upload + 归属 + 存储模式）。
        // prepareUpload 会产生容量预留；本服务随后用同一 key 完成登记，避免双重扣减。
        $prepared = ArchiveStorageService::prepareUpload($user, $archiveId, [
            'size' => $size,
            'name' => $filename,
            'type' => $mime,
            'error' => UPLOAD_ERR_OK,
        ]);
        $reservationKey = (string) $prepared['upload_key'];

        $backend = self::selectBackend();
        $partSize = self::choosePartSize($size);
        $uploadKey = bin2hex(random_bytes(32));
        $diskPath = 'multipart-business/' . date('Y/m/d') . '/' . $uploadKey . '/' . $filename;
        // 服务端生成 object key，并把业务 upload_key 作为幂等键传给低层服务。
        $row = CosMultipartService::create($backend, $diskPath, $mime, $size, [
            'upload_key' => $uploadKey,
            'part_size' => $partSize,
            'if_none_match' => true,
        ]);
        try {
            $updated = Db::update('storage_multipart_uploads', [
                'tenant_type' => 'family',
                'tenant_id' => $familyId,
                'owner_user_id' => (int) ($owner['owner_user_id'] ?? $user['id']),
                'initiated_by' => (int) $user['id'],
                'business_type' => 'archive',
                'business_id' => $archiveId,
                'original_name' => $filename,
                'mime' => $mime,
                'reservation_key' => $reservationKey,
                'cleanup_status' => 'none',
            ], 'id = ?', [(int) $row['id']]);
            if ($updated < 1) {
                throw new RuntimeException('业务上传任务落库失败');
            }
            Audit::log('upload.create', 'storage_multipart', (int) $row['id'], [
                'upload_key' => $uploadKey, 'family_id' => $familyId,
                'archive_id' => $archiveId, 'size' => $size,
            ], (int) $user['id']);
        } catch (\Throwable $e) {
            CosMultipartService::abort((int) $row['id']);
            StorageQuotaService::releaseReservation($reservationKey, 'multipart_create_failed');
            throw $e;
        }
        $row = CosMultipartService::findByUploadKey($uploadKey) ?? $row;
        return self::statusPayload($row);
    }

    /** @return array<string,mixed> */
    public static function status(?array $user, string $uploadKey): array
    {
        $row = self::ownedRow($user, $uploadKey);
        return self::statusPayload($row);
    }

    /** @return array<string,mixed> */
    public static function parts(?array $user, string $uploadKey): array
    {
        $row = self::ownedRow($user, $uploadKey);
        $parts = self::decode((string) ($row['parts_json'] ?? '{}'));
        ksort($parts);
        // 不返回 ETag 以外的 COS 内部凭据；ETag 是分片校验所需，仅返回服务端认可清单。
        $safe = [];
        foreach ($parts as $number => $part) {
            $safe[] = [
                'part_number' => (int) $number,
                'size' => (int) ($part['size'] ?? 0),
                'sha256' => (string) ($part['sha256'] ?? ''),
            ];
        }
        return ['upload_key' => (string) $row['upload_key'], 'state' => (string) $row['state'],
            'part_size' => (int) $row['part_size'], 'parts' => $safe];
    }

    /**
     * @param string $content 分片原始内容（API 层已读取为字符串）
     * @return array<string,mixed>
     */
    public static function uploadPart(?array $user, string $uploadKey, int $partNumber, string $content): array
    {
        $row = self::ownedRow($user, $uploadKey);
        if (!in_array((string) $row['state'], ['INIT', 'UPLOADING', 'PARTS_UPLOADED', 'FAILED'], true)) {
            throw new HttpException(409, '当前上传任务状态不允许继续上传分片');
        }
        $maxParts = self::maxParts((int) $row['total_size'], (int) $row['part_size']);
        if ($partNumber < 1 || $partNumber > $maxParts) {
            throw new HttpException(422, '分片编号超出范围');
        }
        $bytes = strlen($content);
        $partSize = (int) $row['part_size'];
        if ($bytes <= 0 || $bytes > $partSize) {
            throw new HttpException(422, '分片大小超出限制');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'smu-part');
        if ($tmp === false) {
            throw new HttpException(500, '无法创建分片临时文件');
        }
        try {
            if (file_put_contents($tmp, $content) !== $bytes) {
                throw new RuntimeException('分片临时文件写入失败');
            }
            $result = CosMultipartService::uploadPart((int) $row['id'], $partNumber, $tmp);
            Audit::log(empty($result['reused']) ? 'upload.part.success' : 'upload.part.reused',
                'storage_multipart', (int) $row['id'], [
                    'part_number' => $partNumber, 'bytes' => $bytes, 'upload_key' => $uploadKey,
                ], (int) ($user['id'] ?? 0));
            return ['upload_key' => $uploadKey, 'part_number' => $partNumber,
                'bytes' => $bytes, 'reused' => !empty($result['reused'])];
        } catch (\Throwable $e) {
            Audit::log('upload.part.failed', 'storage_multipart', (int) $row['id'], [
                'part_number' => $partNumber, 'error' => self::safeError($e),
            ], (int) ($user['id'] ?? 0));
            throw $e;
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array<string,mixed> */
    public static function complete(?array $user, string $uploadKey): array
    {
        $row = self::ownedRow($user, $uploadKey);
        if ((string) $row['state'] === 'COMPLETED' && !empty($row['registered_file_id'])) {
            $registered = ArchiveStorageService::completedResult((string) $row['reservation_key']);
            Audit::log('upload.complete.replay', 'storage_multipart', (int) $row['id'], [
                'upload_key' => $uploadKey, 'file_id' => (int) $row['registered_file_id'],
            ], (int) ($user['id'] ?? 0));
            return ['upload_key' => $uploadKey, 'status' => 'completed', 'state' => 'COMPLETED', 'idempotent_replay' => true,
                'file_id' => (int) $row['registered_file_id'],
                'file' => $registered];
        }
        if (!in_array((string) $row['state'], ['INIT', 'UPLOADING', 'PARTS_UPLOADED', 'VERIFYING', 'FAILED', 'SCANNING', 'REGISTERING', 'RECOVERY_REQUIRED'], true)) {
            throw new HttpException(409, '当前上传任务状态不允许完成');
        }
        Audit::log('upload.complete.started', 'storage_multipart', (int) $row['id'], [
            'upload_key' => $uploadKey,
        ], (int) ($user['id'] ?? 0));
        $expectedSha = (string) ($row['expected_sha256'] ?? '');
        $result = CosMultipartService::complete((int) $row['id'], $expectedSha !== '' ? $expectedSha : null);
        if ($result['status'] !== 'completed') {
            Audit::log('upload.verify.failed', 'storage_multipart', (int) $row['id'], [
                'upload_key' => $uploadKey, 'code' => (string) ($result['code'] ?? ''),
            ], (int) ($user['id'] ?? 0));
            throw new HttpException(409, 'Multipart 完成或校验失败：' . (string) ($result['error'] ?? 'unknown'));
        }
        // 低层已完成 HEAD + SHA-256 回读；业务层复用 archive 登记链做内容与权限二次检查。
        Db::update('storage_multipart_uploads', ['state' => 'SCANNING', 'updated_at' => date('Y-m-d H:i:s')],
            'id = ? AND state NOT IN (\'COMPLETED\',\'ABORTED\',\'EXPIRED\')', [(int) $row['id']]);
        // 低层 create/uploadPart 从 backend_id 读取真实后端；业务层回读也必须取同一个后端行，
        // 而不是 storage_multipart_uploads 任务行（后者不含 endpoint/bucket/凭据）。
        $backend = StorageBackendService::find((int) ($row['backend_id'] ?? 0)) ?? $row;
        $mergedTmp = tempnam(sys_get_temp_dir(), 'smu-merged');
        if ($mergedTmp === false) {
            throw new HttpException(500, '无法创建合并文件临时空间');
        }
        try {
            $get = ObjectStorage::getObjectResult((string) $row['disk_path'], self::backendArray($backend), $mergedTmp);
            if ($get['status'] !== 'verified') {
                throw new HttpException(422, '回读对象校验失败，禁止登记为正式档案');
            }
            Db::update('storage_multipart_uploads', ['state' => 'REGISTERING', 'updated_at' => date('Y-m-d H:i:s')],
                'id = ? AND state IN (\'SCANNING\',\'COMPLETED\')', [(int) $row['id']]);
            $reservationKey = (string) $row['reservation_key'];
            $file = ArchiveStorageService::completedResult($reservationKey);
            if ($file === null) {
                // 复用既有登记链：安全检查、MIME 白名单、SHA-256、事务登记、审计与配额提交全部在此完成。
                $file = ArchiveStorageService::storeFromPath(
                    $user,
                    (int) $row['business_id'],
                    $mergedTmp,
                    (string) $row['original_name'],
                    $reservationKey,
                    (int) $row['total_size']
                );
            }
            $fileId = (int) ($file['id'] ?? 0);
            if ($fileId <= 0) {
                throw new RuntimeException('档案文件登记结果缺少文件 ID');
            }
            $updated = Db::update('storage_multipart_uploads', [
                'state' => 'COMPLETED', 'registered_file_id' => $fileId,
                'actual_sha256' => (string) ($file['sha256'] ?? $get['sha256'] ?? ''),
                'completed_at' => date('Y-m-d H:i:s'), 'cleanup_status' => 'registered',
                'error_code' => null, 'detail' => null,
            ], 'id = ? AND state IN (\'REGISTERING\',\'VERIFYING\',\'RECOVERY_REQUIRED\')', [(int) $row['id']]);
            if ($updated < 1) {
                // 场景 C：登记成功但任务状态未更新，通过 file_id 幂等收敛。
                $existing = Db::value('SELECT registered_file_id FROM storage_multipart_uploads WHERE id = ?', [(int) $row['id']]);
                if ((int) $existing !== $fileId) {
                    throw new RuntimeException('文件已登记但任务状态收敛失败，需人工复核');
                }
            }
            Audit::log('upload.register.success', 'storage_multipart', (int) $row['id'], [
                'upload_key' => $uploadKey, 'file_id' => $fileId,
            ], (int) ($user['id'] ?? 0));
            return ['upload_key' => $uploadKey, 'status' => 'completed', 'state' => 'COMPLETED',
                'file_id' => $fileId,
                'file' => ArchiveStorageService::completedResult($reservationKey) ?? $file];
        } catch (\Throwable $e) {
            Db::update('storage_multipart_uploads', [
                'state' => 'RECOVERY_REQUIRED', 'error_code' => 'REGISTER_FAILED',
                'detail' => self::safeError($e), 'recovery_attempts' => (int) ($row['recovery_attempts'] ?? 0) + 1,
            ], 'id = ? AND state NOT IN (\'COMPLETED\',\'ABORTED\',\'EXPIRED\')', [(int) $row['id']]);
            Audit::log('upload.register.failed', 'storage_multipart', (int) $row['id'], [
                'upload_key' => $uploadKey, 'error' => self::safeError($e),
            ], (int) ($user['id'] ?? 0));
            throw $e;
        } finally {
            @unlink($mergedTmp);
        }
    }

    /** @return array<string,mixed> */
    public static function abort(?array $user, string $uploadKey): array
    {
        $row = self::ownedRow($user, $uploadKey);
        if ((string) $row['state'] === 'COMPLETED' || !empty($row['registered_file_id'])) {
            throw new HttpException(409, '已完成任务不能通过 Abort 删除正式档案文件');
        }
        Audit::log('upload.abort.started', 'storage_multipart', (int) $row['id'], ['upload_key' => $uploadKey], (int) ($user['id'] ?? 0));
        $result = CosMultipartService::abort((int) $row['id']);
        $state = (string) (($result['row'] ?? [])['state'] ?? $result['status']);
        if (in_array($state, ['ABORTING', 'ABORTED'], true)) {
            StorageQuotaService::releaseReservation((string) $row['reservation_key'], 'multipart_aborted');
            Db::update('storage_multipart_uploads', ['cleanup_status' => 'none'], 'id = ?', [(int) $row['id']]);
            Audit::log('upload.abort.success', 'storage_multipart', (int) $row['id'], ['upload_key' => $uploadKey], (int) ($user['id'] ?? 0));
        }
        return ['upload_key' => $uploadKey, 'state' => $state];
    }

    /**
     * 恢复卡在 COMPLETING/VERIFYING/SCANNNING/REGISTERING/ABORTING/RECOVERY_REQUIRED 的业务任务。
     * 使用条件状态占用避免多个 Worker 并发处理同一任务；达到上限后转人工复核。
     *
     * @return array<string,mixed>
     */
    public static function recover(int $limit = 10): array
    {
        $rows = Db::fetchAll(
            "SELECT * FROM storage_multipart_uploads
             WHERE tenant_type IS NOT NULL AND state IN ('COMPLETING','VERIFYING','SCANNING','REGISTERING','ABORTING','RECOVERY_REQUIRED')
               AND recovery_attempts < max_recovery_attempts
             ORDER BY updated_at ASC LIMIT " . max(1, min(50, $limit))
        );
        $result = ['scanned' => count($rows), 'recovered' => 0, 'manual_review' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $claimed = Db::update('storage_multipart_uploads', [
                'state' => 'RECOVERY_REQUIRED',
                'recovery_attempts' => (int) ($row['recovery_attempts'] ?? 0) + 1,
                'last_checked_at' => date('Y-m-d H:i:s'),
            ], 'id = ? AND state = ?', [(int) $row['id'], (string) $row['state']]);
            if ($claimed < 1) {
                continue;
            }
            try {
                $user = Db::fetch('SELECT * FROM users WHERE id = ? LIMIT 1', [(int) ($row['initiated_by'] ?? 0)]);
                if (!is_array($user) || (string) ($user['status'] ?? '') !== 'active') {
                    throw new RuntimeException('发起人不可用，转人工复核');
                }
                $uploadKey = (string) $row['upload_key'];
                if ((string) $row['state'] === 'ABORTING') {
                    self::abort($user, $uploadKey);
                } else {
                    self::complete($user, $uploadKey);
                }
                $result['recovered']++;
                Audit::log('upload.recovery.executed', 'storage_multipart', (int) $row['id'], [
                    'upload_key' => $uploadKey, 'from_state' => (string) $row['state'],
                ], (int) $user['id']);
            } catch (\Throwable $e) {
                $result['failed']++;
                $attempts = (int) ($row['recovery_attempts'] ?? 0) + 1;
                Db::update('storage_multipart_uploads', [
                    'state' => $attempts >= self::MAX_RESUME_ATTEMPTS ? 'FAILED' : 'RECOVERY_REQUIRED',
                    'error_code' => 'RECOVERY_FAILED', 'detail' => self::safeError($e),
                ], 'id = ?', [(int) $row['id']]);
            }
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private static function ownedRow(?array $user, string $uploadKey): array
    {
        if ($user === null) {
            throw new HttpException(401, '请先登录');
        }
        if (preg_match('/^[a-f0-9]{64}$/', $uploadKey) !== 1) {
            throw new HttpException(422, '上传任务标识格式不正确');
        }
        $row = CosMultipartService::findByUploadKey($uploadKey);
        if ($row === null || empty($row['tenant_type'])) {
            throw new HttpException(404, '上传任务不存在');
        }
        $familyId = (int) ($row['tenant_id'] ?? 0);
        $archive = ArchiveService::getVisible($user, (int) ($row['business_id'] ?? 0));
        if ($archive === null || (int) ($archive['family_id'] ?? 0) !== $familyId) {
            throw new HttpException(404, '上传任务不存在');
        }
        Policy::require('archive.upload', ['family_id' => $familyId], $user);
        if ((int) ($row['owner_user_id'] ?? 0) !== (int) ($user['id'] ?? 0)
            && (int) ($row['initiated_by'] ?? 0) !== (int) ($user['id'] ?? 0)) {
            // 家族其他有 archive.upload 权限者可协助恢复，但不能修改业务绑定。
            Audit::log('upload.foreign_access_denied', 'storage_multipart', (int) $row['id'], [
                'upload_key' => $uploadKey,
            ], (int) $user['id']);
            throw new HttpException(403, '无权操作其他用户的上传任务');
        }
        if (strtotime((string) $row['expires_at']) < time()
            && !in_array((string) $row['state'], ['COMPLETING', 'VERIFYING', 'SCANNING', 'REGISTERING', 'RECOVERY_REQUIRED'], true)) {
            throw new HttpException(410, '上传任务已过期');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private static function statusPayload(array $row): array
    {
        $parts = self::decode((string) ($row['parts_json'] ?? '{}'));
        $uploadedBytes = 0;
        foreach ($parts as $part) {
            $uploadedBytes += (int) ($part['size'] ?? 0);
        }
        $total = max(1, (int) ($row['total_size'] ?? 1));
        $state = (string) ($row['state'] ?? 'INIT');
        return [
            'upload_key' => (string) $row['upload_key'],
            'state' => $state,
            'total_size' => (int) $row['total_size'],
            'uploaded_bytes' => $uploadedBytes,
            'part_size' => (int) $row['part_size'],
            'total_parts' => self::maxParts((int) $row['total_size'], (int) $row['part_size']),
            'uploaded_parts' => count($parts),
            'progress' => min(100, round($uploadedBytes / $total * 100, 2)),
            'can_upload' => in_array($state, ['INIT', 'UPLOADING', 'PARTS_UPLOADED', 'FAILED'], true),
            'can_complete' => count($parts) >= self::maxParts((int) $row['total_size'], (int) $row['part_size']),
            'can_abort' => !in_array($state, ['COMPLETED', 'ABORTED', 'EXPIRED'], true),
            'file' => !empty($row['registered_file_id'])
                ? ArchiveStorageService::completedResult((string) ($row['reservation_key'] ?? ''))
                : null,
            'error' => self::safeErrorSummary((string) ($row['detail'] ?? '')),
        ];
    }

    /** @return array<string,mixed> */
    private static function selectBackend(): array
    {
        $rows = StorageBackendService::activeBackends();
        $chosen = null;
        foreach ($rows as $row) {
            if (strtolower((string) ($row['provider'] ?? '')) === 'cos') {
                $chosen = $row;
                break;
            }
        }
        if ($chosen === null) {
            throw new HttpException(409, '未配置可用的 COS 存储后端，Multipart 上传暂不可用');
        }
        return $chosen;
    }

    /** @return array<string,mixed> */
    private static function backendArray(array $row): array
    {
        // 与 CosMultipartService::backendFor() 的约定一致：行内含 access_key/secret_key 即可用于回读；
        // isEnabled() 依赖全局 storage.driver，测试/存储池模式下并不总是 s3，不能作为后端级完整性判据。
        $required = ['endpoint', 'bucket', 'access_key', 'secret_key'];
        foreach ($required as $field) {
            if (empty($row[$field])) {
                throw new HttpException(409, 'COS 后端配置不完整：缺少 ' . $field);
            }
        }
        return self::publicBackend($row);
    }

    /** @return array<string,mixed> */
    private static function publicBackend(array $row): array
    {
        // CosMultipartService 自行从 backend_id 读取；仅 getObjectResult 需要显式数组，且不得输出密钥。
        return $row;
    }

    private static function choosePartSize(int $total): int
    {
        $configured = (int) config('storage.multipart.part_size', 8388608);
        $min = (int) config('storage.multipart.min_part_size', 1048576);
        $max = (int) config('storage.multipart.max_part_size', 536870912);
        $part = max($min, min($max, $configured));
        while (self::maxParts($total, $part) > self::MAX_PARTS_HARD && $part < $max) {
            $part = min($max, $part * 2);
        }
        return $part;
    }

    private static function maxParts(int $total, int $partSize): int
    {
        return max(1, (int) ceil($total / max(1, $partSize)));
    }

    /** @return array<int,array<string,mixed>> */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function safeError(\Throwable $e): string
    {
        return mb_substr(str_replace(["\r", "\n"], ' ', $e->getMessage()), 0, 200);
    }

    private static function safeErrorSummary(string $detail): string
    {
        return mb_substr(str_replace(["\r", "\n"], ' ', $detail), 0, 120);
    }
}
