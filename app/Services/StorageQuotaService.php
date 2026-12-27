<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;

/**
 * 个人与家族存储空间配额与套餐服务。
 * 支持真实磁盘占用统计、上传前容量拦截（413）与支付后自动升级配额。
 */
final class StorageQuotaService
{
    /** @return array<string,array<string,mixed>> */
    public static function plans(): array
    {
        Settings::load();
        $plans = config('quota.plans', []);
        return is_array($plans) ? $plans : [];
    }

    /** 基础免费额度（纪念馆个人空间 / 家族档案库），读取后台配置后的实时值。 */
    public static function defaultQuotaBytes(string $ownerType): int
    {
        Settings::load();
        $key = $ownerType === 'family' ? 'quota.default_family_bytes' : 'quota.default_user_bytes';
        $fallback = $ownerType === 'family' ? 2147483648 : 524288000;
        $bytes = (int) config($key, $fallback);
        return $bytes > 0 ? $bytes : $fallback;
    }

    /** 指定套餐在某一空间类型下的容量；套餐缺失或非法时回退到已存额度。 */
    public static function planQuotaBytes(string $ownerType, string $planSlug, int $fallback): int
    {
        $plan = self::plans()[$planSlug] ?? null;
        if (!is_array($plan)) {
            return $fallback;
        }
        $bytes = $ownerType === 'family'
            ? ($plan['family_quota_bytes'] ?? $plan['quota_bytes'] ?? $fallback)
            : ($plan['quota_bytes'] ?? $fallback);
        $bytes = (int) $bytes;
        return $bytes > 0 ? $bytes : $fallback;
    }

    /**
     * 计算已存储配额行在当前时刻的有效上限，与 getQuota 展示口径保持一致。
     * 付费套餐跟随当前套餐配置；已过期套餐回退基础免费额度；免费行以已存额度为准。
     *
     * @param array<string,mixed> $row
     */
    private static function effectiveQuotaBytes(array $row, string $ownerType): int
    {
        $defaultQuota = self::defaultQuotaBytes($ownerType);
        $planSlug = (string) ($row['plan_slug'] ?? 'free');
        $storedBytes = (int) ($row['quota_bytes'] ?? $defaultQuota);
        if (!empty($row['expires_at']) && strtotime((string) $row['expires_at']) < time()) {
            return $defaultQuota;
        }
        if ($planSlug === 'free') {
            return $storedBytes > 0 ? $storedBytes : $defaultQuota;
        }
        return self::planQuotaBytes($ownerType, $planSlug, $storedBytes);
    }

    /**
     * 读取或初始化个人/家族配额，并同步当前真实已用字节数。
     *
     * @return array{owner_type:string,owner_id:int,plan_slug:string,plan_name:string,quota_bytes:int,used_bytes:int,percent:int,expires_at:?string}
     */
    public static function getQuota(string $ownerType, int $ownerId): array
    {
        $ownerType = $ownerType === 'family' ? 'family' : 'user';
        $used = self::computeActualUsedBytes($ownerType, $ownerId);
        $defaultQuota = self::defaultQuotaBytes($ownerType);

        try {
            $row = Db::fetch(
                'SELECT * FROM storage_quotas WHERE owner_type = ? AND owner_id = ? LIMIT 1',
                [$ownerType, $ownerId]
            );
            if ($row === null) {
                Db::query(
                    'INSERT IGNORE INTO storage_quotas (owner_type, owner_id, plan_slug, quota_bytes, used_bytes) VALUES (?, ?, ?, ?, ?)',
                    [$ownerType, $ownerId, 'free', $defaultQuota, $used]
                );
                $row = Db::fetch(
                    'SELECT * FROM storage_quotas WHERE owner_type = ? AND owner_id = ? LIMIT 1',
                    [$ownerType, $ownerId]
                );
            } elseif ((int) $row['used_bytes'] !== $used) {
                Db::update('storage_quotas', ['used_bytes' => $used], 'id = ?', [(int) $row['id']]);
            }
        } catch (\Throwable) {
            $row = null;
        }

        $planSlug = (string) ($row['plan_slug'] ?? 'free');
        // 若付费套餐已过期，回退默认免费额度
        $expired = !empty($row['expires_at']) && strtotime((string) $row['expires_at']) < time();
        if ($expired) {
            $planSlug = 'free';
        }
        $quotaBytes = self::effectiveQuotaBytes($row ?? [], $ownerType);

        $plans = self::plans();
        $planName = (string) ($plans[$planSlug]['name'] ?? '基础纪念空间');
        $percent = $quotaBytes > 0 ? min(100, (int) round($used * 100 / $quotaBytes)) : 100;

        return [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'plan_slug' => $planSlug,
            'plan_name' => $planName,
            'quota_bytes' => $quotaBytes,
            'used_bytes' => $used,
            'percent' => $percent,
            'expires_at' => $row['expires_at'] ?? null,
        ];
    }

    public static function assertCanUpload(string $ownerType, int $ownerId, int $incomingBytes): void
    {
        if ($ownerId <= 0 || $incomingBytes <= 0) {
            return;
        }
        $q = self::getQuota($ownerType, $ownerId);
        $ownerType = $ownerType === 'family' ? 'family' : 'user';
        $held = (int) (Db::value(
            "SELECT COALESCE(SUM(bytes), 0) FROM storage_reservations
             WHERE owner_type = ? AND owner_id = ? AND status = 'held'
               AND (expires_at IS NULL OR expires_at > NOW())",
            [$ownerType, $ownerId]
        ) ?? 0);
        if ($q['used_bytes'] + $held + $incomingBytes > $q['quota_bytes']) {
            throw new HttpException(
                413,
                sprintf(
                    '存储空间已满（已用 %s + 处理中 %s / 上限 %s），请清理旧文件或前往“账号与账单”扩容。',
                    self::formatBytes($q['used_bytes']),
                    self::formatBytes($held),
                    self::formatBytes($q['quota_bytes'])
                )
            );
        }
    }

    public static function refreshUsage(string $ownerType, int $ownerId): void
    {
        if ($ownerId <= 0) {
            return;
        }
        $ownerType = $ownerType === 'family' ? 'family' : 'user';
        $used = self::computeActualUsedBytes($ownerType, $ownerId);
        $defaultQuota = self::defaultQuotaBytes($ownerType);
        try {
            Db::query(
                'INSERT INTO storage_quotas (owner_type, owner_id, plan_slug, quota_bytes, used_bytes)
                 VALUES (?, ?, \'free\', ?, ?)
                 ON DUPLICATE KEY UPDATE used_bytes = VALUES(used_bytes)',
                [$ownerType, $ownerId, $defaultQuota, $used]
            );
        } catch (\Throwable) {
            // 配额表未就绪时忽略
        }
    }

    public static function reservation(string $key): ?array
    {
        if ($key === '') {
            return null;
        }
        return Db::fetch('SELECT * FROM storage_reservations WHERE reservation_key = ? LIMIT 1', [$key]);
    }

    /**
     * 并发安全的容量预留：配额行 SELECT ... FOR UPDATE + 有效预留汇总 + 唯一幂等键。
     *
     * @return array{key:string,status:string,bytes:int,owner_type:string,owner_id:int,reused:bool}
     */
    public static function reserve(
        string $ownerType,
        int $ownerId,
        int $bytes,
        string $key,
        string $scope = 'space',
        int $ttlSeconds = 3600,
        ?int $resourceId = null
    ): array {
        if ($ownerId <= 0 || $bytes <= 0 || $key === '') {
            return ['key' => $key, 'status' => 'skipped', 'bytes' => max(0, $bytes),
                'owner_type' => $ownerType, 'owner_id' => $ownerId, 'reused' => false];
        }
        $ownerType = $ownerType === 'family' ? 'family' : 'user';
        $ttlSeconds = max(60, $ttlSeconds);

        return Db::transaction(static function () use ($ownerType, $ownerId, $bytes, $key, $scope, $ttlSeconds, $resourceId): array {
            // 先保证配额行存在，再锁定该行，所有并发上传在同一行上串行化。
            Db::query(
                'INSERT IGNORE INTO storage_quotas (owner_type, owner_id, plan_slug, quota_bytes, used_bytes)
                 VALUES (?, ?, \'free\', ?, 0)',
                [$ownerType, $ownerId, self::defaultQuotaBytes($ownerType)]
            );
            $quota = Db::fetch(
                'SELECT * FROM storage_quotas WHERE owner_type = ? AND owner_id = ? LIMIT 1 FOR UPDATE',
                [$ownerType, $ownerId]
            );
            if ($quota === null) {
                throw new HttpException(500, '容量配额行不可用，已阻止上传');
            }

            $existing = Db::fetch(
                'SELECT * FROM storage_reservations WHERE reservation_key = ? LIMIT 1 FOR UPDATE',
                [$key]
            );
            if ($existing !== null) {
                $existingStatus = (string) $existing['status'];
                if ($existingStatus === 'committed') {
                    return ['key' => $key, 'status' => $existingStatus, 'bytes' => (int) $existing['bytes'],
                        'owner_type' => $ownerType, 'owner_id' => $ownerId, 'reused' => true];
                }
                if ($existingStatus === 'held') {
                    if ((int) $existing['bytes'] !== $bytes) {
                        throw new HttpException(409, '同一上传任务的容量预留大小不一致，已拒绝');
                    }
                    // 会话已预留后再降低额度/变更套餐时，合并阶段必须重新校验，禁止超额落库。
                    $usedNow = self::computeActualUsedBytes($ownerType, $ownerId);
                    $heldNow = (int) (Db::value(
                        "SELECT COALESCE(SUM(bytes), 0) FROM storage_reservations
                         WHERE owner_type = ? AND owner_id = ? AND status = 'held'
                           AND (expires_at IS NULL OR expires_at > NOW()) FOR UPDATE",
                        [$ownerType, $ownerId]
                    ) ?? 0);
                    $limitNow = self::effectiveQuotaBytes($quota, $ownerType);
                    if ($usedNow + $heldNow > $limitNow) {
                        throw new HttpException(413, sprintf(
                            '存储空间不足（已用 %s + 处理中 %s / 上限 %s），请清理旧文件或扩容。',
                            self::formatBytes($usedNow),
                            self::formatBytes($heldNow),
                            self::formatBytes($limitNow)
                        ));
                    }
                    return ['key' => $key, 'status' => $existingStatus, 'bytes' => (int) $existing['bytes'],
                        'owner_type' => $ownerType, 'owner_id' => $ownerId, 'reused' => true];
                }
                throw new HttpException(409, '上传预留已结束，请重新发起上传');
            }

            $used = self::computeActualUsedBytes($ownerType, $ownerId);
            $held = (int) (Db::value(
                "SELECT COALESCE(SUM(bytes), 0) FROM storage_reservations
                 WHERE owner_type = ? AND owner_id = ? AND status = 'held'
                   AND (expires_at IS NULL OR expires_at > NOW()) FOR UPDATE",
                [$ownerType, $ownerId]
            ) ?? 0);
            $quotaBytes = max(1, self::effectiveQuotaBytes($quota, $ownerType));
            if ($used + $held + $bytes > $quotaBytes) {
                throw new HttpException(413, sprintf(
                    '存储空间不足（已用 %s + 处理中 %s / 上限 %s），请清理旧文件或扩容。',
                    self::formatBytes($used),
                    self::formatBytes($held),
                    self::formatBytes($quotaBytes)
                ));
            }

            Db::insert('storage_reservations', [
                'reservation_key' => $key,
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'resource_scope' => mb_substr($scope, 0, 32),
                'resource_id' => $resourceId,
                'bytes' => $bytes,
                'status' => 'held',
                'expires_at' => date('Y-m-d H:i:s', time() + $ttlSeconds),
            ]);

            return ['key' => $key, 'status' => 'held', 'bytes' => $bytes,
                'owner_type' => $ownerType, 'owner_id' => $ownerId, 'reused' => false];
        });
    }

    /** 上传成功后把预留转为正式占用；幂等。 */
    public static function commitReservation(string $key, ?int $resourceId = null): bool
    {
        if ($key === '') {
            return false;
        }
        $updated = Db::update('storage_reservations', [
            'status' => 'committed',
            'resource_id' => $resourceId,
            'committed_at' => date('Y-m-d H:i:s'),
        ], "reservation_key = ? AND status = 'held'", [$key]);
        if ($updated === 0) {
            $status = Db::value('SELECT status FROM storage_reservations WHERE reservation_key = ? LIMIT 1', [$key]);
            return (string) $status === 'committed';
        }
        $row = Db::fetch('SELECT owner_type, owner_id FROM storage_reservations WHERE reservation_key = ? LIMIT 1', [$key]);
        if ($row !== null) {
            self::refreshUsage((string) $row['owner_type'], (int) $row['owner_id']);
        }
        return true;
    }

    /** 上传失败/取消/过期释放预留；幂等，不会重复扣减。 */
    public static function releaseReservation(string $key, string $reason = 'cancelled'): bool
    {
        if ($key === '') {
            return true;
        }
        $updated = Db::update('storage_reservations', [
            'status' => 'released',
            'released_at' => date('Y-m-d H:i:s'),
        ], "reservation_key = ? AND status = 'held'", [$key]);
        if ($updated > 0) {
            Audit::log('quota.reservation_released', 'storage_reservation', null, [
                'reservation_key' => $key,
                'reason' => mb_substr($reason, 0, 120),
            ]);
        }
        return true;
    }

    /** 回收过期预留（分片会话超时/进程退出）。 */
    public static function releaseExpiredReservations(): int
    {
        $rows = Db::fetchAll(
            "SELECT reservation_key FROM storage_reservations
             WHERE status = 'held' AND expires_at IS NOT NULL AND expires_at <= NOW() LIMIT 500"
        );
        $count = 0;
        foreach ($rows as $row) {
            if (self::releaseReservation((string) $row['reservation_key'], 'expired')) {
                $count++;
            }
        }
        return $count;
    }

    public static function applyPlan(string $ownerType, int $ownerId, string $planSlug): void
    {
        $plans = self::plans();
        if (!isset($plans[$planSlug])) {
            throw new HttpException(422, '不支持的存储套餐');
        }
        $ownerType = $ownerType === 'family' ? 'family' : 'user';
        $plan = $plans[$planSlug];
        $newQuota = self::planQuotaBytes($ownerType, $planSlug, (int) ($plan['quota_bytes'] ?? 0));
        $days = (int) ($plan['duration_days'] ?? 365);
        $used = self::computeActualUsedBytes($ownerType, $ownerId);

        $expiresAt = null;
        $pdo = Db::pdo();
        $apply = static function () use ($ownerType, $ownerId, $planSlug, $newQuota, $used, $days): ?string {
            $row = Db::fetch(
                'SELECT id, expires_at FROM storage_quotas WHERE owner_type = ? AND owner_id = ? LIMIT 1 FOR UPDATE',
                [$ownerType, $ownerId]
            );
            $expiresAt = null;
            if ($days > 0) {
                // 续费从现有到期日顺延；已过期或首次购买从当前时间起算。
                $base = time();
                if ($row !== null && !empty($row['expires_at'])) {
                    $existing = strtotime((string) $row['expires_at']);
                    if ($existing !== false && $existing > $base) {
                        $base = $existing;
                    }
                }
                $expiresAt = date('Y-m-d H:i:s', $base + $days * 86400);
            }
            if ($row === null) {
                Db::insert('storage_quotas', [
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'plan_slug' => $planSlug,
                    'quota_bytes' => $newQuota,
                    'used_bytes' => $used,
                    'expires_at' => $expiresAt,
                ]);
            } else {
                // 套餐切换必须精确覆盖额度，降级不能被历史更高额度锁死。
                Db::update('storage_quotas', [
                    'plan_slug' => $planSlug,
                    'quota_bytes' => $newQuota,
                    'used_bytes' => $used,
                    'expires_at' => $expiresAt,
                ], 'id = ?', [(int) $row['id']]);
            }
            return $expiresAt;
        };
        // 支付核销已在外层事务中时复用该事务，避免嵌套 beginTransaction。
        $expiresAt = $pdo->inTransaction() ? $apply() : Db::transaction($apply);

        Audit::log('quota.plan_applied', $ownerType, $ownerId, [
            'plan' => $planSlug,
            'quota_bytes' => $newQuota,
            'expires_at' => $expiresAt,
        ]);
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }

    private static function computeActualUsedBytes(string $ownerType, int $ownerId): int
    {
        if ($ownerType === 'family') {
            return (int) (Db::value(
                "SELECT COALESCE(SUM(af.file_size), 0)
                 FROM archive_files af
                 INNER JOIN archives a ON a.id = af.archive_id
                 WHERE a.family_id = ? AND a.status <> 'deleted'",
                [$ownerId]
            ) ?? 0);
        }
        return (int) (Db::value(
            "SELECT COALESCE(SUM(size_bytes), 0) FROM media WHERE uploader_id = ? AND status <> 'deleted'",
            [$ownerId]
        ) ?? 0);
    }
}
