<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;

final class ServiceRequest
{
    public const DELIVERY_STAGES = [
        'submitted' => '已收到预约',
        'quoted' => '已书面报价（待确认）',
        'in_progress' => '整理制作中',
        'sample_ready' => '样稿已出（待验收）',
        'completed' => '已完成交付',
        'cancelled' => '已取消',
    ];

    public static function create(?int $userId, ?int $memorialId, string $name, string $contact, string $type, ?string $message): int
    {
        return Db::insert('service_requests', [
            'user_id' => $userId,
            'memorial_id' => $memorialId,
            'name' => $name,
            'contact' => $contact,
            'service_type' => $type,
            'message' => $message ?: null,
        ]);
    }

    public static function find(int $id): ?array
    {
        return Db::fetch('SELECT * FROM service_requests WHERE id = ? LIMIT 1', [$id]);
    }

    /** @return list<array<string,mixed>> */
    public static function forUser(int $userId, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        return Db::fetchAll(
            "SELECT * FROM service_requests WHERE user_id = ? ORDER BY created_at DESC LIMIT {$limit}",
            [$userId]
        );
    }

    public static function paginate(?string $status, int $limit, int $offset): array
    {
        $where = '1 = 1';
        $params = [];
        if ($status !== null && $status !== '') {
            $where .= ' AND status = ?';
            $params[] = $status;
        }
        return Db::fetchAll(
            "SELECT * FROM service_requests WHERE {$where} ORDER BY created_at DESC LIMIT {$limit} OFFSET {$offset}",
            $params
        );
    }

    public static function count(?string $status = null): int
    {
        if ($status === null) {
            return (int) Db::value('SELECT COUNT(*) FROM service_requests');
        }
        return (int) Db::value('SELECT COUNT(*) FROM service_requests WHERE status = ?', [$status]);
    }

    public static function setStatus(int $id, string $status, int $handlerId): void
    {
        Db::update('service_requests', [
            'status' => $status,
            'handled_by' => $handlerId,
            'handled_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);
    }

    public static function updateProgress(
        int $id,
        string $status,
        string $deliveryStage,
        ?int $quotedPriceCents,
        ?string $quoteNote,
        ?string $sampleNote,
        int $handlerId
    ): void {
        if (!isset(self::DELIVERY_STAGES[$deliveryStage])) {
            $deliveryStage = 'submitted';
        }
        $data = [
            'status' => $status,
            'delivery_stage' => $deliveryStage,
            'quoted_price_cents' => $quotedPriceCents,
            'quote_note' => $quoteNote !== null && trim($quoteNote) !== '' ? mb_substr(trim($quoteNote), 0, 500) : null,
            'sample_note' => $sampleNote !== null && trim($sampleNote) !== '' ? mb_substr(trim($sampleNote), 0, 500) : null,
            'handled_by' => $handlerId,
            'handled_at' => date('Y-m-d H:i:s'),
        ];
        Db::update('service_requests', $data, 'id = ?', [$id]);
    }

    public static function confirmByUser(int $id, int $userId): bool
    {
        $row = self::find($id);
        if ($row === null || (int) ($row['user_id'] ?? 0) !== $userId) {
            return false;
        }
        $stage = (string) ($row['delivery_stage'] ?? 'submitted');
        if (!in_array($stage, ['quoted', 'sample_ready'], true)) {
            return false;
        }
        $nextStage = $stage === 'quoted' ? 'in_progress' : 'completed';
        Db::update('service_requests', [
            'delivery_stage' => $nextStage,
            'customer_confirmed_at' => date('Y-m-d H:i:s'),
        ], 'id = ? AND user_id = ?', [$id, $userId]);
        return true;
    }
}
