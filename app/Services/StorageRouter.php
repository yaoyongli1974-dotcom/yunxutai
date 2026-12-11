<?php
declare(strict_types=1);

namespace App\Services;

/**
 * 存储池选路（v2.8，fill-first）。
 *
 * 策略：按 priority、id 升序，依次寻找可用容量足够容纳本次写入的后端；
 * 容量为 NULL 表示不限制。没有 active 后端时返回 null，调用方回退旧单后端配置。
 * 选路只考虑逻辑容量，不代替 owner 配额校验。
 */
final class StorageRouter
{
    /** @return list<array<string,mixed>> 按 fill-first 排序且当前可容纳 bytes 的后端 */
    public static function candidates(int $bytes, array $excludeIds = []): array
    {
        $bytes = max(0, $bytes);
        $exclude = array_fill_keys(array_map('intval', $excludeIds), true);
        $out = [];
        foreach (StorageBackendService::activeBackends() as $backend) {
            $id = (int) $backend['id'];
            if (isset($exclude[$id])) {
                continue;
            }
            $capacity = $backend['capacity_bytes'] !== null ? (int) $backend['capacity_bytes'] : null;
            if ($capacity !== null) {
                $used = StorageBackendService::usedBytes($id);
                if ($used + $bytes > $capacity) {
                    continue;
                }
            }
            $out[] = $backend;
        }
        return $out;
    }

    /** @param array<int,int> $excludeIds */
    public static function pick(int $bytes, array $excludeIds = []): ?array
    {
        return self::candidates($bytes, $excludeIds)[0] ?? null;
    }

    public static function hasPool(): bool
    {
        return (int) \App\Core\Db::value("SELECT COUNT(*) FROM storage_backends WHERE status = 'active'") > 0;
    }

    /** @param array<string,mixed>|null $backend */
    public static function remaining(?array $backend): ?int
    {
        if ($backend === null || $backend['capacity_bytes'] === null) {
            return null;
        }
        return max(0, (int) $backend['capacity_bytes'] - StorageBackendService::usedBytes((int) $backend['id']));
    }
}
