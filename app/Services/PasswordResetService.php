<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiAuth;
use App\Core\Audit;
use App\Core\Db;

/**
 * 密码找回与重置服务：
 * - 明文令牌仅在签发时返回一次用于发信，数据库中只存 SHA-256 摘要；
 * - 签发新令牌时立即作废该用户历史未使用令牌；
 * - 消费在行锁事务内一次性完成，同时撤销该用户全部 API Bearer Token。
 */
final class PasswordResetService
{
    public const TTL_SECONDS = 1800;

    /**
     * @param array<string,mixed> $user
     * @return array{token:string, expires_at:string}
     */
    public static function issue(array $user, string $ip): array
    {
        $userId = (int) ($user['id'] ?? 0);
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + self::TTL_SECONDS);
        $ipHash = hash('sha256', $ip . '|' . (string) config('app.key', ''));

        Db::transaction(static function () use ($userId, $tokenHash, $ipHash, $now, $expiresAt): void {
            Db::update(
                'password_resets',
                ['used_at' => $now],
                'user_id = ? AND used_at IS NULL',
                [$userId]
            );
            Db::insert('password_resets', [
                'user_id' => $userId,
                'token_hash' => $tokenHash,
                'ip_hash' => $ipHash,
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ]);
        });

        Audit::log('auth.password_reset_requested', 'user', $userId, ['expires_at' => $expiresAt], $userId);

        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    /**
     * 校验令牌是否仍有效且对应账号处于 active 状态。
     *
     * @return array<string,mixed>|null
     */
    public static function findValid(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $token) !== 1) {
            return null;
        }
        $now = date('Y-m-d H:i:s');
        return Db::fetch(
            'SELECT pr.id AS reset_id, pr.user_id, pr.expires_at, u.email, u.display_name, u.status
             FROM password_resets pr
             INNER JOIN users u ON u.id = pr.user_id
             WHERE pr.token_hash = ?
               AND pr.used_at IS NULL
               AND pr.expires_at > ?
               AND u.status = ?
             LIMIT 1',
            [hash('sha256', strtolower($token)), $now, 'active']
        );
    }

    /**
     * 一次性消费令牌并更新密码，同时撤销该用户所有未撤销的 API Token。
     * 令牌无效/过期/已消费时返回 null。
     *
     * @return array<string,mixed>|null
     */
    public static function consumeAndReset(string $token, string $newPassword): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $token) !== 1) {
            return null;
        }
        $tokenHash = hash('sha256', strtolower($token));
        $now = date('Y-m-d H:i:s');
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);

        $result = Db::transaction(static function () use ($tokenHash, $now, $passwordHash): ?array {
            $row = Db::fetch(
                'SELECT pr.id AS reset_id, pr.user_id, u.email, u.display_name, u.status
                 FROM password_resets pr
                 INNER JOIN users u ON u.id = pr.user_id
                 WHERE pr.token_hash = ?
                   AND pr.used_at IS NULL
                   AND pr.expires_at > ?
                 LIMIT 1
                 FOR UPDATE',
                [$tokenHash, $now]
            );
            if ($row === null || (string) ($row['status'] ?? '') !== 'active') {
                return null;
            }

            $userId = (int) $row['user_id'];
            Db::update(
                'password_resets',
                ['used_at' => $now],
                'user_id = ? AND used_at IS NULL',
                [$userId]
            );
            Db::update(
                'users',
                ['password_hash' => $passwordHash],
                'id = ?',
                [$userId]
            );
            ApiAuth::revokeAllFor($userId);

            return [
                'id' => $userId,
                'email' => (string) $row['email'],
                'display_name' => (string) $row['display_name'],
            ];
        });

        if ($result !== null) {
            Audit::log('auth.password_reset_completed', 'user', (int) $result['id'], [], (int) $result['id']);
        }

        return $result;
    }
}
