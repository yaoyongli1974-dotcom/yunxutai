<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 按需延迟 Session 管理：
 * - 匿名公开页与 /api/v1/* 请求不主动创建 Session，避免写盘、下发 Set-Cookie 及破坏缓存；
 * - 客户端已携带会话 Cookie（登录用户/表单回跳）或代码触发 Csrf/Captcha/Flash/Auth 写入时自动开启。
 */
final class Session
{
    private static bool $configured = false;

    public static function configure(): void
    {
        if (self::$configured || PHP_SAPI === 'cli') {
            return;
        }
        self::$configured = true;

        // 仅可信反向代理的 X-Forwarded-Proto 才参与 secure 判定，避免客户端伪造头绕过 HTTPS cookie 保护。
        $secure = config('app.env') === 'production'
            || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (config('app.trusted_proxy', false) && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        session_name((string) config('security.session_name', 'jingsi_session'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');

        // 多实例部署可选：配置 REDIS_URL 后改用 Redis 共享会话；留空时仍使用 PHP 默认文件存储。
        $redisUrl = trim((string) config('kv.redis_url', ''));
        if ($redisUrl !== '') {
            session_set_save_handler(
                new \App\Core\Kv\RedisSessionHandler(new \App\Core\Kv\RespClient($redisUrl)),
                true
            );
        }
    }

    public static function isActive(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    public static function hasCookie(): bool
    {
        $name = session_name();
        if (!is_string($name)) {
            return false;
        }
        $raw = $_COOKIE[$name] ?? null;
        return is_string($raw) && preg_match('/^[A-Za-z0-9,-]{16,128}$/', $raw) === 1;
    }

    /**
     * 仅在非 API 请求且客户端已携带会话 Cookie 时自动恢复会话。
     */
    public static function startIfPresent(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        if ($path === '/api' || str_starts_with($path, '/api/')) {
            return;
        }
        if (self::hasCookie()) {
            self::ensureStarted();
        }
    }

    public static function ensureStarted(): void
    {
        if (PHP_SAPI === 'cli' || self::isActive()) {
            return;
        }
        self::configure();
        if (!headers_sent()) {
            session_start();
        }
    }
}
