<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;

final class Message
{
    public static function find(int $id): ?array
    {
        return Db::fetch('SELECT * FROM messages WHERE id = ? LIMIT 1', [$id]);
    }

    public static function create(int $memorialId, ?int $userId, string $authorName, string $content, ?string $ipHash, string $status, string $visibility = 'public'): int
    {
        $row = [
            'memorial_id' => $memorialId,
            'user_id' => $userId,
            'author_name' => $authorName,
            'content' => $content,
            'status' => $status,
            'ip_hash' => $ipHash,
        ];
        if ($visibility === 'private') {
            $row['visibility'] = 'private';
        }
        return Db::insert('messages', $row);
    }

    public static function visiblePaginate(int $memorialId, int $limit, int $offset): array
    {
        try {
            return Db::fetchAll(
                "SELECT * FROM messages WHERE memorial_id = ? AND status = 'visible' AND visibility = 'public'
                 ORDER BY created_at DESC, id DESC LIMIT {$limit} OFFSET {$offset}",
                [$memorialId]
            );
        } catch (\Throwable) {
            return Db::fetchAll(
                "SELECT * FROM messages WHERE memorial_id = ? AND status = 'visible'
                 ORDER BY created_at DESC, id DESC LIMIT {$limit} OFFSET {$offset}",
                [$memorialId]
            );
        }
    }

    public static function visibleCount(int $memorialId): int
    {
        try {
            return (int) Db::value(
                "SELECT COUNT(*) FROM messages WHERE memorial_id = ? AND status = ? AND visibility = 'public'",
                [$memorialId, 'visible']
            );
        } catch (\Throwable) {
            return (int) Db::value(
                'SELECT COUNT(*) FROM messages WHERE memorial_id = ? AND status = ?',
                [$memorialId, 'visible']
            );
        }
    }

    public static function recentVisible(int $memorialId, int $limit = 5): array
    {
        try {
            return Db::fetchAll(
                "SELECT * FROM messages WHERE memorial_id = ? AND status = 'visible' AND visibility = 'public'
                 ORDER BY created_at DESC, id DESC LIMIT {$limit}",
                [$memorialId]
            );
        } catch (\Throwable) {
            return Db::fetchAll(
                "SELECT * FROM messages WHERE memorial_id = ? AND status = 'visible'
                 ORDER BY created_at DESC, id DESC LIMIT {$limit}",
                [$memorialId]
            );
        }
    }

    /**
     * 成员留言簿分页：馆主/管理员可看全部私密内容，普通成员仅能看自己的私密留言。
     * 成员仍可看到 pending/hidden 等状态，便于管理端展示。
     *
     * @return list<array<string,mixed>>
     */
    public static function paginateForViewer(int $memorialId, int $userId, bool $canManage, int $limit, int $offset): array
    {
        $sql = 'SELECT * FROM messages WHERE memorial_id = ?';
        $params = [$memorialId];
        if (!$canManage) {
            $sql .= " AND (visibility = 'public' OR user_id = ?)";
            $params[] = $userId;
        }
        $sql .= " ORDER BY created_at DESC, id DESC LIMIT {$limit} OFFSET {$offset}";
        return Db::fetchAll($sql, $params);
    }

    public static function countForViewer(int $memorialId, int $userId, bool $canManage): int
    {
        $sql = 'SELECT COUNT(*) FROM messages WHERE memorial_id = ?';
        $params = [$memorialId];
        if (!$canManage) {
            $sql .= " AND (visibility = 'public' OR user_id = ?)";
            $params[] = $userId;
        }
        return (int) Db::value($sql, $params);
    }

    /**
     * 获取当前登录用户可见的私密寄语（馆主/管理员可见本馆全部私密信，普通用户仅可见自己写的）。
     *
     * @return list<array<string,mixed>>
     */
    public static function privateForViewer(int $memorialId, int $userId, bool $canManage): array
    {
        try {
            if ($canManage) {
                return Db::fetchAll(
                    "SELECT * FROM messages WHERE memorial_id = ? AND visibility = 'private' AND status = 'visible'
                     ORDER BY created_at DESC, id DESC LIMIT 50",
                    [$memorialId]
                );
            }
            return Db::fetchAll(
                "SELECT * FROM messages WHERE memorial_id = ? AND visibility = 'private' AND user_id = ? AND status = 'visible'
                 ORDER BY created_at DESC, id DESC LIMIT 50",
                [$memorialId, $userId]
            );
        } catch (\Throwable) {
            return [];
        }
    }

    public static function forModeration(int $memorialId): array
    {
        return Db::fetchAll(
            'SELECT * FROM messages WHERE memorial_id = ? ORDER BY created_at DESC LIMIT 100',
            [$memorialId]
        );
    }

    public static function pendingAll(int $limit = 50): array
    {
        return Db::fetchAll(
            "SELECT msg.*, m.slug, d.full_name
             FROM messages msg
             JOIN memorials m ON m.id = msg.memorial_id
             JOIN person_directory d ON d.deceased_id = m.deceased_id
             WHERE msg.status = 'pending'
             ORDER BY msg.created_at ASC LIMIT {$limit}"
        );
    }

    public static function pendingCount(): int
    {
        return (int) Db::value("SELECT COUNT(*) FROM messages WHERE status = 'pending'");
    }

    public static function setStatus(int $id, string $status, int $auditorId): void
    {
        Db::update('messages', [
            'status' => $status,
            'audited_by' => $auditorId,
            'audited_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);
    }
}
