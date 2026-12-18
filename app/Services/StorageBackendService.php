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
     * production_approved=true 才表示通过真实云/生产验证；当前所有厂商均为 false，
     * 因此 writing 仍会按厂商签名能力放行（仅阿里云 OSS4 因签名不兼容被拒绝），
     * 但后台与文档都必须标明“未生产验证”，不得把协议仿真当作真实云验证。
     *
     * @return array<string,array<string,mixed>>
     */
    /**
     * CDN 基地址安全校验：仅允许干净的源站域名（无凭据、无路径、无查询串、无片段）。
     * 生产环境必须 HTTPS；本地/测试允许 HTTP 以便联调。
     * 私有档案下载不经过 CDN（见 ObjectStorage::presignedGetUrl）。
     */
    public static function normalizeCdnBase(string $raw): string
    {
        $base = rtrim(trim($raw), '/');
        if ($base === '') {
            return '';
        }
        if (preg_match('/[\s\x00-\x1f]/', $base)) {
            throw new RuntimeException('CDN 地址包含非法字符');
        }
        $parts = parse_url($base);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('CDN 地址格式无效');
        }
        $scheme = strtolower((string) $parts['scheme']);
        $allowedSchemes = ((string) config('app.env', '') === 'production') ? ['https'] : ['https', 'http'];
        if (!in_array($scheme, $allowedSchemes, true)) {
            throw new RuntimeException('CDN 地址必须使用 HTTPS');
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $forbidden) {
            if (isset($parts[$forbidden])) {
                throw new RuntimeException('CDN 地址不允许包含凭据、查询串或片段');
            }
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && $path !== '/') {
            throw new RuntimeException('CDN 地址只能填写域名，不能包含路径');
        }
        $port = $parts['port'] ?? null;
        if ($port !== null && !in_array((int) $port, [80, 443], true)) {
            throw new RuntimeException('CDN 地址端口只允许 80 或 443');
        }
        $host = strtolower((string) $parts['host']);
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            throw new RuntimeException('CDN 地址必须使用域名，不能使用 IP');
        }
        if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
            throw new RuntimeException('CDN 域名格式无效');
        }
        return $scheme . '://' . $host . ($port !== null ? ':' . (int) $port : '');
    }

    /**
     * 厂商能力矩阵。能力标签必须反映真实验证程度，禁止把“代码兼容”写成“生产可用”。
     * production_approved 仅在真实云账号集成测试通过并由发布流程批准后置为 true。
     *
     * @return array<string,array{label:string,note:string,code_supported:bool,unit_tested:bool,integration_tested:bool,real_provider_verified:bool,production_approved:bool,verified:bool}>
     */
    public static function providers(): array
    {
        $provider = static function (string $label, string $note, bool $code, bool $unit, bool $integration, bool $real, bool $approved): array {
            return [
                'label' => $label,
                'note' => $note,
                'code_supported' => $code,
                'unit_tested' => $unit,
                'integration_tested' => $integration,
                'real_provider_verified' => $real,
                'production_approved' => $approved,
                // 向后兼容后台表单的“已验证”提示；含义等同 production_approved。
                'verified' => $approved,
            ];
        };
        return [
            'cos' => $provider('腾讯云 COS', 'AWS SigV4 协议实现；仅通过本地 S3 协议仿真，未验证真实 COS', true, true, false, false, false),
            's3' => $provider('AWS S3', 'AWS SigV4 协议实现；仅通过本地 S3 协议仿真，未接入真实 AWS', true, true, false, false, false),
            'minio' => $provider('MinIO', 'S3 兼容协议；本地仿真覆盖，未验证真实 MinIO 集群', true, true, false, false, false),
            'r2' => $provider('Cloudflare R2', 'S3 兼容，未单独验证', true, false, false, false, false),
            'oss' => $provider('阿里云 OSS', 'OSS4 签名未实现，禁止写入', false, false, false, false, false),
            'custom' => $provider('其他 S3 兼容', '未验证', true, false, false, false, false),
        ];
    }

    /** @return list<string> 已通过真实云验证、可用于生产的厂商（当前为空集合） */
    public static function verifiedProviders(): array
    {
        $out = [];
        foreach (self::providers() as $id => $meta) {
            if (!empty($meta['production_approved'])) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** 厂商是否已取得真实云/生产验证；未验证时后台与日志应明确提示。 */
    public static function isProductionApproved(string $provider): bool
    {
        return in_array(strtolower($provider), self::verifiedProviders(), true);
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
            // 单行密钥损坏不应拖垮整页管理列表：标记后由运维修复该后端。
            try {
                self::decrypt((string) $row['access_key_encrypted']);
                self::decrypt((string) $row['secret_key_encrypted']);
                $row['credentials_ok'] = true;
            } catch (\Throwable $e) {
                $row['credentials_ok'] = false;
                $row['last_error'] = '凭据解密失败，请检查 SETTINGS_ENCRYPTION_KEY';
            }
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
        $cdnBase = self::normalizeCdnBase((string) ($input['public_cdn_base'] ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw new RuntimeException('存储名称不能为空且不超过 80 字');
        }
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new RuntimeException('不支持的存储厂商');
        }
        if ($endpoint === '' || filter_var($endpoint, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $endpoint)) {
            throw new RuntimeException('Endpoint 必须是 http(s) 服务地址');
        }
        $endpointParts = parse_url($endpoint);
        if (!is_array($endpointParts) || !isset($endpointParts['host']) || (string) $endpointParts['host'] === '') {
            throw new RuntimeException('Endpoint 必须包含合法主机名');
        }
        $endpointScheme = strtolower((string) ($endpointParts['scheme'] ?? ''));
        if ($endpointScheme !== 'https' && (string) config('app.env', '') === 'production') {
            throw new RuntimeException('生产环境 Endpoint 必须使用 HTTPS，凭据与对象不得明文传输');
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $forbidden) {
            if (isset($endpointParts[$forbidden])) {
                throw new RuntimeException('Endpoint 不允许包含凭据、查询串或片段');
            }
        }
        $endpointPath = (string) ($endpointParts['path'] ?? '');
        if ($endpointPath !== '' && $endpointPath !== '/') {
            // 当前签名实现只使用 scheme/host/port，带路径会被静默丢弃，必须在保存时拒绝。
            throw new RuntimeException('Endpoint 不能包含路径，请改用对象前缀（object_prefix）');
        }
        // 防 SSRF：非本地/测试环境对象存储 Endpoint 不得指向回环/内网/链路本地地址（含解析后 IP）。
        $isLocalEnv = in_array((string) config('app.env', ''), ['local', 'testing'], true);
        $host = strtolower(trim((string) $endpointParts['host'], '[]'));
        $hostIp = filter_var($host, FILTER_VALIDATE_IP) ? $host : '';
        if (!$isLocalEnv) {
            if ($hostIp === '') {
                $resolved = @gethostbynamel($host);
                if (is_array($resolved) && $resolved !== []) {
                    foreach ($resolved as $ip) {
                        if (!self::isPublicIp($ip)) {
                            throw new RuntimeException('Endpoint 解析到内网或保留地址，已拒绝');
                        }
                    }
                }
            } elseif (!self::isPublicIp($hostIp)) {
                throw new RuntimeException('Endpoint 不允许指向回环、内网或保留地址');
            }
        }
        if ($bucket === '') {
            throw new RuntimeException('Bucket 不能为空');
        }
        if (!in_array($style, ['auto', 'virtual', 'path'], true)) {
            throw new RuntimeException('寻址方式无效');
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
            if ((int) Db::value('SELECT COUNT(*) FROM storage_backends WHERE name = ?', [$name]) > 0) {
                throw new RuntimeException('存储名称已存在，请换一个名称');
            }
            $id = Db::insert('storage_backends', $row);
            $action = 'storage.backend.created';
        } else {
            if ((int) Db::value('SELECT COUNT(*) FROM storage_backends WHERE name = ? AND id <> ?', [$name, $id]) > 0) {
                throw new RuntimeException('存储名称已存在，请换一个名称');
            }
            Db::update('storage_backends', $row, 'id = ?', [$id]);
            $action = 'storage.backend.updated';
        }
        if (!self::isProductionApproved($provider)) {
            Audit::log('storage.backend.unverified_provider', 'storage_backend', $id, [
                'provider' => $provider,
                'note' => '厂商未取得真实云/生产验证，仅协议级实现',
            ], $actorId);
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
        // v2.8：未完成的迁移任务、持有中的容量预留、未清理的探针记录都会因删除后端而悬空。
        $activeMigrations = (int) Db::value(
            "SELECT COUNT(*) FROM storage_object_migrations
             WHERE (source_backend_id = ? OR target_backend_id = ?)
               AND status NOT IN ('completed', 'cancelled', 'skipped')",
            [$id, $id]
        );
        if ($activeMigrations > 0) {
            throw new RuntimeException('该存储仍有 ' . $activeMigrations . ' 个未完成迁移任务，请先完成或终止后再删除');
        }
        $held = (int) Db::value(
            "SELECT COUNT(*) FROM storage_reservations
             WHERE backend_id = ? AND status = 'held' AND (expires_at IS NULL OR expires_at > NOW())",
            [$id]
        );
        if ($held > 0) {
            throw new RuntimeException('该存储仍有 ' . $held . ' 个进行中的容量预留，请等待上传完成或过期后再删除');
        }
        // 探针记录属于后端台账；删除后端前清理自身探针行，避免遗留不可追溯的对象记录。
        Db::query("DELETE FROM storage_probe_objects WHERE backend_id = ?", [$id]);
        Db::query('DELETE FROM storage_backends WHERE id = ?', [$id]);
        Audit::log('storage.backend.deleted', 'storage_backend', $id, [], $actorId);
    }

    /**
     * 真实读写探测（v2.8）。
     *
     * 只有完整链路全部通过才允许记为 healthy：
     * PUT -> HEAD(存在+大小) -> GET(读回+字节数+SHA-256) -> DELETE(确认删除)。
     * 删除失败只进入 cleanup_pending，不代表读写异常，也不得显示为 healthy。
     * draining 后端只做只读探测，避免普通巡检制造新对象；disabled 不探测。
     *
     * @return array{status:string,http_code:int,message:string,probe_key?:string,mode?:string}
     */
    public static function test(int $id): array
    {
        $backend = self::find($id);
        if ($backend === null) {
            return ['status' => 'unhealthy', 'http_code' => 0, 'message' => '存储不存在'];
        }
        $state = (string) ($backend['status'] ?? 'active');
        if ($state === 'disabled') {
            self::recordHealth($id, 'unknown', 'disabled 后端不执行探针', ['mode' => 'none']);
            return ['status' => 'unknown', 'http_code' => 0, 'message' => '后端已禁用，未执行探针'];
        }
        if ($state === 'draining') {
            return self::probeReadOnly($id, $backend);
        }

        $probeKey = '__storage_pool_probe__/' . $id . '/probe-' . bin2hex(random_bytes(8)) . '.txt';
        $payload = random_bytes(random_int(24, 64));
        $sha = hash('sha256', $payload);
        $tmp = tempnam(sys_get_temp_dir(), 'sbprobe');
        if ($tmp === false) {
            self::recordHealth($id, 'unhealthy', '无法创建探针临时文件', ['mode' => 'full']);
            return ['status' => 'unhealthy', 'http_code' => 0, 'message' => '无法创建探针文件'];
        }
        file_put_contents($tmp, $payload);
        $probeId = self::probeLedgerStart($id, $probeKey, strlen($payload), $sha);

        try {
            // 1) 写入
            try {
                ObjectStorage::putObject($probeKey, $tmp, 'application/octet-stream', $backend);
            } catch (\Throwable $e) {
                self::probeLedgerUpdate($probeId, 'abandoned', 'PUT 失败：' . $e->getMessage());
                self::recordHealth($id, 'unhealthy', '探针写入失败：' . mb_substr($e->getMessage(), 0, 180), ['mode' => 'full', 'stage' => 'put', 'probe_key' => $probeKey]);
                return ['status' => 'unhealthy', 'http_code' => 0, 'message' => '探针写入失败', 'probe_key' => $probeKey, 'mode' => 'full'];
            }

            // 2) HEAD：对象存在且大小正确
            $head = ObjectStorage::headObject($probeKey, $backend);
            if ($head['status'] !== 'exists' || (int) $head['size'] !== strlen($payload)) {
                self::probeLedgerUpdate($probeId, 'written', 'HEAD 校验失败：' . $head['status']);
                self::safeDeleteProbe($id, $probeKey, $backend, $probeId);
                self::recordHealth($id, 'unhealthy', '探针 HEAD 校验失败：' . $head['status'], ['mode' => 'full', 'stage' => 'head', 'probe_key' => $probeKey]);
                return ['status' => 'unhealthy', 'http_code' => (int) ($head['http_code'] ?? 0), 'message' => '探针 HEAD 校验失败', 'probe_key' => $probeKey, 'mode' => 'full'];
            }

            // 3) GET：真实读回内容，校验长度与 SHA-256
            $get = ObjectStorage::getObjectResult($probeKey, $backend);
            $contentOk = $get['status'] === 'verified'
                && (int) $get['size'] === strlen($payload)
                && is_string($get['sha256'])
                && hash_equals($sha, (string) $get['sha256']);
            if (!$contentOk) {
                self::probeLedgerUpdate($probeId, 'written', 'GET 校验失败：' . $get['status']);
                self::safeDeleteProbe($id, $probeKey, $backend, $probeId);
                self::recordHealth($id, 'unhealthy', '探针内容读回校验失败（长度或 SHA-256 不一致）', ['mode' => 'full', 'stage' => 'get', 'probe_key' => $probeKey, 'get_status' => $get['status']]);
                return ['status' => 'unhealthy', 'http_code' => (int) $get['http_code'], 'message' => '探针内容读回校验失败', 'probe_key' => $probeKey, 'mode' => 'full'];
            }

            // 4) 删除并确认
            $deleted = ObjectStorage::deleteObjectResult($probeKey, $backend);
            $deleteOk = in_array($deleted['status'], ['deleted', 'not_found'], true);
            self::probeLedgerUpdate($probeId, $deleteOk ? 'deleted' : 'delete_failed', $deleteOk ? null : '删除状态：' . $deleted['status']);
            $health = $deleteOk ? 'healthy' : 'cleanup_pending';
            self::recordHealth($id, $health, $deleteOk ? '连接与读写正常' : '读写正常但探针删除未确认：' . $deleted['status'], [
                'mode' => 'full',
                'probe_key' => $probeKey,
                'size' => strlen($payload),
                'sha256' => $sha,
                'delete_status' => $deleted['status'],
            ]);
            return [
                'status' => $health,
                'http_code' => (int) ($deleted['http_code'] ?? 0),
                'message' => $deleteOk ? '连接与读写正常' : '读写正常但探针删除未确认',
                'probe_key' => $probeKey,
                'mode' => 'full',
            ];
        } catch (\Throwable $e) {
            self::recordHealth($id, 'unhealthy', '探针异常：' . mb_substr($e->getMessage(), 0, 180), ['mode' => 'full']);
            return ['status' => 'unhealthy', 'http_code' => 0, 'message' => mb_substr($e->getMessage(), 0, 200), 'probe_key' => $probeKey, 'mode' => 'full'];
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * draining 后端只读探测：签名 HEAD 一个固定探针前缀对象。
     * 200/404 都证明鉴权与读取链路可用；403/签名错误视为 unhealthy。
     *
     * @param array<string,mixed> $backend
     * @return array{status:string,http_code:int,message:string,mode:string}
     */
    private static function probeReadOnly(int $id, array $backend): array
    {
        $probeKey = '__storage_pool_probe__/' . $id . '/readonly-check';
        $head = ObjectStorage::headObject($probeKey, $backend);
        if (in_array($head['status'], ['exists', 'missing'], true)) {
            self::recordHealth($id, 'healthy', '只读探测正常（draining 不写入）', ['mode' => 'readonly']);
            return ['status' => 'healthy', 'http_code' => (int) ($head['http_code'] ?? 0), 'message' => '只读探测正常', 'mode' => 'readonly'];
        }
        self::recordHealth($id, 'unhealthy', '只读探测失败：' . $head['status'], ['mode' => 'readonly']);
        return ['status' => 'unhealthy', 'http_code' => (int) ($head['http_code'] ?? 0), 'message' => '只读探测失败：' . $head['status'], 'mode' => 'readonly'];
    }

    /** @param array<string,mixed> $backend */
    private static function safeDeleteProbe(int $id, string $probeKey, array $backend, ?int $probeId): void
    {
        $deleted = ObjectStorage::deleteObjectResult($probeKey, $backend);
        $ok = in_array($deleted['status'], ['deleted', 'not_found'], true);
        self::probeLedgerUpdate($probeId, $ok ? 'deleted' : 'delete_failed', $ok ? null : '删除状态：' . $deleted['status']);
    }

    /** 探针台账：记录对象生命周期，删除失败的对象可被清理任务追踪。 */
    private static function probeLedgerStart(int $backendId, string $probeKey, int $size, string $sha): ?int
    {
        try {
            return Db::insert('storage_probe_objects', [
                'backend_id' => $backendId,
                'probe_key' => $probeKey,
                'size_bytes' => $size,
                'sha256' => $sha,
                'status' => 'written',
            ]);
        } catch (\Throwable $e) {
            error_log('probe ledger insert failed: ' . $e->getMessage());
            return null;
        }
    }

    private static function probeLedgerUpdate(?int $probeId, string $status, ?string $error): void
    {
        if ($probeId === null) {
            return;
        }
        try {
            $data = ['status' => $status, 'last_error' => $error === null ? null : mb_substr($error, 0, 255)];
            if ($status === 'deleted') {
                $data['deleted_at'] = date('Y-m-d H:i:s');
            }
            Db::update('storage_probe_objects', $data, 'id = ?', [$probeId]);
        } catch (\Throwable $e) {
            error_log('probe ledger update failed: ' . $e->getMessage());
        }
    }

    private static function recordHealth(int $id, string $health, string $detail, array $meta = []): void
    {
        Db::update('storage_backends', [
            'last_health_status' => $health,
            'last_health_detail' => mb_substr(json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', 0, 1000),
            'last_error' => $health === 'healthy' ? null : mb_substr($detail, 0, 500),
            'last_checked_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);
        Audit::log('storage.backend.probe', 'storage_backend', $id, ['health' => $health, 'detail' => mb_substr($detail, 0, 200)] + $meta);
    }

    /**
     * 清理探针残留：只处理探针专用前缀且台账中未删除的对象，默认 dry-run。
     * 绝不按模糊前缀批量删除业务档案对象。
     *
     * @return array{dry_run:bool,candidates:int,deleted:int,failed:int,items:list<array<string,mixed>>}
     */
    public static function cleanupProbeResidue(int $backendId, bool $apply = false, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $backend = self::find($backendId);
        if ($backend === null) {
            return ['dry_run' => !$apply, 'candidates' => 0, 'deleted' => 0, 'failed' => 0, 'items' => [['error' => 'E_BACKEND_MISSING']]];
        }
        $rows = Db::fetchAll(
            "SELECT * FROM storage_probe_objects
             WHERE backend_id = ? AND status IN ('written','verified','delete_failed','abandoned')
             ORDER BY id ASC LIMIT {$limit}",
            [$backendId]
        );
        $items = [];
        $deleted = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $key = (string) $row['probe_key'];
            if (!str_starts_with($key, '__storage_pool_probe__/')) {
                // 台账被篡改或历史脏数据：拒绝删除，留待人工核验。
                $items[] = ['id' => (int) $row['id'], 'key' => $key, 'result' => 'refused_prefix'];
                $failed++;
                continue;
            }
            if (!$apply) {
                $items[] = ['id' => (int) $row['id'], 'key' => $key, 'result' => 'would_delete'];
                continue;
            }
            $result = ObjectStorage::deleteObjectResult($key, $backend);
            $ok = in_array($result['status'], ['deleted', 'not_found'], true);
            self::probeLedgerUpdate((int) $row['id'], $ok ? 'deleted' : 'delete_failed', $ok ? null : '清理删除状态：' . $result['status']);
            $items[] = ['id' => (int) $row['id'], 'key' => $key, 'result' => $result['status']];
            $ok ? $deleted++ : $failed++;
        }
        if ($apply && ($deleted > 0 || $failed > 0)) {
            Audit::log('storage.probe.cleanup', 'storage_backend', $backendId, ['deleted' => $deleted, 'failed' => $failed]);
        }
        return ['dry_run' => !$apply, 'candidates' => count($rows), 'deleted' => $deleted, 'failed' => $failed, 'items' => $items];
    }

    /**
     * 容量口径明细（v2.8）。
     *
     * usedBytes() 是“会计口径”：主档案 + 原始副本 + 媒体，排除软删除/隐藏，
     * 与远端真实占用可能不同（孤儿对象、迁移残留、临时对象、探针）。
     * 本方法把各口径拆开，供后台展示与对账使用，禁止把单一数字宣称为真实占用。
     *
     * @return array<string,mixed>
     */
    public static function usageBreakdown(int $backendId): array
    {
        $main = Db::fetch(
            "SELECT COUNT(*) AS files, COALESCE(SUM(file_size),0) AS bytes
             FROM archive_files WHERE storage_backend_id = ? AND deletion_status = 'active'",
            [$backendId]
        ) ?? ['files' => 0, 'bytes' => 0];
        $original = Db::fetch(
            "SELECT COUNT(*) AS files, COALESCE(SUM(original_size),0) AS bytes
             FROM archive_files WHERE storage_backend_id = ? AND deletion_status = 'active'
               AND original_storage_key IS NOT NULL",
            [$backendId]
        ) ?? ['files' => 0, 'bytes' => 0];
        $media = Db::fetch(
            "SELECT COUNT(*) AS files, COALESCE(SUM(size_bytes),0) AS bytes
             FROM media WHERE storage_backend_id = ? AND status <> 'hidden'",
            [$backendId]
        ) ?? ['files' => 0, 'bytes' => 0];
        $hidden = Db::fetch(
            "SELECT COUNT(*) AS files, COALESCE(SUM(size_bytes),0) AS bytes
             FROM media WHERE storage_backend_id = ? AND status = 'hidden'",
            [$backendId]
        ) ?? ['files' => 0, 'bytes' => 0];
        $pending = Db::fetch(
            "SELECT COUNT(*) AS files, COALESCE(SUM(file_size + COALESCE(original_size,0)),0) AS bytes
             FROM archive_files WHERE storage_backend_id = ? AND deletion_status <> 'active'",
            [$backendId]
        ) ?? ['files' => 0, 'bytes' => 0];
        $held = (int) Db::value(
            "SELECT COALESCE(SUM(backend_bytes),0) FROM storage_reservations
             WHERE backend_id = ? AND status = 'held' AND (expires_at IS NULL OR expires_at > NOW())",
            [$backendId]
        );
        $cleanupPending = (int) Db::value(
            "SELECT COUNT(*) FROM storage_object_migrations
             WHERE (source_backend_id = ? OR target_backend_id = ?) AND status IN ('source_cleanup_pending','manual_review_required','retryable_failed')",
            [$backendId, $backendId]
        );
        $probeResidue = (int) Db::value(
            "SELECT COUNT(*) FROM storage_probe_objects WHERE backend_id = ? AND status IN ('written','verified','delete_failed','abandoned')",
            [$backendId]
        );
        return [
            'backend_id' => $backendId,
            'main_files' => (int) $main['files'],
            'main_bytes' => (int) $main['bytes'],
            'original_files' => (int) $original['files'],
            'original_bytes' => (int) $original['bytes'],
            'media_files' => (int) $media['files'],
            'media_bytes' => (int) $media['bytes'],
            'hidden_files' => (int) $hidden['files'],
            'hidden_bytes' => (int) $hidden['bytes'],
            'deleting_files' => (int) $pending['files'],
            'deleting_bytes' => (int) $pending['bytes'],
            'held_reservation_bytes' => $held,
            'accounted_bytes' => self::usedBytes($backendId),
            'migration_problem_tasks' => $cleanupPending,
            'probe_residue_objects' => $probeResidue,
            'note' => 'accounted_bytes 为数据库会计口径，不等于远端桶内真实占用；真实占用以对账工具输出为准。',
        ];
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

    private static function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}
