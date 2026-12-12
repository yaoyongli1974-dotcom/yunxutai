<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use RuntimeException;

/**
 * 存储池选路（v2.8，fill-first）。
 *
 * 策略：先按 priority、id 升序选择“已配置容量且仍可容纳本次写入”的后端；
 * 所有有限容量后端都放不下时，才使用 capacity_bytes=NULL 的“不限容量”后端兜底。
 * 这样后加入的有限容量后端不会被一个未填容量的旧后端永久挡住。
 *
 * 容量预留通过锁定 storage_backends 行 + storage_reservations.backend_bytes
 * 实现，与 owner 配额预留同一事务键，避免并发超卖。
 */
final class StorageRouter
{
    /**
     * 按 fill-first 排序返回当前可容纳 bytes 的后端（不预留，仅供查询/展示）。
     *
     * @param array<int,int> $excludeIds
     * @return list<array<string,mixed>>
     */
    public static function candidates(int $bytes, array $excludeIds = []): array
    {
        $bytes = max(0, $bytes);
        $exclude = array_fill_keys(array_map('intval', $excludeIds), true);
        $finite = [];
        $unbounded = [];
        foreach (StorageBackendService::activeBackends() as $backend) {
            $id = (int) $backend['id'];
            if (isset($exclude[$id])) {
                continue;
            }
            if ($backend['capacity_bytes'] === null) {
                $unbounded[] = $backend;
                continue;
            }
            $capacity = (int) $backend['capacity_bytes'];
            if (StorageBackendService::usedBytes($id) + self::heldBytes($id) + $bytes <= $capacity) {
                $finite[] = $backend;
            }
        }
        return array_merge($finite, $unbounded);
    }

    /** @param array<int,int> $excludeIds */
    public static function pick(int $bytes, array $excludeIds = []): ?array
    {
        return self::candidates($bytes, $excludeIds)[0] ?? null;
    }

    public static function hasPool(): bool
    {
        return (int) Db::value("SELECT COUNT(*) FROM storage_backends WHERE status = 'active'") > 0;
    }

    /** @param array<string,mixed>|null $backend */
    public static function remaining(?array $backend): ?int
    {
        if ($backend === null || $backend['capacity_bytes'] === null) {
            return null;
        }
        return max(0, (int) $backend['capacity_bytes'] - StorageBackendService::usedBytes((int) $backend['id']) - self::heldBytes((int) $backend['id']));
    }

    /**
     * 为一次上传预留后端容量；同一 reservation_key 幂等。
     * 返回选中的后端（含解密凭据），无可用后端返回 null。
     *
     * @param array<int,int> $excludeIds 本次上传已尝试失败的后端
     * @return array<string,mixed>|null
     */
    public static function reserve(string $key, int $bytes, array $excludeIds = []): ?array
    {
        if ($key === '' || $bytes <= 0) {
            return null;
        }
        $exclude = array_fill_keys(array_map('intval', $excludeIds), true);

        return Db::transaction(static function () use ($key, $bytes, $exclude): ?array {
            $reservation = Db::fetch(
                'SELECT * FROM storage_reservations WHERE reservation_key = ? LIMIT 1 FOR UPDATE',
                [$key]
            );
            if ($reservation === null) {
                throw new RuntimeException('E_RESERVATION_MISSING：容量预留不存在，已阻止上传');
            }
            if ((string) $reservation['status'] !== 'held') {
                // 已完成/已释放的上传不再重复占用后端容量。
                return null;
            }

            $rows = Db::fetchAll("SELECT * FROM storage_backends WHERE status = 'active' ORDER BY priority ASC, id ASC");
            $finite = [];
            $unbounded = [];
            foreach ($rows as $row) {
                if (isset($exclude[(int) $row['id']])) {
                    continue;
                }
                if ($row['capacity_bytes'] === null) {
                    $unbounded[] = $row;
                } else {
                    $finite[] = $row;
                }
            }

            foreach (array_merge($finite, $unbounded) as $candidate) {
                $id = (int) $candidate['id'];
                // 行锁串行化同一后端的并发预留；锁顺序固定为 priority,id。
                $locked = Db::fetch('SELECT * FROM storage_backends WHERE id = ? LIMIT 1 FOR UPDATE', [$id]);
                if ($locked === null || (string) $locked['status'] !== 'active') {
                    continue;
                }
                $capacity = $locked['capacity_bytes'] !== null ? (int) $locked['capacity_bytes'] : null;
                if ($capacity !== null) {
                    $used = StorageBackendService::usedBytes($id) + self::heldBytes($id, $key);
                    if ($used + $bytes > $capacity) {
                        continue;
                    }
                }
                Db::update('storage_reservations', [
                    'backend_id' => $id,
                    'backend_bytes' => $bytes,
                ], 'reservation_key = ? AND status = \'held\'', [$key]);

                return StorageBackendService::find($id);
            }
            return null;
        });
    }

    /**
     * 在指定后端上预留容量（pending 重试沿用原后端）。
     */
    public static function reserveOn(int $backendId, string $key, int $bytes): bool
    {
        if ($backendId <= 0 || $key === '' || $bytes <= 0) {
            return false;
        }
        return (bool) Db::transaction(static function () use ($backendId, $key, $bytes): bool {
            $reservation = Db::fetch(
                'SELECT * FROM storage_reservations WHERE reservation_key = ? LIMIT 1 FOR UPDATE',
                [$key]
            );
            if ($reservation === null || (string) $reservation['status'] !== 'held') {
                return false;
            }
            $backend = Db::fetch('SELECT * FROM storage_backends WHERE id = ? LIMIT 1 FOR UPDATE', [$backendId]);
            // v2.8：draining 表示“停止新写入”，只有 active 后端可以接受新的容量预留/上传。
            if ($backend === null || (string) $backend['status'] !== 'active') {
                return false;
            }
            if ($backend['capacity_bytes'] !== null) {
                $used = StorageBackendService::usedBytes($backendId) + self::heldBytes($backendId, $key);
                if ($used + $bytes > (int) $backend['capacity_bytes']) {
                    return false;
                }
            }
            Db::update('storage_reservations', [
                'backend_id' => $backendId,
                'backend_bytes' => $bytes,
            ], 'reservation_key = ? AND status = \'held\'', [$key]);
            return true;
        });
    }

    /** 释放后端预留（保留 owner 预留，由调用方决定是否一并释放）。 */
    public static function releaseBackend(string $key): void
    {
        if ($key === '') {
            return;
        }
        Db::update('storage_reservations', [
            'backend_id' => null,
            'backend_bytes' => 0,
        ], "reservation_key = ? AND status = 'held'", [$key]);
    }

    /** 某后端当前持有中的预留字节。 */
    public static function heldBytes(int $backendId, string $excludeKey = ''): int
    {
        $sql = "SELECT COALESCE(SUM(backend_bytes), 0) FROM storage_reservations
                WHERE backend_id = ? AND status = 'held'
                  AND (expires_at IS NULL OR expires_at > NOW())";
        $params = [$backendId];
        if ($excludeKey !== '') {
            $sql .= ' AND reservation_key <> ?';
            $params[] = $excludeKey;
        }
        return (int) (Db::value($sql, $params) ?? 0);
    }
}
