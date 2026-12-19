<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\ObjectStorage;
use RuntimeException;

/**
 * 腾讯云 COS 大文件 Multipart 上传生命周期与持久化（v3.2.0 Phase 2.1）。
 *
 * 状态：INIT → UPLOADING → PARTS_UPLOADED → COMPLETING → VERIFYING → COMPLETED
 * 异常：FAILED / ABORTING / ABORTED / EXPIRED
 *
 * 业务层不直接处理 COS 原始协议；本服务负责分片清单、完成校验、HEAD/SHA-256 验证、
 * 取消与过期清理，并在数据库状态与远端对象之间保留可恢复路径。
 */
final class CosMultipartService
{
    public const ACTIVE_STATES = ['INIT', 'UPLOADING', 'PARTS_UPLOADED', 'COMPLETING', 'VERIFYING'];
    public const TERMINAL_STATES = ['COMPLETED', 'ABORTED', 'EXPIRED'];

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        $row = Db::fetch('SELECT * FROM storage_multipart_uploads WHERE id = ? LIMIT 1', [$id]);
        return $row === null ? null : self::decodeRow($row);
    }

    /** @return array<string,mixed>|null */
    public static function findByUploadKey(string $uploadKey): ?array
    {
        $row = Db::fetch('SELECT * FROM storage_multipart_uploads WHERE upload_key = ? LIMIT 1', [$uploadKey]);
        return $row === null ? null : self::decodeRow($row);
    }

    /** @param array<string,mixed> $backend */
    public static function create(array $backend, string $diskPath, string $mime, int $totalSize, array $options = []): array
    {
        if ($totalSize <= 0) {
            throw new RuntimeException('E_MULTIPART_SIZE_INVALID：文件大小必须大于 0');
        }
        $config = (array) config('storage.multipart', []);
        $partSize = (int) ($options['part_size'] ?? $config['part_size'] ?? 8388608);
        $minPart = (int) ($config['min_part_size'] ?? 1048576);
        $maxPart = (int) ($config['max_part_size'] ?? 536870912);
        if ($partSize < $minPart || $partSize > $maxPart) {
            throw new RuntimeException('E_MULTIPART_PART_SIZE_INVALID：分片大小必须在 ' . $minPart . '-' . $maxPart . ' 字节之间');
        }
        $partCount = (int) ceil($totalSize / $partSize);
        if ($partCount > (int) ($config['max_parts'] ?? 10000)) {
            throw new RuntimeException('E_MULTIPART_TOO_MANY_PARTS：分片数量超过上限');
        }
        $uploadKey = trim((string) ($options['upload_key'] ?? ''));
        if ($uploadKey === '') {
            $uploadKey = hash('sha256', ((int) ($backend['id'] ?? 0)) . '|' . $diskPath . '|' . bin2hex(random_bytes(8)));
        }
        $existing = self::findByUploadKey($uploadKey);
        if ($existing !== null) {
            return $existing;
        }
        $ttl = max(300, min(604800, (int) ($options['ttl_seconds'] ?? $config['ttl_seconds'] ?? 86400)));
        $diskPath = ltrim($diskPath, '/');
        $uploadId = ObjectStorage::initiateMultipartUpload($diskPath, $mime, $backend);
        try {
            $id = Db::insert('storage_multipart_uploads', [
                'upload_key' => $uploadKey,
                'disk_path' => $diskPath,
                'object_key' => ObjectStorage::objectKey($diskPath, $backend),
                'backend_id' => (int) ($backend['id'] ?? 0),
                'provider' => strtolower((string) ($backend['provider'] ?? 'cos')),
                'upload_id' => $uploadId,
                'state' => 'UPLOADING',
                'part_size' => $partSize,
                'total_size' => $totalSize,
                'parts_json' => '{}',
                'conditional_create' => !empty($options['if_none_match']) ? 1 : 0,
                'expires_at' => date('Y-m-d H:i:s', time() + $ttl),
            ]);
        } catch (\Throwable $e) {
            // 数据库记录创建失败：补偿取消远端 Multipart，避免无主上传长期滞留。
            try {
                ObjectStorage::abortMultipartUpload($diskPath, $uploadId, $backend);
            } catch (\Throwable) {
            }
            throw $e;
        }
        $row = self::find((int) $id);
        if ($row === null) {
            throw new RuntimeException('E_MULTIPART_STATE_MISSING');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    public static function uploadPart(int $id, int $partNumber, string $localFile): array
    {
        $row = self::find($id);
        if ($row === null) {
            throw new RuntimeException('E_MULTIPART_NOT_FOUND');
        }
        if (in_array((string) $row['state'], ['COMPLETED', 'ABORTED', 'EXPIRED'], true)) {
            throw new RuntimeException('E_MULTIPART_TERMINAL：上传任务已结束，不能继续上传分片');
        }
        if (!in_array((string) $row['state'], ['INIT', 'UPLOADING', 'PARTS_UPLOADED', 'FAILED'], true)) {
            throw new RuntimeException('E_MULTIPART_BUSY：上传任务正在完成/校验/取消中');
        }
        $partSize = (int) $row['part_size'];
        $totalSize = (int) $row['total_size'];
        $maxParts = (int) ceil($totalSize / $partSize);
        if ($partNumber < 1 || $partNumber > $maxParts) {
            throw new RuntimeException('E_MULTIPART_PART_NUMBER_INVALID：分片编号超出范围');
        }
        if (!is_file($localFile) || !is_readable($localFile)) {
            throw new RuntimeException('E_MULTIPART_PART_FILE_UNREADABLE');
        }
        $size = (int) filesize($localFile);
        if ($size <= 0 || $size > $partSize) {
            throw new RuntimeException('E_MULTIPART_PART_SIZE_INVALID：分片大小超过分片上限');
        }
        $sha = hash_file('sha256', $localFile) ?: '';
        $parts = (array) ($row['parts'] ?? []);
        if (isset($parts[$partNumber]) && (string) ($parts[$partNumber]['sha256'] ?? '') === $sha
            && (int) ($parts[$partNumber]['size'] ?? -1) === $size) {
            return ['part' => $parts[$partNumber], 'reused' => true, 'row' => $row];
        }
        if ((string) $row['upload_id'] === '') {
            throw new RuntimeException('E_MULTIPART_NOT_INITIATED');
        }
        $backend = self::backendFor($row);
        try {
            $result = ObjectStorage::uploadMultipartPart((string) $row['disk_path'], (string) $row['upload_id'], $partNumber, $localFile, $backend);
        } catch (\Throwable $e) {
            Db::update('storage_multipart_uploads', [
                'attempts' => (int) $row['attempts'] + 1,
                'error_code' => 'E_MULTIPART_PART_FAILED',
                'detail' => mb_substr($e->getMessage(), 0, 500),
            ], 'id = ?', [$id]);
            throw $e;
        }
        $parts[$partNumber] = ['etag' => $result['etag'], 'size' => $size, 'sha256' => $sha];
        ksort($parts);
        Db::update('storage_multipart_uploads', [
            'parts_json' => (string) json_encode($parts, JSON_UNESCAPED_SLASHES),
            'state' => 'UPLOADING',
            'attempts' => (int) $row['attempts'] + 1,
            'error_code' => null,
            'detail' => null,
        ], 'id = ?', [$id]);
        return ['part' => $parts[$partNumber], 'reused' => false, 'row' => self::find($id)];
    }

    /** @return array{status:string,row?:array<string,mixed>,error?:string,code?:string} */
    public static function complete(int $id, ?string $expectedSha256 = null): array
    {
        $row = self::find($id);
        if ($row === null) {
            return ['status' => 'failed', 'code' => 'E_MULTIPART_NOT_FOUND', 'error' => '上传任务不存在'];
        }
        $state = (string) $row['state'];
        if ($state === 'COMPLETED') {
            return ['status' => 'completed', 'row' => $row];
        }
        if (in_array($state, ['ABORTED', 'EXPIRED', 'ABORTING'], true)) {
            return ['status' => 'failed', 'code' => 'E_MULTIPART_TERMINAL', 'error' => '上传任务已取消或过期'];
        }
        $expected = $expectedSha256 !== null && $expectedSha256 !== ''
            ? strtolower(trim($expectedSha256))
            : (string) ($row['expected_sha256'] ?? '');
        if ($expected !== '' && preg_match('/^[0-9a-f]{64}$/', $expected) !== 1) {
            return ['status' => 'failed', 'code' => 'E_MULTIPART_SHA_INVALID', 'error' => '期望 SHA-256 格式非法'];
        }
        $parts = (array) ($row['parts'] ?? []);
        $partSize = (int) $row['part_size'];
        $total = (int) $row['total_size'];
        $needed = (int) ceil($total / $partSize);
        $sum = 0;
        for ($n = 1; $n <= $needed; $n++) {
            if (!isset($parts[$n])) {
                return ['status' => 'failed', 'code' => 'E_MULTIPART_PARTS_MISSING', 'error' => '缺少分片 ' . $n];
            }
            $expectedPartSize = $n < $needed ? $partSize : ($total - $partSize * ($needed - 1));
            if ((int) ($parts[$n]['size'] ?? 0) !== $expectedPartSize) {
                return ['status' => 'failed', 'code' => 'E_MULTIPART_PART_SIZE_MISMATCH', 'error' => '分片 ' . $n . ' 大小不符'];
            }
            $sum += (int) $parts[$n]['size'];
        }
        if ($sum !== $total) {
            return ['status' => 'failed', 'code' => 'E_MULTIPART_TOTAL_MISMATCH', 'error' => '分片总大小与任务不符'];
        }
        $backend = self::backendFor($row);
        if (in_array($state, ['UPLOADING', 'INIT', 'FAILED'], true)) {
            $claimed = Db::query(
                "UPDATE storage_multipart_uploads SET state = 'PARTS_UPLOADED', error_code = NULL, detail = NULL
                 WHERE id = ? AND state IN ('UPLOADING','INIT','FAILED')",
                [$id]
            )->rowCount();
            if ($claimed !== 1) {
                $fresh = self::find($id);
                if ($fresh === null) {
                    return ['status' => 'failed', 'code' => 'E_MULTIPART_NOT_FOUND', 'error' => '上传任务不存在'];
                }
                $state = (string) $fresh['state'];
                if ($state === 'COMPLETED') {
                    return ['status' => 'completed', 'row' => $fresh];
                }
                if (!in_array($state, ['COMPLETING', 'VERIFYING', 'PARTS_UPLOADED'], true)) {
                    return ['status' => $state === 'FAILED' ? 'failed' : 'aborted', 'row' => $fresh, 'code' => 'E_MULTIPART_STATE'];
                }
            } else {
                $state = 'PARTS_UPLOADED';
            }
        }
        if ($state === 'PARTS_UPLOADED') {
            $claimedComplete = Db::query(
                "UPDATE storage_multipart_uploads SET state = 'COMPLETING', attempts = attempts + 1, expected_sha256 = COALESCE(NULLIF(?, ''), expected_sha256)
                 WHERE id = ? AND state = 'PARTS_UPLOADED'",
                [$expected, $id]
            )->rowCount();
            if ($claimedComplete !== 1) {
                $fresh = self::find($id);
                if ($fresh !== null && (string) $fresh['state'] === 'COMPLETED') {
                    return ['status' => 'completed', 'row' => $fresh];
                }
                if ($fresh !== null && in_array((string) $fresh['state'], ['ABORTING', 'ABORTED', 'EXPIRED'], true)) {
                    return ['status' => 'failed', 'code' => 'E_MULTIPART_ABORTED', 'error' => '上传任务正在取消'];
                }
            }
            $state = 'COMPLETING';
        }
        if ($state === 'COMPLETING') {
            // conditional_create 必须调用服务端条件写入，由 COS 返回 412 裁决并发竞争；
            // 非条件写入且对象已存在时，可视为上次 Complete 成功但数据库未推进的幂等重试。
            $head = ObjectStorage::headObject((string) $row['disk_path'], $backend);
            $conditional = (int) $row['conditional_create'] === 1;
            if ($head['status'] !== 'exists' || $conditional) {
                $partList = [];
                foreach ($parts as $n => $p) {
                    $partList[(int) $n] = ['etag' => (string) ($p['etag'] ?? '')];
                }
                try {
                    ObjectStorage::completeMultipartUpload(
                        (string) $row['disk_path'],
                        (string) $row['upload_id'],
                        $partList,
                        $backend,
                        ['if_none_match' => $conditional]
                    );
                } catch (\Throwable $e) {
                    $exists = str_contains($e->getMessage(), 'E_OBJECT_ALREADY_EXISTS');
                    $code = $exists ? 'E_OBJECT_ALREADY_EXISTS' : 'E_MULTIPART_COMPLETE_FAILED';
                    Db::update('storage_multipart_uploads', [
                        'state' => $exists ? 'FAILED' : 'PARTS_UPLOADED',
                        'error_code' => $code,
                        'detail' => mb_substr($e->getMessage(), 0, 500),
                    ], 'id = ?', [$id]);
                    return ['status' => 'failed', 'code' => $code, 'error' => $e->getMessage(), 'row' => self::find($id)];
                }
                $head = ObjectStorage::headObject((string) $row['disk_path'], $backend);
                if ($head['status'] !== 'exists') {
                    Db::update('storage_multipart_uploads', [
                        'state' => 'PARTS_UPLOADED', 'error_code' => 'E_MULTIPART_COMPLETE_UNVERIFIED',
                        'detail' => 'Complete 后对象不存在',
                    ], 'id = ?', [$id]);
                    return ['status' => 'failed', 'code' => 'E_MULTIPART_COMPLETE_UNVERIFIED', 'error' => 'Complete 后对象不存在'];
                }
            }
            Db::update('storage_multipart_uploads', ['state' => 'VERIFYING'], 'id = ?', [$id]);
            $state = 'VERIFYING';
        }
        if ($state === 'VERIFYING') {
            $head = ObjectStorage::headObject((string) $row['disk_path'], $backend);
            $sizeOk = $head['status'] === 'exists' && (int) ($head['size'] ?? -1) === $total;
            $get = ObjectStorage::getObjectResult((string) $row['disk_path'], $backend);
            $actualSha = $get['status'] === 'verified' ? (string) ($get['sha256'] ?? '') : '';
            $shaOk = $actualSha !== '' && ($expected === '' || hash_equals($expected, $actualSha))
                && $get['size'] === $total;
            if (!$sizeOk || !$shaOk) {
                Db::update('storage_multipart_uploads', [
                    'state' => 'FAILED',
                    'error_code' => $sizeOk ? 'E_SHA256_MISMATCH' : 'E_MULTIPART_HEAD_MISMATCH',
                    'actual_sha256' => $actualSha !== '' ? $actualSha : null,
                    'detail' => $sizeOk ? '回读 SHA-256 与期望不一致' : 'HEAD 大小不一致',
                ], 'id = ?', [$id]);
                return ['status' => 'failed', 'code' => $sizeOk ? 'E_SHA256_MISMATCH' : 'E_MULTIPART_HEAD_MISMATCH', 'row' => self::find($id)];
            }
            Db::update('storage_multipart_uploads', [
                'state' => 'COMPLETED',
                'actual_sha256' => $actualSha,
                'completed_at' => date('Y-m-d H:i:s'),
                'error_code' => null,
                'detail' => null,
            ], 'id = ?', [$id]);
            return ['status' => 'completed', 'row' => self::find($id)];
        }
        return ['status' => 'failed', 'code' => 'E_MULTIPART_STATE', 'error' => '未知状态：' . $state, 'row' => self::find($id)];
    }

    /** @return array{status:string,code?:string,row?:array<string,mixed>|null} */
    public static function abort(int $id): array
    {
        $row = self::find($id);
        if ($row === null) {
            return ['status' => 'failed', 'code' => 'E_MULTIPART_NOT_FOUND'];
        }
        $state = (string) $row['state'];
        if ($state === 'COMPLETED') {
            return ['status' => 'failed', 'code' => 'E_MULTIPART_ALREADY_COMPLETED'];
        }
        if ($state === 'ABORTED' || $state === 'EXPIRED') {
            return ['status' => 'aborted', 'row' => $row];
        }
        if (in_array($state, ['COMPLETING', 'VERIFYING'], true)) {
            return ['status' => 'failed', 'code' => 'E_MULTIPART_BUSY'];
        }
        $claimed = Db::query(
            "UPDATE storage_multipart_uploads SET state = 'ABORTING' WHERE id = ? AND state IN ('INIT','UPLOADING','PARTS_UPLOADED','FAILED','ABORTING')",
            [$id]
        )->rowCount();
        if ($claimed !== 1) {
            $fresh = self::find($id);
            return ['status' => 'failed', 'code' => 'E_MULTIPART_STATE', 'row' => $fresh];
        }
        $backend = self::backendFor($row);
        $uploadId = (string) $row['upload_id'];
        if ($uploadId === '') {
            Db::update('storage_multipart_uploads', ['state' => 'ABORTED', 'aborted_at' => date('Y-m-d H:i:s'), 'error_code' => null], 'id = ?', [$id]);
            return ['status' => 'aborted', 'row' => self::find($id)];
        }
        $res = ObjectStorage::abortMultipartUpload((string) $row['disk_path'], $uploadId, $backend);
        if (in_array($res['status'], ['aborted', 'not_found'], true)) {
            Db::update('storage_multipart_uploads', [
                'state' => 'ABORTED', 'aborted_at' => date('Y-m-d H:i:s'),
                'error_code' => null, 'detail' => null,
            ], 'id = ?', [$id]);
            return ['status' => 'aborted', 'row' => self::find($id)];
        }
        Db::update('storage_multipart_uploads', [
            'state' => 'ABORTING',
            'error_code' => 'E_MULTIPART_ABORT_FAILED',
            'detail' => 'HTTP ' . $res['http_code'],
        ], 'id = ?', [$id]);
        return ['status' => 'failed', 'code' => 'E_MULTIPART_ABORT_FAILED', 'row' => self::find($id)];
    }

    /** @return array{scanned:int,expired:int,failed:int,items:list<array<string,mixed>>} */
    public static function cleanupExpired(int $limit = 20): array
    {
        $limit = max(1, min(200, $limit));
        $rows = Db::fetchAll(
            "SELECT * FROM storage_multipart_uploads
             WHERE (expires_at < NOW() AND state IN ('INIT','UPLOADING','PARTS_UPLOADED','FAILED','ABORTING'))
                OR (state = 'ABORTING' AND updated_at < DATE_SUB(NOW(), INTERVAL 300 SECOND))
             ORDER BY id ASC LIMIT " . $limit
        );
        $stats = ['scanned' => count($rows), 'expired' => 0, 'failed' => 0, 'items' => []];
        foreach ($rows as $raw) {
            $row = self::decodeRow($raw);
            if ((int) $row['id'] <= 0) {
                continue;
            }
            $res = self::abort((int) $row['id']);
            if ($res['status'] === 'aborted') {
                Db::update('storage_multipart_uploads', ['state' => 'EXPIRED', 'aborted_at' => date('Y-m-d H:i:s')], 'id = ?', [(int) $row['id']]);
                $stats['expired']++;
            } else {
                $stats['failed']++;
            }
            $stats['items'][] = ['id' => (int) $row['id'], 'status' => $res['status']];
        }
        return $stats;
    }

    /** @return list<array<string,mixed>> */
    public static function listIncomplete(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $rows = Db::fetchAll(
            "SELECT * FROM storage_multipart_uploads WHERE state NOT IN ('COMPLETED','ABORTED','EXPIRED') ORDER BY id DESC LIMIT " . $limit
        );
        return array_map([self::class, 'decodeRow'], $rows);
    }

    /** @param array<string,mixed> $row
     *  @return array<string,mixed> */
    private static function backendFor(array $row): array
    {
        $id = (int) ($row['backend_id'] ?? 0);
        if ($id > 0) {
            $backend = StorageBackendService::find($id);
            if ($backend === null) {
                throw new RuntimeException('E_MULTIPART_BACKEND_MISSING：存储后端不存在');
            }
            return $backend;
        }
        return [
            'provider' => (string) ($row['provider'] ?? 'cos'),
            'endpoint' => (string) config('storage.s3.endpoint', ''),
            'bucket' => (string) config('storage.s3.bucket', ''),
            'region' => (string) config('storage.s3.region', 'us-east-1'),
            'prefix' => (string) config('storage.s3.prefix', 'media'),
            'addressing_style' => 'auto',
            'access_key' => (string) config('storage.s3.access_key', ''),
            'secret_key' => (string) config('storage.s3.secret_key', ''),
            'id' => 0,
        ];
    }

    /** @param array<string,mixed> $row
     *  @return array<string,mixed> */
    private static function decodeRow(array $row): array
    {
        $decoded = json_decode((string) ($row['parts_json'] ?? '{}'), true);
        $row['parts'] = is_array($decoded) ? $decoded : [];
        return $row;
    }
}
