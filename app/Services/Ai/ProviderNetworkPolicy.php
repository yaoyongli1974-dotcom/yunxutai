<?php
declare(strict_types=1);

namespace App\Services\Ai;

/**
 * v2.1.6 统一出站安全策略（专项 A）。
 *
 * 所有 Provider / Webhook / 管理端外部 HTTP(S) 请求必须经由此入口完成：
 * URL 校验 → HTTPS 限制 → 主机/端口校验 → DNS A/AAAA 全量解析 →
 * 内网与特殊用途 IP 拒绝 → 目标 IP 固定 → TLS 主机名校验 → 禁止重定向。
 *
 * 设计要点：
 * - 调用方不得自行重新解析域名。validateEndpoint() 返回的 ip 必须用于实际连接
 *   （curl 用 CURLOPT_RESOLVE，stream 用 tls://<ip>:<port> + peer_name=<host>），
 *   从而消除 DNS Rebinding（TOCTOU）窗口。
 * - $allowLoopback 只允许由隔离测试通过构造函数显式开启；生产路径永远为 false，
 *   不存在通过环境变量打开任意 HTTP 内网访问的开关。
 * - 异常统一使用 ProcessingException；原始 DNS/系统错误文本不写入异常与日志。
 */
final class ProviderNetworkPolicy
{
    /** 与 Provider 响应体、图片下载共用的硬上限（8 MiB）。 */
    public const MAX_RESPONSE_BYTES = 8388608;

    /**
     * @param (callable(string):list<string>)|null $resolver 仅供隔离测试注入，生产必须为 null。
     * @return array{url:string,scheme:string,host:string,port:int,ip:string}
     */
    public static function validateEndpoint(string $url, bool $allowLoopback = false, ?callable $resolver = null): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            self::fail('', 0, 'validation_error', 'Provider 地址无效');
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower(trim((string) $parts['host'], '[]'));
        if ($host === '') {
            self::fail('', 0, 'validation_error', 'Provider 主机无效');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            self::fail($host, 0, 'validation_error', 'Provider 地址不得包含用户名或密码');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $isLoopbackLiteral = self::isLoopbackLiteral($host);
        if ($port < 1) {
            self::fail($host, $port, 'validation_error', 'Provider 端口无效');
        }
        if (!in_array($scheme, ['https', 'http'], true)) {
            self::fail($host, $port, 'validation_error', 'Provider 地址协议无效');
        }
        // 隔离测试专用：仅当构造参数显式开启时，才允许 loopback 字面量 + 任意本地端口。
        $testLoopback = $allowLoopback && $isLoopbackLiteral;
        if (!$testLoopback) {
            if ($scheme === 'http') {
                self::fail($host, $port, 'validation_error', '远程 Provider 必须使用 HTTPS');
            }
            if ($port !== 443) {
                self::fail($host, $port, 'validation_error', 'Provider 端口不被允许');
            }
            if (self::isBlockedHost($host)) {
                self::fail($host, $port, 'validation_error', 'Provider 主机不被允许');
            }
        }

        $ips = self::resolve($host, $resolver);
        if ($ips === []) {
            self::fail($host, $port, 'dns_error', 'Provider 域名解析失败');
        }
        // 检查全部 A/AAAA 记录，避免攻击者用其中一条公网记录绕过校验。
        // 隔离测试的 loopback 字面量是唯一豁免（仍绑定该字面量，不重新解析）。
        foreach ($ips as $ip) {
            if (!$testLoopback && self::isBlockedIp($ip)) {
                self::fail($host, $port, 'validation_error', 'Provider 解析到不允许的地址');
            }
        }
        $ip = $ips[0];
        self::audit($host, $port, $scheme, 'allowed');
        return [
            'url' => rtrim($url, '/'),
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'ip' => $ip,
        ];
    }

    /** 解析全部 A 与 AAAA 记录；IP 字面量直接返回自身。 */
    private static function resolve(string $host, ?callable $resolver = null): array
    {
        if (is_callable($resolver)) {
            $injected = $resolver($host);
            return is_array($injected) ? array_values($injected) : [];
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $ips = [];
        $records = function_exists('dns_get_record')
            ? @dns_get_record($host, DNS_A + DNS_AAAA)
            : false;
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip']) && is_string($record['ip'])) {
                    $ips[] = trim($record['ip']);
                }
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = trim($record['ipv6']);
                }
            }
        }
        if ($ips === [] && function_exists('gethostbynamel')) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                foreach ($fallback as $ip) {
                    $ips[] = (string) $ip;
                }
            }
        }
        return array_values(array_unique($ips));
    }

    private static function isLoopbackLiteral(string $host): bool
    {
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }
        // 127.0.0.0/8 任意地址均视为 loopback 字面量。
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && str_starts_with($host, '127.');
    }

    private static function isBlockedHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isBlockedIp($host);
        }
        foreach (['metadata.google.internal', 'metadata.goog', 'instance-data'] as $name) {
            if ($host === $name || str_ends_with($host, '.' . $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * IPv4 / IPv6 / IPv4-mapped IPv6 的特殊用途地址判定。
     * 不依赖单一 filter_var 标志：NO_PRIV_RANGE/NO_RES_RANGE 覆盖不全
     * （如 100.64/10、198.18/15、2001:db8::/32），因此逐字节显式判定。
     */
    public static function isBlockedIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 4) {
            $a = unpack('C4', $packed);
            if (!is_array($a)) {
                return true;
            }
            [$p1, $p2, $p3, $p4] = [$a[1], $a[2], $a[3], $a[4]];
            if ($p1 === 0                                   // 0.0.0.0/8
                || $p1 === 10                              // 10.0.0.0/8
                || $p1 === 127                             // 127.0.0.0/8
                || $p1 === 169 && $p2 === 254              // 169.254.0.0/16
                || $p1 === 172 && $p2 >= 16 && $p2 <= 31   // 172.16.0.0/12
                || $p1 === 192 && $p2 === 168              // 192.168.0.0/16
                || $p1 === 100 && $p2 >= 64 && $p2 <= 127  // 100.64.0.0/10
                || $p1 === 192 && $p2 === 0 && ($p3 === 0 || $p3 === 2)
                || $p1 === 198 && ($p2 === 18 || $p2 === 19) // 198.18.0.0/15
                || $p1 === 198 && $p2 === 51 && $p3 === 100  // 198.51.100.0/24
                || $p1 === 203 && $p2 === 0 && $p3 === 113   // 203.0.113.0/24
                || $p1 >= 224                              // 组播与保留空间
            ) {
                return true;
            }
            return false;
        }
        if (strlen($packed) !== 16) {
            return true;
        }
        // ::ffff:a.b.c.d（IPv4-mapped）与 ::a.b.c.d（兼容地址）：递归判定 IPv4 部分。
        if (substr($packed, 0, 10) === str_repeat("\0", 10)
            && ord($packed[10]) === 0xff && ord($packed[11]) === 0xff) {
            return self::isBlockedIp((string) inet_ntop(substr($packed, 12)));
        }
        if (substr($packed, 0, 12) === str_repeat("\0", 12)) {
            $v4 = (string) inet_ntop(substr($packed, 12));
            return $v4 === '0.0.0.0' || self::isBlockedIp($v4);
        }
        if ($packed === str_repeat("\0", 16)) {
            return true;
        }
        if (substr($packed, 0, 15) === str_repeat("\0", 15) && ord($packed[15]) === 1) {
            return true;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        if (($first & 0xfe) === 0xfc) { // fc00::/7 ULA
            return true;
        }
        if (((($first << 8) | $second) & 0xffc0) === 0xfe80) { // fe80::/10 link-local
            return true;
        }
        if (((($first << 8) | $second) & 0xffc0) === 0xfec0) { // fec0::/10 已废弃的站点本地地址
            return true;
        }
        if ($first === 0x20 && $second === 0x01 && ord($packed[2]) === 0x0d && ord($packed[3]) === 0xb8) {
            return true; // 2001:db8::/32 文档示例地址
        }
        if ($first === 0x01 && $second === 0x00 && substr($packed, 2, 6) === str_repeat("\0", 6)) {
            return true; // 100::/64 discard-only
        }
        if ($first === 0xff) { // ff00::/8 组播
            return true;
        }
        return false;
    }

    /**
     * 统一的、绑定已验证 IP 的有界 GET。供管理端等非 Provider 出站入口复用，
     * 避免调用方拿到 ip 后又自行解析域名造成 rebinding。
     *
     * @param list<string> $headers
     * @param (callable(string):list<string>)|null $resolver
     * @return array{status:int,body:string,ip:string}
     */
    public static function get(string $url, array $headers = [], bool $allowLoopback = false, ?callable $resolver = null): array
    {
        $target = self::validateEndpoint($url, $allowLoopback, $resolver);
        $parts = parse_url($url);
        $path = is_array($parts) ? (string) ($parts['path'] ?? '/') : '/';
        if ($path === '') {
            $path = '/';
        }
        if (is_array($parts) && isset($parts['query'])) {
            $path .= '?' . (string) $parts['query'];
        }
        $deadline = microtime(true) + 12;
        $remote = ($target['scheme'] === 'https' ? 'tls://' : 'tcp://') . $target['ip'] . ':' . $target['port'];
        $context = stream_context_create([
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
        $socket = @stream_socket_client($remote, $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new ProcessingException('network_error', '出站请求连接失败');
        }
        try {
            stream_set_timeout($socket, 6);
            $request = "GET {$path} HTTP/1.1\r\n"
                . 'Host: ' . $target['host'] . ':' . $target['port'] . "\r\n"
                . implode("\r\n", $headers) . "\r\n"
                . "Accept: application/json\r\nConnection: close\r\n\r\n";
            $written = 0;
            $length = strlen($request);
            while ($written < $length) {
                if (microtime(true) >= $deadline) {
                    throw new ProcessingException('total_timeout', '出站请求总超时');
                }
                $sent = @fwrite($socket, substr($request, $written));
                if ($sent === false || $sent === 0) {
                    throw new ProcessingException('network_error', '出站请求写入失败');
                }
                $written += $sent;
            }
            $head = '';
            while (!str_contains($head, "\r\n\r\n")) {
                if (microtime(true) >= $deadline) {
                    throw new ProcessingException('total_timeout', '出站请求总超时');
                }
                $chunk = @fread($socket, 4096);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $head .= $chunk;
                if (strlen($head) > 65536) {
                    throw new ProcessingException('invalid_response', '出站响应头过大');
                }
            }
            [$rawHead, $body] = array_pad(explode("\r\n\r\n", $head, 2), 2, '');
            $lines = preg_split('/\r\n/', $rawHead) ?: [];
            $statusLine = (string) array_shift($lines);
            if (!preg_match('/^HTTP\/1\.[01] ([1-5][0-9]{2})/', $statusLine, $matched)) {
                throw new ProcessingException('invalid_response', '出站响应状态无效');
            }
            $status = (int) $matched[1];
            if ($status >= 300 && $status < 400) {
                throw new ProcessingException('invalid_response', '出站请求发生重定向');
            }
            while (true) {
                if (microtime(true) >= $deadline) {
                    throw new ProcessingException('total_timeout', '出站请求总超时');
                }
                $chunk = @fread($socket, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $body .= $chunk;
                if (strlen($body) > self::MAX_RESPONSE_BYTES) {
                    throw new ProcessingException('response_too_large', '出站响应体超过最大限制');
                }
            }
            return ['status' => $status, 'body' => $body, 'ip' => $target['ip']];
        } finally {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
    }

    /** 审计只记录主机/端口/类别，绝不记录 URL 凭证、Header、Key 或响应正文。 */
    private static function audit(string $host, int $port, string $scheme, string $result, string $category = ''): void
    {
        if (!config('security.outbound_audit_enabled', false)) {
            return;
        }
        $path = (string) config('security.outbound_audit_log', dirname(__DIR__, 3) . '/storage/logs/outbound-audit.log');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, (string) json_encode([
            'at' => date(DATE_ATOM),
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme,
            'result' => $result,
            'category' => $category,
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    private static function fail(string $host, int $port, string $category, string $message): never
    {
        self::audit($host, $port, '', 'blocked', $category);
        throw new ProcessingException($category, $message);
    }
}
