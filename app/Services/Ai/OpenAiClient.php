<?php
declare(strict_types=1);

namespace App\Services\Ai;

/**
 * OpenAI 兼容文本/图像 Provider。
 *
 * v2.1.4：使用 stream socket 显式实现连接超时、TLS 握手超时（随连接阶段）、
 * 读取超时与总请求超时；HTTP 状态与错误按类别抛出 ProcessingException，
 * 异常信息不含 API Key、Authorization 或请求正文。
 *
 * v2.1.5：总截止时间在任何 IO 之前计算，DNS/TCP/TLS 建连、写入与读取共用同一预算；
 * 所有响应体读取路径（Content-Length / chunked / connection-close）统一受 8 MiB 累计限制；
 * HTTP 响应头/状态行/分块长度严格解析；远程 Provider 强制 HTTPS。
 */
final class OpenAiClient implements AiClient
{
    private const MAX_HEADER_BYTES = 65536;
    private const MAX_HEADER_COUNT = 100;
    private const MAX_HEADER_LINE_BYTES = 8192;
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
            self::assertImageBytes($decoded, '');
            return $decoded;
        }
        if (!empty($data['url']) && is_string($data['url'])) {
            // v2.1.5：Provider 返回的 URL 不受信任，禁止明文/凭证/重定向，并受同一大小与时间预算约束。
            return $this->downloadProviderImage((string) $data['url']);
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
        // v2.1.5：在任何 IO 之前计算绝对截止时间，DNS/TCP/TLS 建连、写入与读取共用同一预算。
        $deadline = microtime(true) + $this->totalTimeout;

        $url = $this->baseUrl . '/' . ltrim($path, '/');
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new ProcessingException('validation_error', 'Provider 地址无效');
        }
        // v2.1.6：全仓库唯一的 Provider 出站安全入口。DNS A/AAAA 全量校验后固定目标 IP，
        // 底层 stream 不再重新解析域名，从根上消除 DNS Rebinding 窗口。
        $target = ProviderNetworkPolicy::validateEndpoint($this->baseUrl, $this->allowLoopbackPort);
        $host = $target['host'];
        $port = $target['port'];
        $remote = ($target['scheme'] === 'https' ? 'tls://' : 'tcp://') . $target['ip'] . ':' . $port;
        // 证书与主机名校验始终按原始域名进行，不存在可关闭的生产默认路径。
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);
        self::assertBeforeDeadline($deadline);
        // 建连预算同时受 connectTimeout 与总预算剩余时间约束；不把底层错误原文写入日志。
        $connectBudget = max(1, min($this->connectTimeout, (int) ceil($deadline - microtime(true))));
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            $connectBudget,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            $category = str_contains(strtolower($errstr), 'timed out') ? 'connect_timeout' : 'network_error';
            throw new ProcessingException($category, 'Provider 连接失败（' . $category . '）', true);
        }
        // v2.1.5：无论成功、超时还是解析异常，均在此释放连接资源。
        try {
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
                    // 请求可能已经部分发出：结果不确定，不标记为可盲目重试。
                    throw new ProcessingException('network_error', 'Provider 请求写入失败', false);
                }
                $written += $sent;
            }

            $rawBody = '';
            ['status' => $status, 'headers' => $headers] = $this->readResponseHead($socket, $deadline, $rawBody);
            $buffer = $rawBody;
            $body = $this->readBody($socket, $deadline, $headers, $buffer);
            self::assertBeforeDeadline($deadline);

            if (in_array($status, [401, 403], true)) {
                throw new ProcessingException('auth_error', 'Provider 拒绝请求（' . $status . '）');
            }
            if ($status === 429) {
                throw new ProcessingException('rate_limited', 'Provider 限流（429）', true);
            }
            if ($status === 408) {
                // 请求可能已被处理，按结果不确定处理，禁止自动重发。
                throw new ProcessingException('unknown_result', 'Provider 请求超时（408），结果待核实');
            }
            if ($status < 200 || $status >= 300) {
                // 兼容保留 retryable 标志；实际重试决策由 ProviderRequestRegistry 覆盖。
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
        } finally {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
    }

    /**
     * 严格读取并解析 HTTP 响应头；$buffer 返回首包中尚未消费的响应体字节。
     * API 请求与 Provider 图片下载共用，避免两条路径出现不一致的头部安全规则。
     *
     * @return array{status:int,headers:array<string,string>}
     */
    private function readResponseHead($socket, float $deadline, string &$buffer): array
    {
        $headerBlock = '';
        while (!str_contains($headerBlock, "\r\n\r\n")) {
            $headerBlock .= $this->readChunk($socket, $deadline);
            if (strlen($headerBlock) > self::MAX_HEADER_BYTES) {
                throw new ProcessingException('invalid_response', 'Provider 响应头过大');
            }
        }
        [$rawHeaders, $buffer] = explode("\r\n\r\n", $headerBlock, 2);
        $lines = preg_split('/\r\n/', $rawHeaders) ?: [];
        $statusLine = (string) array_shift($lines);
        if (!preg_match('/^HTTP\/1\.[01] ([1-5][0-9]{2})(?:[ \t]|$)/', $statusLine, $matches)) {
            throw new ProcessingException('invalid_response', 'Provider 响应状态无效');
        }
        if (count($lines) > self::MAX_HEADER_COUNT) {
            throw new ProcessingException('invalid_response', 'Provider 响应头数量超限');
        }
        $status = (int) $matches[1];
        $headers = [];
        foreach ($lines as $line) {
            if (strlen($line) > self::MAX_HEADER_LINE_BYTES) {
                throw new ProcessingException('invalid_response', 'Provider 响应头字段过长');
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                throw new ProcessingException('invalid_response', 'Provider 响应头格式无效');
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $value = trim(substr($line, $pos + 1));
            if ($name === '' || preg_match('/[^!#$%&\'*+\-.^_`|~0-9a-z]/', $name)) {
                throw new ProcessingException('invalid_response', 'Provider 响应头名称无效');
            }
            if ($name === 'content-length' && isset($headers[$name])) {
                throw new ProcessingException('invalid_response', 'Provider 响应包含重复 Content-Length');
            }
            $headers[$name] = $value;
        }
        if (isset($headers['content-length'], $headers['transfer-encoding'])) {
            throw new ProcessingException('invalid_response', 'Provider 响应同时包含 Content-Length 与 Transfer-Encoding');
        }
        if (isset($headers['transfer-encoding'])
            && strtolower(trim($headers['transfer-encoding'])) !== 'chunked') {
            throw new ProcessingException('invalid_response', 'Provider 响应 Transfer-Encoding 不支持');
        }
        return ['status' => $status, 'headers' => $headers];
    }

    /**
     * 按 Content-Length 或 chunked 精确读取响应体；$buffer 为已读取但未消费的字节。
     * @param array<string,string> $headers
     */
    private function readBody($socket, float $deadline, array $headers, string &$buffer): string
    {
        // v2.1.5：所有响应体读取路径共用同一累计计数器，防止多分块/多路径绕过 8 MiB。
        $total = strlen($buffer);
        if ($total > self::MAX_RESPONSE_BYTES) {
            throw new ProcessingException('response_too_large', 'Provider 响应体超过最大限制');
        }
        $guard = static function (int $additional) use (&$total): void {
            $total += $additional;
            if ($total > self::MAX_RESPONSE_BYTES) {
                throw new ProcessingException('response_too_large', 'Provider 响应体超过最大限制');
            }
        };

        if (isset($headers['transfer-encoding'])) {
            $body = '';
            while (true) {
                $sizeLine = trim($this->readLine($socket, $deadline, $buffer));
                // 严格十六进制：拒绝 hexdec() 会宽松接受的尾随垃圾。
                if ($sizeLine === '' || preg_match('/^[0-9a-fA-F]+$/', $sizeLine) !== 1) {
                    throw new ProcessingException('invalid_response', 'Provider 分块长度无效');
                }
                $size = (int) hexdec($sizeLine);
                if ($size > self::MAX_RESPONSE_BYTES) {
                    throw new ProcessingException('invalid_response', 'Provider 分块长度无效');
                }
                if ($size === 0) {
                    // 终止块必须存在且带 CRLF；缺失终止块视为响应中断。
                    $this->readExact($socket, $deadline, $buffer, 2);
                    return $body;
                }
                $guard($size);
                $body .= $this->readExact($socket, $deadline, $buffer, $size);
                if ($this->readExact($socket, $deadline, $buffer, 2) !== "\r\n") {
                    throw new ProcessingException('invalid_response', 'Provider 分块分隔符无效');
                }
            }
        }

        if (isset($headers['content-length'])) {
            $raw = trim($headers['content-length']);
            if ($raw === '' || preg_match('/^[0-9]+$/', $raw) !== 1) {
                throw new ProcessingException('invalid_response', 'Provider Content-Length 无效');
            }
            $contentLength = (int) $raw;
            // 声明长度超限：读取前直接拒绝，不分配响应体内存。
            if ($contentLength > self::MAX_RESPONSE_BYTES) {
                throw new ProcessingException('response_too_large', 'Provider 响应体超过最大限制');
            }
            $guard($contentLength);
            $body = $this->readExact($socket, $deadline, $buffer, $contentLength);
            // 声明长度与实际长度不一致时拒绝，避免 Content-Length 走私。
            if ($buffer !== '' || $this->readChunk($socket, $deadline) !== '') {
                throw new ProcessingException('invalid_response', 'Provider 响应长度与声明不一致');
            }
            return $body;
        }

        // Connection: close / EOF：首包已含响应体，必须纳入累计计数。
        $body = $buffer;
        $buffer = '';
        while (true) {
            self::assertBeforeDeadline($deadline);
            $chunk = $this->readChunk($socket, $deadline);
            if ($chunk === '') {
                break;
            }
            $guard(strlen($chunk));
            $body .= $chunk;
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
                // 请求已发出且 Provider 可能已处理：结果不确定，禁止盲目重试。
                throw new ProcessingException('read_timeout', 'Provider 读取超时');
            }
            return '';
        }
        return $chunk;
    }

    /**
     * v2.1.6：Provider 返回的图片地址同样属于不可信出站目标。
     * 不再使用 fopen($url)（底层会独立重新解析 DNS），而是统一走 ProviderNetworkPolicy：
     * DNS A/AAAA 全量校验 + 目标 IP 固定 + 按原域名校验 TLS/SNI + 禁重定向，
     * 并以与主 API 完全一致的响应头/8 MiB 流式预算读取，失败不返回部分文件。
     */
    private function downloadProviderImage(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new ProcessingException('invalid_response', 'AI 返回图片地址无效');
        }
        $target = ProviderNetworkPolicy::validateEndpoint($url, $this->allowLoopbackPort);
        $host = $target['host'];
        $port = $target['port'];
        $deadline = microtime(true) + $this->totalTimeout;
        $remote = ($target['scheme'] === 'https' ? 'tls://' : 'tcp://') . $target['ip'] . ':' . $port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);
        self::assertBeforeDeadline($deadline);
        $connectBudget = max(1, min($this->connectTimeout, (int) ceil($deadline - microtime(true))));
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            $connectBudget,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            throw new ProcessingException('network_error', '下载 AI 图片连接失败');
        }
        try {
            stream_set_timeout($socket, $this->readTimeout);
            $requestPath = (string) ($parts['path'] ?? '/');
            if ($requestPath === '') {
                $requestPath = '/';
            }
            if (isset($parts['query'])) {
                $requestPath .= '?' . (string) $parts['query'];
            }
            $request = "GET {$requestPath} HTTP/1.1\r\n"
                . "Host: {$host}:{$port}\r\n"
                . "Accept: image/png,image/jpeg,image/gif,image/webp\r\n"
                . "User-Agent: JingsiYuan/2.1\r\n"
                . "Connection: close\r\n\r\n";
            $length = strlen($request);
            $written = 0;
            while ($written < $length) {
                self::assertBeforeDeadline($deadline);
                $sent = @fwrite($socket, substr($request, $written));
                if ($sent === false || $sent === 0) {
                    throw new ProcessingException('network_error', '下载 AI 图片请求写入失败');
                }
                $written += $sent;
            }

            $buffer = '';
            ['status' => $status, 'headers' => $headers] = $this->readResponseHead($socket, $deadline, $buffer);
            // 显式拒绝重定向，杜绝 302 跳转到内网地址的可能。
            if ($status >= 300 && $status < 400) {
                throw new ProcessingException('invalid_response', 'AI 图片地址发生重定向');
            }
            if ($status < 200 || $status >= 300) {
                throw new ProcessingException('invalid_response', '下载 AI 图片失败（' . $status . '）');
            }
            $bytes = $this->readBody($socket, $deadline, $headers, $buffer);
            self::assertBeforeDeadline($deadline);
            self::assertImageBytes($bytes, (string) ($headers['content-type'] ?? ''));
            return $bytes;
        } finally {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
    }

    /** MIME、文件签名与实际内容三重校验；空文件、截断文件、伪装 MIME 一律拒绝。 */
    private static function assertImageBytes(string $bytes, string $declaredMime): void
    {
        if ($bytes === '') {
            throw new ProcessingException('invalid_response', 'AI 返回图片为空');
        }
        if (!class_exists(\finfo::class)) {
            throw new ProcessingException('invalid_response', '无法校验 AI 图片格式');
        }
        $detected = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $signature = match ($detected) {
            'image/png' => str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
            'image/jpeg' => str_starts_with($bytes, "\xFF\xD8\xFF"),
            'image/gif' => str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a'),
            'image/webp' => strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP',
            default => false,
        };
        if (!$signature) {
            throw new ProcessingException('invalid_response', 'AI 返回内容不是有效的图片格式');
        }
        if ($declaredMime !== '') {
            $declared = strtolower(trim(explode(';', $declaredMime, 2)[0]));
            if (!in_array($declared, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)
                || $declared !== $detected) {
                throw new ProcessingException('invalid_response', 'AI 图片声明类型与实际内容不一致');
            }
        }
    }

    private static function assertBeforeDeadline(float $deadline): void
    {
        if (microtime(true) >= $deadline) {
            // v2.1.5：总预算耗尽时请求可能已发出且已被 Provider 处理，按结果不确定处理。
            throw new ProcessingException('total_timeout', 'Provider 总请求超时');
        }
    }
}
