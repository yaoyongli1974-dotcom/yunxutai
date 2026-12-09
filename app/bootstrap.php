<?php
declare(strict_types=1);

// v2.1.7：应用内置版本。发布门禁以 --expect-version 显式校验本常量、配置默认版本、
// .env.example 与运行时 APP_VERSION 覆盖值；任何不一致都阻止正式放行，不静默覆盖。
const APP_VERSION = 'v2.5.1';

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
    // 尽早移除 PHP 版本暴露头（须在 www 301 重定向提前 exit 之前执行）。
    header_remove('X-Powered-By');

    // 双域名收敛：www 前缀 301 到 APP_URL 主域名（在开启会话前完成，避免 301 响应写 Cookie）。
    $wwwLocation = www_redirect_location();
    if ($wwwLocation !== null) {
        header('Location: ' . $wwwLocation, true, 301);
        exit;
    }

    \App\Core\Session::configure();

    // 常驻进程（php -S / php-fpm worker）重置后台设置静态缓存；
    // 具体 DB 查询延迟到 config('ai...') / Settings::get() 首次访问时再触发，避免纯公开页无谓连库。
    if (is_file(BASE_PATH . '/app/Core/Settings.php')) {
        \App\Core\Settings::reset();
    }

    // 按需恢复已有会话；匿名公开页与 /api/v1/* 不主动创建 Session 文件和 Set-Cookie。
    \App\Core\Session::startIfPresent();

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(self), camera=()');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
    // HSTS 统一由边缘（deploy/nginx.conf 或 1Panel 站点配置）下发，应用层不再重复发送。

    // 请求关联 ID：优先采用合法的客户端 X-Request-Id，否则生成一个，贯穿审计/日志/响应头。
    $clientRequestId = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
    $GLOBALS['request_id'] = preg_match('/^[A-Za-z0-9_-]{1,32}$/', $clientRequestId) === 1
        ? $clientRequestId
        : bin2hex(random_bytes(16));
    header('X-Request-Id: ' . $GLOBALS['request_id']);
}

require BASE_PATH . '/app/error-handler.php';
