<?php
declare(strict_types=1);

namespace App\Services\Alert;

/**
 * 企业微信/通用 Webhook 通道：地址与密钥只从配置读取，日志中不记录。
 * v2.1.5：显式固定 TLS 校验与禁止重定向，并提供受限的 Retry-After 提示。
 */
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
        // 未安装 curl 扩展的环境使用等价的 stream 传输；TLS 校验与禁止重定向策略保持一致。
        if (!function_exists('curl_init')) {
            return $this->sendViaStream($body, $headers);
        }
        $retryAfter = 0;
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
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $value = (int) trim(substr($line, strlen('Retry-After:')));
                    $retryAfter = max(0, min(30, $value));
                }
                return strlen($line);
            },
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($ch);
        curl_close($ch);
        if ($response === false || $status < 200 || $status >= 300) {
            return [
                'ok' => false,
                'detail' => 'http_' . $status,
                'error' => $error === '' ? 'http_error' : 'curl_error',
                'retry_after_seconds' => $retryAfter,
            ];
        }
        return ['ok' => true, 'detail' => 'http_' . $status, 'error' => '', 'retry_after_seconds' => 0];
    }

    /**
     * 无 curl 扩展时的等价传输：强制 TLS 校验、禁止重定向、不附加任何凭证，
     * 并有界解析 Retry-After。返回结构与 curl 路径完全一致。
     * @param list<string> $headers
     * @return array{ok:bool,detail:string,error:string,retry_after_seconds?:int}
     */
    private function sendViaStream(string $body, array $headers): array
    {
        $headers[] = 'Content-Length: ' . strlen($body);
        $headers[] = 'Connection: close';
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'timeout' => 8,
                'follow_location' => 0,
                'max_redirects' => 0,
                'ignore_errors' => true,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);
        $response = @file_get_contents($this->url, false, $context);
        $status = 0;
        $retryAfter = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', (string) $line, $matched) === 1) {
                $status = (int) $matched[1];
            }
            if (stripos((string) $line, 'Retry-After:') === 0) {
                $retryAfter = max(0, min(30, (int) trim(substr((string) $line, strlen('Retry-After:')))));
            }
        }
        if ($response === false || $status < 200 || $status >= 300) {
            return [
                'ok' => false,
                'detail' => 'http_' . $status,
                'error' => $status > 0 ? 'http_error' : 'stream_error',
                'retry_after_seconds' => $retryAfter,
            ];
        }
        return ['ok' => true, 'detail' => 'http_' . $status, 'error' => '', 'retry_after_seconds' => 0];
    }
}
