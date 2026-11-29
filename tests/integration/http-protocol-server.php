<?php
declare(strict_types=1);

/**
 * v2.1.5 Provider HTTP 协议异常 Mock Server（仅测试使用）。
 * 原始 TCP 响应，便于精确制造重复 Content-Length、CL/TE 冲突、非法 chunk、
 * 累计超限、超长/超量响应头等场景。由 provider-http-security.php 启动。
 */

$port = (int) ($argv[1] ?? 0);
if ($port <= 0) {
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
    $request = '';
    while (!str_contains($request, "\r\n\r\n")) {
        $part = @fread($conn, 8192);
        if ($part === false || $part === '') {
            break;
        }
        $request .= $part;
    }
    preg_match('~/case/([^/?\s]+)~', $request, $matched);
    $case = (string) ($matched[1] ?? 'ok');
    $json = '{"choices":[{"message":{"content":"mock ok"}}]}';
    $response = '';

    switch ($case) {
        case 'ok':
            $response = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n"
                . 'Content-Length: ' . strlen($json) . "\r\nConnection: close\r\n\r\n" . $json;
            break;
        case 'cl_over':
            // 声明 8 MiB + 1，读取前必须拒绝，不发送正文。
            $response = "HTTP/1.1 200 OK\r\nContent-Length: 8388609\r\nConnection: close\r\n\r\n";
            break;
        case 'cl_invalid':
            $response = "HTTP/1.1 200 OK\r\nContent-Length: 12abc\r\nConnection: close\r\n\r\n";
            break;
        case 'cl_mismatch':
            $response = "HTTP/1.1 200 OK\r\nContent-Length: 200\r\nConnection: close\r\n\r\nshort";
            break;
        case 'dup_cl':
            $response = "HTTP/1.1 200 OK\r\nContent-Length: 10\r\nContent-Length: 20\r\nConnection: close\r\n\r\n";
            break;
        case 'cl_te':
            $response = "HTTP/1.1 200 OK\r\nContent-Length: 10\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
            break;
        case 'bad_chunk':
            $response = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\nZZZZ\r\n";
            break;
        case 'chunked_over':
            // 100 个 100000 字节分块 = 10 MB，单块均小于 8 MiB，但累计超限。
            $response = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
            $piece = str_repeat('a', 100000);
            for ($i = 0; $i < 100; $i++) {
                $response .= dechex(100000) . "\r\n" . $piece . "\r\n";
            }
            $response .= "0\r\n\r\n";
            break;
        case 'chunked_no_end':
            $response = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n5\r\nhello\r\n";
            break;
        case 'close_over':
            $response = "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n" . str_repeat('b', 8388609);
            break;
        case 'many_headers':
            $response = "HTTP/1.1 200 OK\r\n";
            for ($i = 0; $i < 150; $i++) {
                $response .= 'X-Test-' . $i . ": v\r\n";
            }
            $response .= "Connection: close\r\n\r\n";
            break;
        case 'long_header':
            $response = "HTTP/1.1 200 OK\r\nX-Long: " . str_repeat('x', 9000) . "\r\nConnection: close\r\n\r\n";
            break;
        case 'bad_status':
            $response = "NOT-HTTP something\r\nConnection: close\r\n\r\n";
            break;
        case 'http408':
            $response = "HTTP/1.1 408 Request Timeout\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
            break;
        case 'slow_header':
            usleep(3000000);
            $response = "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
            break;
        default:
            $response = "HTTP/1.1 500 Internal Server Error\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
            break;
    }

    @fwrite($conn, $response);
    @fclose($conn);
}
