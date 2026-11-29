<?php
declare(strict_types=1);

namespace App\Services\Alert;

use App\Core\HttpException;

/** 企业微信/通用 Webhook 通道：地址与密钥只从配置读取，日志中不记录。 */
final class WebhookChannel implements AlertChannelInterface
{
    public function __construct(private string $url, private string $secret)
    {
    }

    public function name(): string
    {
        return 'webhook';
    }

    public function send(array $event): array
    {
        if ($this->url === '' || !filter_var($this->url, FILTER_VALIDATE_URL)) {
            return ['ok' => false, 'detail' => '', 'error' => 'webhook_url_missing'];
        }
        $body = (string) json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = ['Content-Type: application/json'];
        if ($this->secret !== '') {
            $headers[] = 'X-Alert-Signature: ' . hash_hmac('sha256', $body, $this->secret);
        }
        $ch = curl_init($this->url);
        if ($ch === false) {
            return ['ok' => false, 'detail' => '', 'error' => 'curl_init_failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($ch);
        curl_close($ch);
        if ($response === false || $status < 200 || $status >= 300) {
            return ['ok' => false, 'detail' => 'http_' . $status, 'error' => $error === '' ? 'http_error' : 'curl_error'];
        }
        return ['ok' => true, 'detail' => 'http_' . $status, 'error' => ''];
    }
}
