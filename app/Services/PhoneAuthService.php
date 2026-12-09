<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\RateLimitKeys;
use App\Core\RateLimiter;
use App\Core\Sms;
use App\Models\User;

/**
 * 手机号短信验证码登录与自动建号服务。
 * 验证码仅存 HMAC-SHA256 摘要；5 分钟有效，单码最多试错 5 次。
 */
final class PhoneAuthService
{
    public static function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/[\s\-]/', '', trim($raw)) ?? '';
        if (str_starts_with($digits, '+86')) {
            $digits = substr($digits, 3);
        }
        if (!preg_match('/^1[3-9]\d{9}$/', $digits)) {
            throw new HttpException(422, '请输入有效的 11 位中国大陆手机号');
        }
        return $digits;
    }

    /**
     * @return array{phone:string,expires_in:int,debug_code?:string}
     */
    public static function sendCode(string $rawPhone, string $purpose = 'login', string $ip = ''): array
    {
        if (!(bool) config('auth.phone_login_enabled', true)) {
            throw new HttpException(403, '平台当前已关闭手机号短信登录功能');
        }
        if (strtolower(trim((string) config('sms.driver', 'log'))) === 'none') {
            throw new HttpException(503, '短信发送通道当前已停用，请改用其他登录方式');
        }
        if (!in_array($purpose, ['login', 'register', 'bind'], true)) {
            $purpose = 'login';
        }
        $phone = self::normalizePhone($rawPhone);
        if (!RateLimiter::hit(RateLimitKeys::make('sms_phone_' . $phone, $ip), 3, 300)
            || !RateLimiter::hit(RateLimitKeys::make('sms_ip', $ip), 10, 600)) {
            throw new HttpException(429, '验证码发送过于频繁，请几分钟后再试');
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hash = self::hashCode($phone, $purpose, $code);
        $expiresAt = date('Y-m-d H:i:s', time() + 300);

        Db::insert('phone_otp_codes', [
            'phone' => $phone,
            'purpose' => $purpose,
            'code_hash' => $hash,
            'attempts' => 0,
            'expires_at' => $expiresAt,
            'ip_address' => mb_substr($ip, 0, 64),
        ]);

        Sms::send($phone, "您的登录验证码为 {$code}，5 分钟内有效，请勿告知他人。", 'otp_' . $purpose);
        Audit::log('auth.sms_code_sent', 'phone', 0, ['phone_tail' => substr($phone, -4), 'purpose' => $purpose]);

        $out = ['phone' => $phone, 'expires_in' => 300];
        $env = (string) config('app.env', '');
        $driver = strtolower(trim((string) config('sms.driver', 'log')));
        if (in_array($env, ['local', 'testing'], true) && $driver === 'log') {
            $out['debug_code'] = $code;
        }
        return $out;
    }

    /**
     * 校验验证码并查找或自动创建对应账号（不依赖密码，适合老年亲友快速登录）。
     *
     * @return array<string,mixed>
     */
    public static function verifyAndLogin(string $rawPhone, string $code, string $ip = ''): array
    {
        if (!(bool) config('auth.phone_login_enabled', true)) {
            throw new HttpException(403, '平台当前已关闭手机号短信登录功能');
        }
        $phone = self::normalizePhone($rawPhone);
        $code = trim($code);
        if (!preg_match('/^\d{6}$/', $code)) {
            throw new HttpException(422, '请输入 6 位数字验证码');
        }
        if (!RateLimiter::hit(RateLimitKeys::make('sms_verify_' . $phone, $ip), 10, 300)) {
            throw new HttpException(429, '验证码尝试次数过多，请稍后再试');
        }

        $row = Db::fetch(
            "SELECT * FROM phone_otp_codes
             WHERE phone = ? AND purpose = 'login' AND used_at IS NULL
             ORDER BY id DESC LIMIT 1",
            [$phone]
        );
        if ($row === null || strtotime((string) $row['expires_at']) < time()) {
            throw new HttpException(422, '验证码已失效，请重新获取');
        }
        if ((int) $row['attempts'] >= 5) {
            throw new HttpException(422, '验证码错误次数过多，请重新获取');
        }

        $expected = self::hashCode($phone, 'login', $code);
        if (!hash_equals((string) $row['code_hash'], $expected)) {
            Db::query('UPDATE phone_otp_codes SET attempts = attempts + 1 WHERE id = ?', [(int) $row['id']]);
            throw new HttpException(422, '验证码不正确');
        }

        $updated = Db::update(
            'phone_otp_codes',
            ['used_at' => date('Y-m-d H:i:s')],
            'id = ? AND used_at IS NULL',
            [(int) $row['id']]
        );
        if ($updated === 0) {
            throw new HttpException(422, '验证码已被使用，请重新获取');
        }

        $user = User::findByPhone($phone);
        if ($user === null) {
            $autoRegister = (bool) config('auth.allow_register', true)
                && (bool) config('auth.phone_auto_register', true);
            if (!$autoRegister) {
                throw new HttpException(403, '该手机号尚未绑定账号，且平台当前未开放手机号自动注册');
            }
            $userId = self::createUserByPhone($phone);
            $user = User::find($userId);
        }
        if ($user === null || ($user['status'] ?? '') !== 'active') {
            throw new HttpException(403, '该账号已被停用，请联系平台');
        }

        Audit::log('auth.phone_login', 'user', (int) $user['id'], ['phone_tail' => substr($phone, -4)], (int) $user['id']);
        return $user;
    }

    private static function createUserByPhone(string $phone): int
    {
        $email = 'phone-' . $phone . '@phone.local';
        $existing = User::findByEmail($email);
        if ($existing !== null) {
            User::update((int) $existing['id'], ['phone' => $phone]);
            return (int) $existing['id'];
        }
        $randomPassword = bin2hex(random_bytes(24));
        $id = User::create($email, $randomPassword, '手机用户' . substr($phone, -4));
        User::update($id, ['phone' => $phone]);
        Audit::log('user.phone_register', 'user', $id, ['phone_tail' => substr($phone, -4)], $id);
        return $id;
    }

    private static function hashCode(string $phone, string $purpose, string $code): string
    {
        return hash_hmac('sha256', $phone . '|' . $purpose . '|' . $code, (string) config('app.key'));
    }
}
