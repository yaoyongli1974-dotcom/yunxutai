<?php
declare(strict_types=1);

/**
 * v2.1.5 Provider HTTP 响应解析安全测试。
 * 使用原始 TCP Mock Server 精确制造协议异常，全部走真实 socket IO。
 */

use App\Services\Ai\OpenAiClient;
use App\Services\Ai\ProcessingException;

$secret = 'sk-v215-http-security-DO-NOT-LOG-7c1f';

$probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
check($probe !== false, '无法分配测试端口');
$name = (string) stream_socket_get_name($probe, false);
$port = (int) substr($name, (int) strrpos($name, ':') + 1);
@fclose($probe);

$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/http-protocol-server.php') . ' ' . $port;
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$process = proc_open($cmd, $descriptors, $pipes);
check(is_resource($process), '无法启动 HTTP 协议 Mock Server');

for ($i = 0; $i < 50; $i++) {
    $probeConn = @stream_socket_client('tcp://127.0.0.1:' . $port, $e, $s, 0.2);
    if ($probeConn !== false) {
        @fclose($probeConn);
        break;
    }
    usleep(20000);
}

$call = static function (string $case, int $connect = 2, int $read = 2, int $total = 10) use ($port, $secret): ?ProcessingException {
    $client = new OpenAiClient('http://127.0.0.1:' . $port . '/case/' . $case, $secret, 'm', 'i', $connect, $read, $total, true);
    try {
        $client->generateText('system', 'private prompt ' . $secret);
        return null;
    } catch (ProcessingException $e) {
        return $e;
    }
};

test('Provider 正常 JSON 响应仍可解析', static function () use ($call): void {
    check($call('ok') === null, '正常响应不应抛出异常');
});

test('Content-Length 超过 8 MiB 时读取前拒绝', static function () use ($call): void {
    $e = $call('cl_over');
    check($e !== null && $e->category === 'response_too_large', '期望 response_too_large，实际 ' . ($e->category ?? 'null'));
});

test('非法 Content-Length 被拒绝', static function () use ($call): void {
    $e = $call('cl_invalid');
    check($e !== null && $e->category === 'invalid_response', '期望 invalid_response，实际 ' . ($e->category ?? 'null'));
});

test('Content-Length 与实际长度不一致被拒绝', static function () use ($call): void {
    $e = $call('cl_mismatch');
    check($e !== null && $e->category === 'invalid_response', '期望 invalid_response，实际 ' . ($e->category ?? 'null'));
});

test('重复且冲突的 Content-Length 被拒绝', static function () use ($call): void {
    $e = $call('dup_cl');
    check($e !== null && $e->category === 'invalid_response', '期望 invalid_response，实际 ' . ($e->category ?? 'null'));
});

test('Content-Length 与 Transfer-Encoding 同时出现被拒绝', static function () use ($call): void {
    $e = $call('cl_te');
    check($e !== null && $e->category === 'invalid_response', '期望 invalid_response，实际 ' . ($e->category ?? 'null'));
});

test('非法 chunk 长度被拒绝', static function () use ($call): void {
    $e = $call('bad_chunk');
    check($e !== null && $e->category === 'invalid_response', '期望 invalid_response，实际 ' . ($e->category ?? 'null'));
});

test('chunked 累计超过 8 MiB 被拒绝（多分块不可绕过）', static function () use ($call): void {
    $e = $call('chunked_over', 2, 3, 20);
    check($e !== null && $e->category === 'response_too_large', '期望 response_too_large，实际 ' . ($e->category ?? 'null'));
});

test('chunked 缺少终止块被拒绝', static function () use ($call): void {
    $e = $call('chunked_no_end');
    check($e !== null && $e->category === 'invalid_response', '期望 invalid_response，实际 ' . ($e->category ?? 'null'));
});

test('Connection-close 累计超过 8 MiB 被拒绝', static function () use ($call): void {
    $e = $call('close_over', 2, 3, 20);
    check($e !== null && $e->category === 'response_too_large', '期望 response_too_large，实际 ' . ($e->category ?? 'null'));
});

test('响应头数量超限被拒绝', static function () use ($call): void {
    $e = $call('many_headers');
    check($e !== null && $e->category === 'invalid_response', '期望 invalid_response，实际 ' . ($e->category ?? 'null'));
});

test('单个响应头超长被拒绝', static function () use ($call): void {
    $e = $call('long_header');
    check($e !== null && $e->category === 'invalid_response', '期望 invalid_response，实际 ' . ($e->category ?? 'null'));
});

test('非法 HTTP 状态行被拒绝', static function () use ($call): void {
    $e = $call('bad_status');
    check($e !== null && $e->category === 'invalid_response', '期望 invalid_response，实际 ' . ($e->category ?? 'null'));
});

test('HTTP 408 归类为结果不确定且不可重试', static function () use ($call): void {
    $e = $call('http408');
    check($e !== null && $e->category === 'unknown_result', '期望 unknown_result，实际 ' . ($e->category ?? 'null'));
    check($e !== null && $e->retryable === false, '408 不得自动重试');
});

test('响应时间预算耗尽归类 total_timeout 且不可盲目重试', static function () use ($call): void {
    $e = $call('slow_header', 2, 3, 1);
    check($e !== null && in_array($e->category, ['total_timeout', 'read_timeout'], true), '期望超时类异常，实际 ' . ($e->category ?? 'null'));
    check($e !== null && $e->retryable === false, '结果不确定的超时不得自动重试');
});

test('远程 Provider 禁止明文 HTTP', static function (): void {
    $client = new OpenAiClient('http://provider.example.test/v1', 'sk-v215', 'm', 'i', 2, 2, 5);
    try {
        $client->generateText('system', 'prompt');
        check(false, '远程明文 HTTP 未被拒绝');
    } catch (ProcessingException $e) {
        check($e->category === 'validation_error', '期望 validation_error，实际 ' . $e->category);
    }
});

test('协议异常异常信息不泄露 API Key 或请求正文', static function () use ($call, $secret): void {
    foreach (['cl_over', 'dup_cl', 'cl_te', 'bad_chunk', 'many_headers'] as $case) {
        $e = $call($case);
        check($e !== null, $case . ' 应产生异常');
        check($e !== null && !str_contains($e->getMessage(), $secret), $case . ' 异常泄露 API Key');
        check($e !== null && !str_contains($e->getMessage(), 'private prompt'), $case . ' 异常泄露请求正文');
    }
});

if (is_resource($process)) {
    proc_terminate($process);
    proc_close($process);
}
