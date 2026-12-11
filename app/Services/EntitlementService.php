<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * 统一套餐 / 配额 / 权益判定（YXT-279）。
 *
 * 所有上传、展示、后台变更都应通过本服务读取套餐与权益，避免各模块各自解释
 * storage_quotas 与 config('quota.plans')。
 *
 * 降级策略（不删除用户资料）：
 * - 套餐过期或降级后，已用容量超过新额度时进入 overquota 只读状态；
 * - 既有文件保留、可下载/导出；
 * - 新上传被 413 拒绝，直到用户清理空间或续费；
 * - 不因到期或降级自动删除任何纪念资料。
 */
final class EntitlementService
{
    /** @return array<string,mixed> */
    public static function forOwner(string $ownerType, int $ownerId): array
    {
        $ownerType = $ownerType === 'family' ? 'family' : 'user';
        $quota = StorageQuotaService::getQuota($ownerType, $ownerId);
        $plan = StorageQuotaService::plans()[(string) $quota['plan_slug']] ?? [];

        $expired = !empty($quota['expires_at']) && strtotime((string) $quota['expires_at']) < time();
        $used = (int) $quota['used_bytes'];
        $limit = (int) $quota['quota_bytes'];

        return [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'plan_slug' => (string) $quota['plan_slug'],
            'plan_name' => (string) $quota['plan_name'],
            'effective' => !$expired,
            'expired' => $expired,
            'expires_at' => $quota['expires_at'],
            'quota_bytes' => $limit,
            'used_bytes' => $used,
            'remaining_bytes' => max(0, $limit - $used),
            'overquota' => $used > $limit,
            'writable' => !$expired && $used <= $limit,
            'readable' => true,
            'exportable' => true,
            'max_file_bytes' => self::maxFileBytes($ownerType, $plan),
            'members_limit' => (int) ($plan['members_limit'] ?? 0),
            'features' => self::features($plan),
            'downgrade_policy' => 'retain_readonly',
        ];
    }

    /**
     * 上传前校验：套餐有效性、文件大小上限。容量本身由 reservation 原子校验。
     */
    public static function assertCanWrite(string $ownerType, int $ownerId, int $incomingBytes): void
    {
        $entitlement = self::forOwner($ownerType, $ownerId);
        if (!$entitlement['writable']) {
            throw new \App\Core\HttpException(413, '当前套餐已到期或空间超额，资料仍可查看和导出；请续费或清理后继续上传。');
        }
        $max = (int) $entitlement['max_file_bytes'];
        if ($max > 0 && $incomingBytes > $max) {
            throw new \App\Core\HttpException(413, sprintf('单个文件超过当前套餐上限（%s）。', StorageQuotaService::formatBytes($max)));
        }
    }

    /** 家族/个人实际计费与容量主体（YXT-280）。 */
    public static function billingOwner(string $ownerType, int $ownerId): array
    {
        if ($ownerType === 'family') {
            $ownerUserId = (int) (Db::value('SELECT owner_user_id FROM families WHERE id = ? LIMIT 1', [$ownerId]) ?? 0);
            return [
                'storage_owner_type' => 'family',
                'storage_owner_id' => $ownerId,
                'billing_owner_type' => 'user',
                'billing_owner_id' => $ownerUserId,
                'scope' => 'family',
            ];
        }
        return [
            'storage_owner_type' => 'user',
            'storage_owner_id' => $ownerId,
            'billing_owner_type' => 'user',
            'billing_owner_id' => $ownerId,
            'scope' => 'personal',
        ];
    }

    /** @param array<string,mixed> $plan */
    private static function maxFileBytes(string $ownerType, array $plan): int
    {
        $key = $ownerType === 'family' ? 'family_max_file_bytes' : 'max_file_bytes';
        $planValue = (int) ($plan[$key] ?? $plan['max_file_bytes'] ?? 0);
        if ($planValue > 0) {
            return $planValue;
        }
        return max(1, (int) config('quota.default_max_file_bytes', 268435456));
    }

    /** @param array<string,mixed> $plan @return list<string> */
    private static function features(array $plan): array
    {
        $features = $plan['features'] ?? ['archive', 'memorial', 'timeline', 'export'];
        if (!is_array($features)) {
            return ['archive', 'memorial', 'timeline', 'export'];
        }
        return array_values(array_map('strval', $features));
    }
}
