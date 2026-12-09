<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\Notify;
use App\Models\User;

/**
 * 账号邮箱验证服务：
 * 令牌仅以 SHA-256 哈希落库，24 小时有效，事务内单次消费并回写 users.email_verified_at。
 */
final class EmailVerificationService
{
    private const TTL_SECONDS = 86400;

    /**
     * @param array<string,mixed> $user
     * @return array{token:string, expires_at:string, sent:bool}
     */
    public static function issue(array $user): array
    {
        $userId = (int) ($user['id'] ?? 0);
        $email = mb_strtolower(trim((string) ($user['email'] ?? '')));
        if ($userId <= 0 || $email === '' || str_ends_with($email, '@wx.local')) {
            return ['token' => '', 'expires_at' => '', 'sent' => false];
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $expiresAt = date('Y-m-d H:i:s', time() + self::TTL_SECONDS);

        Db::transaction(static function () use ($userId, $email, $hash, $expiresAt): void {
            Db::query('DELETE FROM email_verifications WHERE user_id = ? AND verified_at IS NULL', [$userId]);
            Db::insert('email_verifications', [
                'user_id' => $userId,
                'email' => $email,
                'token_hash' => $hash,
                'expires_at' => $expiresAt,
            ]);
        });

        $base = rtrim((string) config('app.url', ''), '/');
        $link = $base . url('/verify-email/' . $token);
        $body = "你好，" . (string) ($user['display_name'] ?? '用户') . "：\n\n"
            . "请点击以下链接验证你的云叙台账号邮箱（24 小时内有效，单次使用）：\n"
            . $link . "\n\n"
            . "如非本人操作，请忽略此邮件。\n—— 云叙台";

        $sent = false;
        try {
            $sent = Notify::send($email, '验证你的云叙台邮箱', $body);
        } catch (\Throwable) {
            $sent = false;
        }

        Audit::log('account.email_verify.issue', 'user', $userId, ['sent' => $sent], $userId);
        return ['token' => $token, 'expires_at' => $expiresAt, 'sent' => $sent];
    }

    /**
     * 消费一次性邮箱验证令牌，成功返回用户记录，无效或过期返回 null。
     * @return array<string,mixed>|null
     */
    public static function verify(string $token): ?array
    {
        $token = trim($token);
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);

        $userId = Db::transaction(static function () use ($hash): int {
            $row = Db::fetch(
                'SELECT id, user_id, email, expires_at, verified_at FROM email_verifications WHERE token_hash = ? LIMIT 1 FOR UPDATE',
                [$hash]
            );
            if ($row === null || $row['verified_at'] !== null) {
                return 0;
            }
            if (strtotime((string) $row['expires_at']) < time()) {
                return 0;
            }
            $now = date('Y-m-d H:i:s');
            Db::update('email_verifications', ['verified_at' => $now], 'id = ?', [(int) $row['id']]);
            Db::update(
                'users',
                ['email_verified_at' => $now],
                'id = ? AND email = ?',
                [(int) $row['user_id'], (string) $row['email']]
            );
            return (int) $row['user_id'];
        });

        if ($userId <= 0) {
            return null;
        }
        Audit::log('account.email_verify.complete', 'user', $userId, [], $userId);
        return User::find($userId);
    }
}
