<?php
declare(strict_types=1);

namespace App\Services\Ai;

/**
 * OpenAI 兼容文本/图像 Provider。
 *
 * v2.1.4：使用 stream socket 显式实现连接超时、TLS 握手超时（随连接阶段）、
 * 读取超时与总请求超时；HTTP 状态与错误按类别抛出 ProcessingException，
 * 异常信息不含 API Key、Authorization 或请求正文。
 */
final class OpenAiClient implements AiClient
{
    private const MAX_HEADER_BYTES = 65536;
    private const MAX_RESPONSE_BYTES = 8388608;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $textModel,
        private readonly string $imageModel,
        private readonly int $connectTimeout,
        private readonly int $readTimeout,
        private readonly int $totalTimeout,
        private readonly bool $allowLoopbackPort = false
    ) {
    }

    public function provider(): string
    {
        return 'openai-compatible';
    }

    public function generateText(string $system, string $prompt, int $maxTokens = 1800): string
    {
        $payload = [
            'model' => $this->textModel,
            'temperature' => 0.4,
            'max_tokens' => $maxTokens,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $prompt],
            ],
        ];
        $json = $this->postJson('/chat/completions', $payload);
        $content = $json['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new ProcessingException('empty_content', 'AI 未返回文字内容');
        }
        return trim($content);
    }

    public function restoreImage(string $sourcePath, string $prompt): string
    {
        if (!is_file($sourcePath)) {
            throw new ProcessingException('unsupported_file', '待修复照片不存在');
        }
        $bytes = file_get_contents($sourcePath);
        if ($bytes === false) {
            throw new ProcessingException('unsupported_file', '读取待修复照片失败');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($sourcePath);
        $extension = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'jpg',
        };

        $boundary = '----jingsi' . bin2hex(random_bytes(12));
        $fields = [
            'model' => $this->imageModel,
            'prompt' => $prompt,
            'size' => '1024x1024',
        ];
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\n";
            $body .= "Content-Disposition: form-data; name=\"{$name}\"\r\n\r\n";
            $body .= $value . "\r\n";
        }
        $body .= "--{$boundary}\r\n";
        $body .= "Content-Disposition: form-data; name=\"image\"; filename=\"source.{$extension}\"\r\n";
        $body .= "Content-Type: {$mime}\r\n\r\n";
        $body .= $bytes . "\r\n";
        $body .= "--{$boundary}--\r\n";

        $json = $this->request('/images/edits', $body, 'multipart/form-data; boundary=' . $boundary);
        $data = $json['data'][0] ?? null;
        if (!is_array($data)) {
            throw new ProcessingException('invalid_response', 'AI 未返回修复图片');
        }
        if (!empty($data['b64_json']) && is_string($data['b64_json'])) {
            $decoded = base64_decode((string) $data['b64_json'], true);
            if ($decoded === false) {
                throw new ProcessingException('invalid_response', 'AI 返回的图片数据无法解码');
            }
            return $decoded;
        }
        if (!empty($data['url']) && is_string($data['url'])) {
            $image = @file_get_contents((string) $data['url'], false, stream_context_create([
                'http' => ['timeout' => $this->totalTimeout, 'ignore_errors' => true],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]));
            if ($image === false) {
                throw new ProcessingException('network_error', '下载 AI 图片失败', true);
            }
            return $image;
        }
        throw new ProcessingException('invalid_response', 'AI 返回格式无法识别');
    }

    private function postJson(string $path, array $payload): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $this->request($path, $body, 'application/json');
    }

    /** @return array<string,mixed> */
    private function request(string $path, string $body, string $contentType): array
    {
        $url = $this->baseUrl . '/' . ltrim($path, '/');
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            throw new ProcessingException('validation_error', 'Provider 地址无效');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ProcessingException('validation_error', 'Provider 地址不得包含凭证');
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $loopback = in_array($host, ['127.0.0.1', '::1', 'localhost'], true);
        if (!in_array($port, [80, 443], true) && !($this->allowLoopbackPort && $loopback)) {
            throw new ProcessingException('validation_error', 'Provider 端口不被允许');
        }
        $remote = ($scheme === 'https' ? 'tls://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);
        $errno = 0;
        $errstr = '';
        // 连接阶段（含 TLS 握手）由 connectTimeout 限制；不把错误原文写入日志。
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            $this->connectTimeout,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            $category = str_contains(strtolower($errstr), 'timed out') ? 'connect_timeout' : 'network_error';
            throw new ProcessingException($category, 'Provider 连接失败（' . $category . '）', true);
        }
        $deadline = microtime(true) + $this->totalTimeout;
        stream_set_timeout($socket, $this->readTimeout);
        $requestPath = (string) ($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $requestPath .= '?' . (string) $parts['query'];
        }
        $request = "POST {$requestPath} HTTP/1.1\r\n"
            . "Host: {$host}:{$port}\r\n"
            . "Authorization: Bearer {$this->apiKey}\r\n"
            . "Content-Type: {$contentType}\r\n"
            . "Accept: application/json\r\n"
            . "User-Agent: JingsiYuan/2.1\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . "Connection: close\r\n\r\n" . $body;
        $length = strlen($request);
        $written = 0;
        while ($written < $length) {
            self::assertBeforeDeadline($deadline);
            $sent = @fwrite($socket, substr($request, $written));
            if ($sent === false || $sent === 0) {
                fclose($socket);
                throw new ProcessingException('network_error', 'Provider 请求写入失败', true);
            }
            $written += $sent;
        }

        $headerBlock = '';
        while (!str_contains($headerBlock, "\r\n\r\n")) {
            $chunk = $this->readChunk($socket, $deadline);
            $headerBlock .= $chunk;
            if (strlen($headerBlock) > self::MAX_HEADER_BYTES) {
                fclose($socket);
                throw new ProcessingException('invalid_response', 'Provider 响应头过大');
            }
        }
        [$rawHeaders, $rawBody] = explode("\r\n\r\n", $headerBlock, 2);
        $lines = preg_split('/\r\n/', $rawHeaders) ?: [];
        $statusLine = (string) array_shift($lines);
        if (!preg_match('/^HTTP\/\S+\s+(\d{3})/', $statusLine, $matches)) {
            fclose($socket);
            throw new ProcessingException('invalid_response', 'Provider 响应状态无效');
        }
        $status = (int) $matches[1];
        $headers = [];
        foreach ($lines as $line) {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }
        $buffer = $rawBody;
        $body = $this->readBody($socket, $deadline, $headers, $buffer);
        fclose($socket);
        self::assertBeforeDeadline($deadline);

        if (in_array($status, [401, 403], true)) {
            throw new ProcessingException('auth_error', 'Provider 拒绝请求（' . $status . '）');
        }
        if ($status === 429 || $status === 408) {
            throw new ProcessingException('rate_limited', 'Provider 限流或请求超时（' . $status . '）', true);
        }
        if ($status < 200 || $status >= 300) {
            throw new ProcessingException('server_error', 'Provider 返回异常状态（' . $status . '）', $status >= 500);
        }
        if ($body === '') {
            throw new ProcessingException('empty_content', 'Provider 返回空响应');
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new ProcessingException('invalid_response', 'Provider 返回了无法解析的内容');
        }
        return $decoded;
    }

    /**
     * 按 Content-Length 或 chunked 精确读取响应体；$buffer 为已读取但未消费的字节。
     * @param array<string,string> $headers
     */
    private function readBody($socket, float $deadline, array $headers, string &$buffer): string
    {
        $body = '';
        $chunked = strtolower((string) ($headers['transfer-encoding'] ?? '')) === 'chunked';
        if ($chunked) {
            while (true) {
                $sizeLine = $this->readLine($socket, $deadline, $buffer);
                $size = hexdec(trim($sizeLine));
                if (!is_int($size) || $size < 0 || $size > self::MAX_RESPONSE_BYTES) {
                    throw new ProcessingException('invalid_response', 'Provider 分块长度无效');
                }
                if ($size === 0) {
                    return $body;
                }
                $body .= $this->readExact($socket, $deadline, $buffer, $size);
                $this->readExact($socket, $deadline, $buffer, 2); // 块尾 CRLF
            }
        }
        $contentLength = isset($headers['content-length']) ? (int) $headers['content-length'] : null;
        if ($contentLength !== null && $contentLength >= 0) {
            return $this->readExact($socket, $deadline, $buffer, $contentLength);
        }
        // Connection: close 且无 Content-Length 时，首包已含响应体，必须先纳入结果。
        $body = $buffer;
        $buffer = '';
        while (true) {
            self::assertBeforeDeadline($deadline);
            $chunk = $this->readChunk($socket, $deadline);
            if ($chunk === '') {
                break;
            }
            $body .= $chunk;
            if (strlen($body) > self::MAX_RESPONSE_BYTES) {
                throw new ProcessingException('invalid_response', 'Provider 响应体过大');
            }
        }
        return $body;
    }

    /** 从缓冲区精确取出 $length 字节，不足则继续读取。 */
    private function readExact($socket, float $deadline, string &$buffer, int $length): string
    {
        while (strlen($buffer) < $length) {
            $chunk = $this->readChunk($socket, $deadline);
            if ($chunk === '') {
                throw new ProcessingException('invalid_response', 'Provider 响应中断');
            }
            $buffer .= $chunk;
        }
        $out = substr($buffer, 0, $length);
        $buffer = substr($buffer, $length);
        return $out;
    }

    /** 从缓冲区读取一行（CRLF），不足则继续读取。 */
    private function readLine($socket, float $deadline, string &$buffer): string
    {
        while (!str_contains($buffer, "\r\n")) {
            $chunk = $this->readChunk($socket, $deadline);
            if ($chunk === '') {
                throw new ProcessingException('invalid_response', 'Provider 响应中断');
            }
            $buffer .= $chunk;
        }
        $pos = strpos($buffer, "\r\n");
        $line = substr($buffer, 0, $pos);
        $buffer = substr($buffer, $pos + 2);
        return $line;
    }

    /** 单次读取带读取超时与总超时双重约束。 */
    private function readChunk($socket, float $deadline): string
    {
        self::assertBeforeDeadline($deadline);
        // 单次 fread 的等待时间不得超过总预算剩余时间，否则读取超时会掩盖总超时。
        $remaining = $deadline - microtime(true);
        $wait = max(1, min($this->readTimeout, (int) ceil($remaining)));
        stream_set_timeout($socket, $wait);
        $chunk = @fread($socket, 8192);
        self::assertBeforeDeadline($deadline);
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($socket);
            if (!empty($meta['timed_out'])) {
                throw new ProcessingException('read_timeout', 'Provider 读取超时', true);
            }
            return '';
        }
        return $chunk;
    }

    private static function assertBeforeDeadline(float $deadline): void
    {
        if (microtime(true) >= $deadline) {
            throw new ProcessingException('total_timeout', 'Provider 总请求超时', true);
        }
    }
}
