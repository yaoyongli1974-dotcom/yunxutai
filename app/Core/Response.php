<?php
declare(strict_types=1);

namespace App\Core;

final class Response
{
    private ?string $filePath = null;

    public function __construct(
        private string $body = '',
        private int $status = 200,
        private array $headers = []
    ) {
    }

    public static function html(string $body, int $status = 200, array $headers = []): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=UTF-8', ...$headers]);
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public static function json(array $data, int $status = 200): self
    {
        return new self(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $status,
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    public static function redirect(string $to, int $status = 302): self
    {
        return new self('', $status, ['Location' => $to]);
    }

    public static function file(string $path, string $mime, int $status = 200, array $headers = []): self
    {
        // v2.1.6 专项 D：文件响应默认禁止 MIME 嗅探与公共缓存。
        $dangerous = in_array($mime, [
            'text/html', 'application/xhtml+xml', 'image/svg+xml',
            'application/javascript', 'text/javascript',
        ], true);
        $response = new self('', $status, [
            ...$headers,
            'Content-Type' => $dangerous ? 'application/octet-stream' : $mime,
            'Content-Length' => (string) filesize($path),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            ...($dangerous ? ['Content-Disposition' => 'attachment'] : []),
        ]);
        $response->filePath = $path;
        return $response;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            // 避免重复发送：仅当响应自身未携带该头且全局存在请求 ID 时补上。
            $requestId = $GLOBALS['request_id'] ?? null;
            if ($requestId !== null && !isset($this->headers['X-Request-Id'])) {
                $this->headers['X-Request-Id'] = $requestId;
            }
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        if ($this->filePath !== null) {
            readfile($this->filePath);
            return;
        }

        echo $this->body;
    }
}
