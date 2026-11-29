<?php
declare(strict_types=1);

/**
 * v2.1.4 Provider 超时与错误分类矩阵。
 * 使用本地 Mock HTTP Server；不连接任何真实付费 Provider。
 */

use App\Services\Ai\OpenAiClient;
use App\Services\Ai\ProcessingClient;
use App\Services\Ai\ProcessingException;

require_once __DIR__ . '/../Support/Harness.php';
// ProcessingException 与 ProcessingClient 同文件定义，测试需显式加载以确保异常类可用。
require_once BASE_PATH . '/app/Services/Ai/ProcessingClient.php';

$port = 0;
$probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe !== false) {
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    fclose($probe);
}
if ($port <= 0) {
    throw new RuntimeException('无法分配本地 Mock 端口');
}
$mockLog = sys_get_temp_dir() . '/v214-mock-provider-' . getmypid() . '.jsonl';
@unlink($mockLog);
putenv('MOCK_REQUEST_LOG=' . $mockLog);
$serverOut = sys_get_temp_dir() . '/v214-mock-provider-' . getmypid() . '.log';
$mock = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/mock-provider-server.php'],
    [1 => ['file', $serverOut, 'a'], 2 => ['file', $serverOut, 'a']],
    $pipes
);
if (!is_resource($mock)) {
    throw new RuntimeException('无法启动 Mock Provider');
}
for ($i = 0; $i < 100; $i++) {
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($socket !== false) {
        fclose($socket);
        break;
    }
    usleep(50000);
}
$secret = 'sk-v214-test-secret-DO-NOT-LOG-9f3a';
$privatePrompt = '隐私姓名：测试家庭秘密内容';

/** @return array{0:?ProcessingException,1:float} */
$call = static function (string $case, int $connect, int $read, int $total) use ($port, $secret, $privatePrompt): array {
    $client = new OpenAiClient(
        'http://127.0.0.1:' . $port . '/case/' . $case,
        $secret,
        'mock-model',
        'mock-image',
        $connect,
        $read,
        $total,
        true
    );
    $start = microtime(true);
    try {
        $client->generateText('system', $privatePrompt);
        return [null, microtime(true) - $start];
    } catch (ProcessingException $e) {
        return [$e, microtime(true) - $start];
    }
};

test('Provider 成功响应与分类', static function () use ($call): void {
    [$error] = $call('ok', 2, 2, 10);
    check($error === null, '正常响应不应抛异常：' . ($error ? $error->category . ' ' . $error->getMessage() : ''));
});

test('Provider 非法 JSON / 空响应 / 响应中断分类', static function () use ($call): void {
    $cases = [
        'invalid_json' => 'invalid_response',
        'empty' => 'empty_content',
        'truncated' => 'invalid_response',
    ];
    foreach ($cases as $case => $expected) {
        [$error] = $call($case, 2, 2, 10);
        check($error !== null && $error->category === $expected, $case . ' 期望 ' . $expected . '，实际 ' . ($error->category ?? 'null') . ' ' . ($error->getMessage() ?? ''));
    }
});

test('Provider HTTP 429/500/503/401 分类', static function () use ($call): void {
    $cases = [
        'http401' => ['auth_error', false],
        'http429' => ['rate_limited', true],
        'http500' => ['server_error', true],
        'http503' => ['server_error', true],
    ];
    foreach ($cases as $case => [$category, $retryable]) {
        [$error] = $call($case, 2, 2, 10);
        check($error !== null && $error->category === $category, $case . ' 分类错误：' . ($error->category ?? 'null'));
        check($error !== null && $error->retryable === $retryable, $case . ' retryable 错误');
    }
});

test('Provider 读取超时：服务器 3 秒无响应，1 秒读取超时生效', static function () use ($call): void {
    [$error, $elapsed] = $call('slow', 2, 1, 10);
    check($error !== null && $error->category === 'read_timeout', '期望 read_timeout，实际 ' . ($error->category ?? 'null'));
    check($elapsed < 2.5, '读取超时未及时生效：' . round($elapsed, 2) . 's');
});

test('Provider 总超时：读取预算 10 秒但总预算 2 秒', static function () use ($call): void {
    [$error, $elapsed] = $call('hang', 2, 10, 2);
    check($error !== null && $error->category === 'total_timeout', '期望 total_timeout，实际 ' . ($error->category ?? 'null'));
    check($elapsed < 3.5, '总超时未及时生效：' . round($elapsed, 2) . 's');
});

test('Provider 连接失败分类：无监听端口返回 network_error', static function () use ($port, $secret): void {
    // 本环境存在透明代理：任意公网/保留地址均会立即 TCP 连接成功，
    // 因此“连接阶段超时”事件无法在本地真实复现，记为 BLOCKED（见 08_PROVIDER_TIMEOUT_REPORT.md）。
    $closedPort = $port === 65535 ? 65534 : $port + 1;
    $client = new OpenAiClient('http://127.0.0.1:' . $closedPort, $secret, 'm', 'i', 1, 2, 4, true);
    $start = microtime(true);
    $category = 'none';
    try {
        $client->generateText('system', 'connection failure probe');
    } catch (ProcessingException $e) {
        $category = $e->category;
    }
    $elapsed = microtime(true) - $start;
    check(in_array($category, ['network_error', 'connect_timeout'], true), '连接失败分类异常：' . $category);
    check($elapsed <= 4.0, '连接阶段未受超时约束：' . round($elapsed, 2) . 's');
});

test('Provider 异常与请求日志不泄露密钥和隐私正文', static function () use ($call, $secret, $privatePrompt, $mockLog): void {
    $call('http500', 2, 2, 10);
    [$error] = $call('invalid_json', 2, 2, 10);
    check($error !== null, '应产生异常');
    $message = $error->getMessage();
    check_not_contains($message, $secret, '异常信息泄露 API Key');
    check_not_contains($message, $privatePrompt, '异常信息泄露隐私正文');
    $log = (string) @file_get_contents($mockLog);
    check_not_contains($log, $secret, 'Mock 请求日志泄露 API Key');
    check_contains($log, '"auth_present":true', 'Mock 日志未记录鉴权头存在性');
});

test('Provider 重试分类：仅可重试类别进入重试', static function (): void {
    check(ProcessingClient::isRetryable(new ProcessingException('rate_limited', 'x', true)), '限流应可重试');
    check(ProcessingClient::isRetryable(new ProcessingException('connect_timeout', 'x', true)), '连接超时应可重试');
    check(!ProcessingClient::isRetryable(new ProcessingException('auth_error', 'x')), '鉴权失败不可重试');
    check(!ProcessingClient::isRetryable(new ProcessingException('empty_content', 'x')), '空内容不可重试');
    check(!ProcessingClient::isRetryable(new RuntimeException('x')), '普通异常不可重试');
});

proc_terminate($mock);
proc_close($mock);
echo '  Mock Provider 端口=' . $port . ' 请求数=' . count(file($mockLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) . "\n";
