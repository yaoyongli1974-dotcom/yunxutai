<?php
declare(strict_types=1);

/** v2.1.5 Webhook E2E 本地接收端：记录请求并模拟 200/500/429。仅测试使用。 */

$port = (int) ($argv[1] ?? 0);
$log = (string) ($argv[2] ?? '');
if ($port <= 0 || $log === '') {
    exit(2);
}
$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    exit(2);
}

while (true) {
    $conn = @stream_socket_accept($server, 30);
    if ($conn === false) {
        continue;
    }
    $data = '';
    while (true) {
        $part = @fread($conn, 8192);
        if ($part === false || $part === '') {
            break;
        }
        $data .= $part;
        if (str_contains($data, "\r\n\r\n")) {
            $headerBlock = substr($data, 0, (int) strpos($data, "\r\n\r\n"));
            if (preg_match('~Content-Length:\s*(\d+)~i', $headerBlock, $m)) {
                $bodyLength = (int) $m[1];
                $body = substr($data, (int) strpos($data, "\r\n\r\n") + 4);
                if (strlen($body) >= $bodyLength) {
                    break;
                }
            } else {
                break;
            }
        }
    }
    preg_match('~POST\s+(\S+)\s+HTTP/1\.1~', $data, $requestLine);
    $path = (string) ($requestLine[1] ?? '/');
    preg_match('~/scenario/([^/?\s]+)~', $path, $scenarioMatch);
    $scenario = (string) ($scenarioMatch[1] ?? 'ok');
    preg_match('~X-Alert-Signature:\s*([^\r\n]+)~i', $data, $signatureMatch);
    $body = substr($data, (int) strpos($data, "\r\n\r\n") + 4);
    @file_put_contents($log, (string) json_encode([
        'scenario' => $scenario, 'path' => $path,
        'signature' => trim((string) ($signatureMatch[1] ?? '')),
        'body' => $body, 'at' => microtime(true),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);

    $status = match ($scenario) {
        'http500' => 500,
        'http429' => 429,
        default => 200,
    };
    $reason = match ($status) {
        200 => 'OK', 500 => 'Internal Server Error', default => 'Too Many Requests',
    };
    $extra = $status === 429 ? "Retry-After: 1\r\n" : '';
    @fwrite($conn, "HTTP/1.1 {$status} {$reason}\r\nContent-Type: application/json\r\n{$extra}Content-Length: 2\r\nConnection: close\r\n\r\n{}");
    @fclose($conn);
}
