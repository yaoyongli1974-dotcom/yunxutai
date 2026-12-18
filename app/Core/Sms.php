<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 短信发送核心门面：支持 log（默认开发日志）/ webhook / none 三种驱动。
 * 旁路发送失败仅记日志不抛异常，避免阻塞登录或业务主流程。
 */
final class Sms
{
    /** @var array<string,mixed> */
    private static array $overrides = [];

    /**
     * @param array<string,mixed> $overrides
     */
    public static function configure(array $overrides): void
    {
        self::$overrides = $overrides;
    }

    public static function reset(): void
    {
        self::$overrides = [];
    }

    public static function send(string $phone, string $message, string $scene = 'general'): bool
    {
        try {
            $phone = trim($phone);
            $message = trim($message);
            if ($phone === '' || $message === '') {
                return false;
            }

            $base = config('sms', []);
            $cfg = array_merge(is_array($base) ? $base : [], self::$overrides);
            $driver = strtolower(trim((string) ($cfg['driver'] ?? 'log')));

            return match ($driver) {
                'log' => self::sendLog($cfg, $phone, $message, $scene),
                'webhook' => self::sendWebhook($cfg, $phone, $message, $scene),
                default => false,
            };
        } catch (\Throwable $e) {
            error_log('sms send failed: ' . $e->getMessage());
            return false;
        }
    }

    /** @param array<string,mixed> $cfg */
    private static function sendLog(array $cfg, string $phone, string $message, string $scene): bool
    {
        $path = (string) ($cfg['log_path'] ?? (dirname(__DIR__, 2) . '/storage/logs/sms.log'));
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $sign = (string) ($cfg['sign_name'] ?? '云叙台');
        $line = json_encode([
            'time' => date('c'),
            'scene' => $scene,
            'phone' => $phone,
            'text' => '【' . $sign . '】' . $message,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ok = file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
        if ($ok) {
            @chmod($path, 0600);
        }
        return $ok;
    }

    /** @param array<string,mixed> $cfg */
    private static function sendWebhook(array $cfg, string $phone, string $message, string $scene): bool
    {
        $url = trim((string) ($cfg['webhook_url'] ?? ''));
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return false;
        }
        $payload = json_encode([
            'phone' => $phone,
            'scene' => $scene,
            'sign_name' => (string) ($cfg['sign_name'] ?? '云叙台'),
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        $token = trim((string) ($cfg['webhook_token'] ?? ''));
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'timeout' => 5,
                'ignore_errors' => true,
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => (string) $payload,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        return $raw !== false;
    }
}
