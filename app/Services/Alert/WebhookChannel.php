<?php
declare(strict_types=1);

namespace App\Services\Alert;

use App\Services\Ai\ProcessingException;
use App\Services\Ai\ProviderNetworkPolicy;

/**
 * 企业微信/通用 Webhook 通道：地址与密钥只从配置读取，日志中不记录。
 *
 * v2.1.6：管理员配置的 URL 同样不受信任，统一经 ProviderNetworkPolicy 校验：
 * 强制 HTTPS（隔离测试显式放行 loopback）、DNS A/AAAA 全量校验、目标 IP 固定、
 * TLS 按原域名校验、禁止重定向、响应体 8 MiB 上限、有限重试（退避在 Dispatcher）。
 */
final class WebhookChannel implements AlertChannelInterface
{
    private const CONNECT_TIMEOUT = 3;
    private const TOTAL_TIMEOUT = 8;
    private const MAX_HEADER_BYTES = 65536;

    /**
     * @param bool $allowLoopback 仅供隔离测试显式开启，生产调用方永远不传 true。
     */
    public function __construct(
        private string $url,
        private string $secret,
        private bool $allowLoopback = false
    ) {
    }

    public function name(): string
    {
        return 'webhook';
    }

    public function send(array $event): array
    {
        try {
            $target = ProviderNetworkPolicy::validateEndpoint($this->url, $this->allowLoopback);
        } catch (ProcessingException) {
            return ['ok' => false, 'detail' => '', 'error' => 'webhook_url_blocked'];
        }
        $body = (string) json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = ['Content-Type: application/json'];
        if ($this->secret !== '') {
            $headers[] = 'X-Alert-Signature: ' . hash_hmac('sha256', $body, $this->secret);
        }
        if (function_exists('curl_init')) {
            return $this->sendViaCurl($target, $body, $headers);
        }
        return $this->sendViaStream($target, $body, $headers);
    }

    /** @param list<string> $headers @param array{url:string,scheme:string,host:string,port:int,ip:string} $target */
    private function sendViaCurl(array $target, string $body, array $headers): array
    {
        $retryAfter = 0;
        $oversized = false;
        $ch = curl_init($target['url']);
        if ($ch === false) {
            return ['ok' => false, 'detail' => '', 'error' => 'curl_init_failed'];
        }
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TOTAL_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $target['ip']],
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = max(0, min(30, (int) trim(substr($line, strlen('Retry-After:')))));
                }
                return strlen($line);
            },
        ];
        // 单个回调分块可能很小，因此按整个响应的累计字节数判定上限。
        $received = 0;
        $options[CURLOPT_WRITEFUNCTION] = static function ($ch, string $chunk) use (&$received, &$oversized): int {
            $received += strlen($chunk);
            if ($received > ProviderNetworkPolicy::MAX_RESPONSE_BYTES) {
                $oversized = true;
                return 0;
            }
            return strlen($chunk);
        };
        if ($target['scheme'] === 'https') {
            $options[CURLOPT_SSL_VERIFYPEER] = true;
            $options[CURLOPT_SSL_VERIFYHOST] = 2;
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($ch);
        curl_close($ch);
        if ($oversized) {
            return ['ok' => false, 'detail' => 'http_' . $status, 'error' => 'webhook_response_too_large'];
        }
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
     * 无 curl 扩展时的等价传输。直接连接已校验的 IP（不再重新解析域名），
     * 按原域名校验 TLS，逐行解析状态头并有界读取响应体。
     *
     * @param list<string> $headers
     * @param array{url:string,scheme:string,host:string,port:int,ip:string} $target
     * @return array{ok:bool,detail:string,error:string,retry_after_seconds?:int}
     */
    private function sendViaStream(array $target, string $body, array $headers): array
    {
        $remote = ($target['scheme'] === 'https' ? 'tls://' : 'tcp://') . $target['ip'] . ':' . $target['port'];
        $context = stream_context_create([
            // 显式声明禁止重定向与跳转（底层 raw socket 不会跟随，此处保留策略声明供审计/回归检查）。
            'http' => ['follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => false],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $target['host'],
                'SNI_enabled' => true,
            ],
        ]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($remote, $errno, $errstr, self::CONNECT_TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return ['ok' => false, 'detail' => '', 'error' => 'curl_error'];
        }
        try {
            stream_set_timeout($socket, self::TOTAL_TIMEOUT);
            $path = (string) (parse_url($target['url'], PHP_URL_PATH) ?: '/');
            $request = "POST {$path} HTTP/1.1\r\n"
                . 'Host: ' . $target['host'] . ':' . $target['port'] . "\r\n"
                . implode("\r\n", $headers) . "\r\n"
                . 'Content-Length: ' . strlen($body) . "\r\n"
                . "Connection: close\r\n\r\n" . $body;
            $written = 0;
            $length = strlen($request);
            while ($written < $length) {
                $sent = @fwrite($socket, substr($request, $written));
                if ($sent === false || $sent === 0) {
                    return ['ok' => false, 'detail' => '', 'error' => 'curl_error'];
                }
                $written += $sent;
            }

            $status = 0;
            $retryAfter = 0;
            $head = '';
            while (!str_contains($head, "\r\n\r\n")) {
                $chunk = @fread($socket, 4096);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $head .= $chunk;
                if (strlen($head) > self::MAX_HEADER_BYTES) {
                    return ['ok' => false, 'detail' => '', 'error' => 'webhook_response_too_large'];
                }
            }
            [$rawHead, $bodyBuffer] = array_pad(explode("\r\n\r\n", $head, 2), 2, '');
            foreach (preg_split('/\r\n/', $rawHead) ?: [] as $line) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $matched) === 1) {
                    $status = (int) $matched[1];
                }
                if (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = max(0, min(30, (int) trim(substr($line, strlen('Retry-After:')))));
                }
            }
            $received = strlen($bodyBuffer);
            while (true) {
                $chunk = @fread($socket, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $received += strlen($chunk);
                if ($received > ProviderNetworkPolicy::MAX_RESPONSE_BYTES) {
                    return ['ok' => false, 'detail' => 'http_' . $status, 'error' => 'webhook_response_too_large'];
                }
            }
            if ($status < 200 || $status >= 300) {
                return [
                    'ok' => false,
                    'detail' => 'http_' . $status,
                    'error' => $status > 0 ? 'http_error' : 'curl_error',
                    'retry_after_seconds' => $retryAfter,
                ];
            }
            return ['ok' => true, 'detail' => 'http_' . $status, 'error' => '', 'retry_after_seconds' => 0];
        } finally {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
    }
}
