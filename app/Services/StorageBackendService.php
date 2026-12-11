<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\ObjectStorage;
use App\Core\SecretBox;
use RuntimeException;

/**
 * 存储池后端管理（v2.8）。
 *
 * 每个后端是一套独立的对象存储配置；密钥使用 SecretBox 加密落库，
 * 列表输出永不包含明文/密文。历史单后端配置仍由 ObjectStorage 的 null 分支兼容。
 */
final class StorageBackendService
{
    public const PROVIDERS = ['cos', 'oss', 's3', 'minio', 'r2', 'custom'];
    public const STATUSES = ['active', 'draining', 'disabled'];

    /**
     * 厂商展示名与签名验证状态。
     * 只有通过真实环境验证的厂商才标记 verified=true；未验证厂商会被 ObjectStorage 拒绝写入，
     * 避免“页面可选、上传才报 403”的误导。
     *
     * @return array<string,array{label:string,verified:bool,note:string}>
     */
    public static function providers(): array
    {
        return [
            'cos' => ['label' => '腾讯云 COS', 'verified' => true, 'note' => 'AWS SigV4，已实测'],
            's3' => ['label' => 'AWS S3', 'verified' => true, 'note' => 'AWS SigV4'],
            'minio' => ['label' => 'MinIO', 'verified' => true, 'note' => 'S3 兼容'],
            'r2' => ['label' => 'Cloudflare R2', 'verified' => false, 'note' => 'S3 兼容，未实测'],
            'oss' => ['label' => '阿里云 OSS', 'verified' => false, 'note' => 'OSS4 签名未实现，禁止写入'],
            'custom' => ['label' => '其他 S3 兼容', 'verified' => false, 'note' => '未实测'],
        ];
    }

    /** @return list<string> 已验证可写的厂商 */
    public static function verifiedProviders(): array
    {
        $out = [];
        foreach (self::providers() as $id => $meta) {
            if ($meta['verified']) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> 含 used_bytes/remaining_bytes，不含密钥 */
    public static function listSafe(): array
    {
        $rows = Db::fetchAll('SELECT * FROM storage_backends ORDER BY priority ASC, id ASC');
        foreach ($rows as &$row) {
            $used = self::usedBytes((int) $row['id']);
            $capacity = $row['capacity_bytes'] !== null ? (int) $row['capacity_bytes'] : null;
            $row['used_bytes'] = $used;
            $row['remaining_bytes'] = $capacity === null ? null : max(0, $capacity - $used);
            $row['has_credentials'] = (string) $row['access_key_encrypted'] !== ''
                && (string) $row['secret_key_encrypted'] !== '';
            unset($row['access_key_encrypted'], $row['secret_key_encrypted']);
        }
        return $rows;
    }

    /** @return list<array<string,mixed>> 已解密，供内部选路使用 */
    public static function activeBackends(): array
    {
        $rows = Db::fetchAll(
            "SELECT * FROM storage_backends WHERE status = 'active' ORDER BY priority ASC, id ASC"
        );
        return array_map([self::class, 'withSecrets'], $rows);
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = Db::fetch('SELECT * FROM storage_backends WHERE id = ? LIMIT 1', [$id]);
        return $row === null ? null : self::withSecrets($row);
    }

    /**
     * 新增或更新后端。更新时密钥留空表示保持原值。
     *
     * @param array<string,mixed> $input
     */
    public static function save(array $input, ?int $id = null, ?int $actorId = null): int
    {
        $name = trim((string) ($input['name'] ?? ''));
        $provider = strtolower(trim((string) ($input['provider'] ?? 'custom')));
        $endpoint = rtrim(trim((string) ($input['endpoint'] ?? '')), '/');
        $bucket = trim((string) ($input['bucket'] ?? ''));
        $region = trim((string) ($input['region'] ?? ''));
        $prefix = trim((string) ($input['object_prefix'] ?? 'media'), '/');
        $style = strtolower(trim((string) ($input['addressing_style'] ?? 'auto')));
        $capacity = $input['capacity_bytes'] ?? null;
        $cdnBase = rtrim(trim((string) ($input['public_cdn_base'] ?? '')), '/');

        if ($name === '' || mb_strlen($name) > 80) {
            throw new RuntimeException('存储名称不能为空且不超过 80 字');
        }
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new RuntimeException('不支持的存储厂商');
        }
        if ($endpoint === '' || filter_var($endpoint, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $endpoint)) {
            throw new RuntimeException('Endpoint 必须是 http(s) 服务地址');
        }
        if ($bucket === '') {
            throw new RuntimeException('Bucket 不能为空');
        }
        if (!in_array($style, ['auto', 'virtual', 'path'], true)) {
            throw new RuntimeException('寻址方式无效');
        }
        if ($cdnBase !== '' && (filter_var($cdnBase, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $cdnBase))) {
            throw new RuntimeException('CDN 域名必须是 http(s) 地址');
        }
        if ($capacity !== null && $capacity !== '') {
            $capacity = (int) $capacity;
            if ($capacity < 0) {
                throw new RuntimeException('容量不能为负数');
            }
        } else {
            $capacity = null;
        }

        $existing = $id !== null ? Db::fetch('SELECT * FROM storage_backends WHERE id = ? LIMIT 1', [$id]) : null;
        $accessKey = trim((string) ($input['access_key'] ?? ''));
        $secretKey = trim((string) ($input['secret_key'] ?? ''));
        $accessEnc = $accessKey !== ''
            ? SecretBox::encrypt($accessKey)
            : (string) ($existing['access_key_encrypted'] ?? '');
        $secretEnc = $secretKey !== ''
            ? SecretBox::encrypt($secretKey)
            : (string) ($existing['secret_key_encrypted'] ?? '');
        if ($accessEnc === '' || $secretEnc === '') {
            throw new RuntimeException('AccessKey 与 SecretKey 不能为空');
        }

        $row = [
            'name' => $name,
            'provider' => $provider,
            'endpoint' => $endpoint,
            'bucket' => $bucket,
            'region' => $region,
            'object_prefix' => $prefix,
            'addressing_style' => $style,
            'public_cdn_base' => $cdnBase !== '' ? $cdnBase : null,
            'access_key_encrypted' => $accessEnc,
            'secret_key_encrypted' => $secretEnc,
            'capacity_bytes' => $capacity,
            'priority' => (int) ($input['priority'] ?? 100),
            'status' => in_array((string) ($input['status'] ?? 'active'), self::STATUSES, true)
                ? (string) ($input['status'] ?? 'active')
                : 'active',
        ];

        if ($id === null) {
            $id = Db::insert('storage_backends', $row);
            $action = 'storage.backend.created';
        } else {
            Db::update('storage_backends', $row, 'id = ?', [$id]);
            $action = 'storage.backend.updated';
        }
        Audit::log($action, 'storage_backend', $id, [
            'provider' => $provider,
            'endpoint' => $endpoint,
            'bucket' => $bucket,
            'capacity_bytes' => $capacity,
            'priority' => $row['priority'],
            'status' => $row['status'],
        ], $actorId);

        return $id;
    }

    public static function setStatus(int $id, string $status, ?int $actorId = null): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new RuntimeException('状态无效');
        }
        Db::update('storage_backends', ['status' => $status], 'id = ?', [$id]);
        Audit::log('storage.backend.status', 'storage_backend', $id, ['status' => $status], $actorId);
    }

    public static function delete(int $id, ?int $actorId = null): void
    {
        $refs = (int) Db::value('SELECT COUNT(*) FROM archive_files WHERE storage_backend_id = ?', [$id])
            + (int) Db::value('SELECT COUNT(*) FROM media WHERE storage_backend_id = ?', [$id]);
        if ($refs > 0) {
            throw new RuntimeException('该存储仍有 ' . $refs . ' 个文件引用，请先迁移或标记为 draining');
        }
        Db::query('DELETE FROM storage_backends WHERE id = ?', [$id]);
        Audit::log('storage.backend.deleted', 'storage_backend', $id, [], $actorId);
    }

    /**
     * 连通性与鉴权探测：HEAD 不存在的探针对象，404/200 视为健康。
     *
     * @return array{status:string,http_code:int,message:string}
     */
    public static function test(int $id): array
    {
        $backend = self::find($id);
        if ($backend === null) {
            return ['status' => 'failed', 'http_code' => 0, 'message' => '存储不存在'];
        }
        $probeKey = '__storage_pool_probe__/probe-' . bin2hex(random_bytes(6)) . '.txt';
        $tmp = tempnam(sys_get_temp_dir(), 'sbprobe');
        if ($tmp === false) {
            return ['status' => 'failed', 'http_code' => 0, 'message' => '无法创建探针文件'];
        }
        file_put_contents($tmp, 'probe');
        try {
            // 必须同时验证写权限：只有读权限的密钥不应显示“健康”。
            ObjectStorage::putObject($probeKey, $tmp, 'text/plain', $backend);
            $deleted = ObjectStorage::deleteObjectResult($probeKey, $backend);
            $ok = in_array($deleted['status'], ['deleted', 'not_found'], true);
            $message = $ok ? '连接与读写正常' : '写入成功但删除探针失败：' . $deleted['status'];
            Db::update('storage_backends', [
                'last_health_status' => $ok ? 'healthy' : 'failed',
                'last_error' => $ok ? null : mb_substr($message, 0, 500),
                'last_checked_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$id]);
            return ['status' => $ok ? 'healthy' : 'failed', 'http_code' => (int) ($deleted['http_code'] ?? 0), 'message' => $message];
        } catch (\Throwable $e) {
            Db::update('storage_backends', [
                'last_health_status' => 'failed',
                'last_error' => mb_substr($e->getMessage(), 0, 500),
                'last_checked_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$id]);
            return ['status' => 'failed', 'http_code' => 0, 'message' => mb_substr($e->getMessage(), 0, 200)];
        } finally {
            @unlink($tmp);
        }
    }

    public static function usedBytes(int $backendId): int
    {
        $archive = (int) Db::value(
            "SELECT COALESCE(SUM(
                af.file_size + CASE WHEN af.original_storage_key IS NOT NULL THEN COALESCE(af.original_size, 0) ELSE 0 END
             ), 0) FROM archive_files af
             WHERE af.storage_backend_id = ? AND af.deletion_status = 'active'",
            [$backendId]
        );
        $media = (int) Db::value(
            "SELECT COALESCE(SUM(size_bytes), 0) FROM media
             WHERE storage_backend_id = ? AND status <> 'hidden'",
            [$backendId]
        );
        return max(0, $archive + $media);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function withSecrets(array $row): array
    {
        $row['access_key'] = self::decrypt((string) $row['access_key_encrypted']);
        $row['secret_key'] = self::decrypt((string) $row['secret_key_encrypted']);
        return $row;
    }

    private static function decrypt(string $value): string
    {
        if ($value === '') {
            return '';
        }
        try {
            return SecretBox::decrypt($value);
        } catch (\Throwable $e) {
            throw new RuntimeException('E_SECRET_DECRYPT：存储凭据解密失败，请检查 SETTINGS_ENCRYPTION_KEY');
        }
    }
}
