<?php
declare(strict_types=1);

// v2.1.7：应用内置版本。发布门禁以 --expect-version 显式校验本常量、配置默认版本、
// .env.example 与运行时 APP_VERSION 覆盖值；任何不一致都阻止正式放行，不静默覆盖。
const APP_VERSION = 'v2.1.7';

$envFile = BASE_PATH . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if ($value !== '' && in_array($value[0], ['"', "'"], true) && str_ends_with($value, $value[0])) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $path = BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

require BASE_PATH . '/app/helpers.php';

$GLOBALS['config'] = require BASE_PATH . '/config/config.php';

date_default_timezone_set(config('app.timezone', 'Asia/Shanghai'));
mb_internal_encoding('UTF-8');

if (PHP_SAPI !== 'cli') {
    // 双域名收敛：www 前缀 301 到 APP_URL 主域名（在开启会话前完成，避免 301 响应写 Cookie）。
    $wwwLocation = www_redirect_location();
    if ($wwwLocation !== null) {
        header('Location: ' . $wwwLocation, true, 301);
        exit;
    }

    // 不暴露 PHP 版本（等价 php.ini expose_php=Off，且无需重启 FPM）。
    header_remove('X-Powered-By');

    // 仅可信反向代理的 X-Forwarded-Proto 才参与 secure 判定，避免客户端伪造头绕过 HTTPS cookie 保护。
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (config('app.trusted_proxy', false) && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_name((string) config('security.session_name', 'jingsi_session'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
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

    // 后台「AI 设置」等平台设置：DB 值覆盖 .env 默认（表不存在/未配置则静默跳过）。
    if (is_file(BASE_PATH . '/app/Core/Settings.php')) {
        try {
            // 常驻进程（php -S / php-fpm worker）里静态缓存会跨请求残留，
            // 每次请求重新从 platform_settings 读取，保证后台改设置即时生效。
            \App\Core\Settings::reset();
            \App\Core\Settings::load();
        } catch (\Throwable) {
            // 数据库暂不可用时保持 env 默认值。
        }
    }

    session_start();

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; media-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
    // HSTS 统一由边缘（deploy/nginx.conf 或 1Panel 站点配置）下发，应用层不再重复发送。

    // 请求关联 ID：优先采用合法的客户端 X-Request-Id，否则生成一个，贯穿审计/日志/响应头。
    $clientRequestId = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
    $GLOBALS['request_id'] = preg_match('/^[A-Za-z0-9_-]{1,32}$/', $clientRequestId) === 1
        ? $clientRequestId
        : bin2hex(random_bytes(16));
    header('X-Request-Id: ' . $GLOBALS['request_id']);
}

require BASE_PATH . '/app/error-handler.php';
