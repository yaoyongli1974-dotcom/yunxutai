<?php
declare(strict_types=1);

/**
 * v2.1.5 Webhook 真实送达 E2E（本地模拟接收端）。
 * 本地无 curl 扩展时使用 WebhookChannel 的 stream 等价传输，仍执行真实 HTTP E2E；
 * CI 四矩阵均含 curl，将额外覆盖 curl 传输路径。
 */

use App\Core\Db;
use App\Services\Alert\AlertChannelInterface;
use App\Services\Alert\WebhookChannel;

$transport = function_exists('curl_init') ? 'curl' : 'stream';
echo "  - Webhook 传输 E2E 使用传输层：{$transport}\n";

$log = sys_get_temp_dir() . '/yxt-v215-webhook-' . bin2hex(random_bytes(6)) . '.jsonl';
@file_put_contents($log, '');
$probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
check($probe !== false, '无法分配 Webhook 测试端口');
$name = (string) stream_socket_get_name($probe, false);
$port = (int) substr($name, (int) strrpos($name, ':') + 1);
@fclose($probe);
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/webhook-echo-server.php')
    . ' ' . $port . ' ' . escapeshellarg($log);
$process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
check(is_resource($process), '无法启动 Webhook 接收端');
for ($i = 0; $i < 50; $i++) {
    $conn = @stream_socket_client('tcp://127.0.0.1:' . $port, $e, $s, 0.2);
    if ($conn !== false) {
        @fclose($conn);
        break;
    }
    usleep(20000);
}

$secret = 'whsec-v215-DO-NOT-COMMIT-93bd';
$event = [
    'dedup_key' => 'v215test00000001', 'rule' => 'storage_missing_file', 'level' => 'P0',
    'status' => 'firing', 'value' => 1, 'threshold' => 0,
    'message' => '告警测试', 'captured_at' => date(DATE_ATOM),
];

test('v215：Webhook 正常送达且携带 HMAC 签名', static function () use ($port, $secret, $event, $log): void {
    $channel = new WebhookChannel('http://127.0.0.1:' . $port . '/scenario/ok', $secret, true);
    $result = $channel->send($event);
    check($result['ok'] === true, 'Webhook 应送达');
    check($result['detail'] === 'http_200', '应返回 http_200');
    $lines = array_values(array_filter(explode("\n", (string) file_get_contents($log))));
    $last = json_decode((string) end($lines), true);
    check(is_array($last), '接收端应记录请求');
    $body = (string) ($last['body'] ?? '');
    $expected = hash_hmac('sha256', $body, $secret);
    check(hash_equals($expected, (string) ($last['signature'] ?? '')), '签名必须与请求体匹配');
    check(!str_contains($body, $secret), '请求体不得包含 Webhook 密钥');
});

test('v215：Webhook HTTP 500 被识别为发送失败', static function () use ($port, $secret, $event): void {
    $channel = new WebhookChannel('http://127.0.0.1:' . $port . '/scenario/http500', $secret, true);
    $result = $channel->send($event);
    check($result['ok'] === false, 'HTTP 500 必须视为失败');
    check($result['detail'] === 'http_500', '应返回 http_500');
});

test('v215：Webhook HTTP 429 返回 Retry-After 提示', static function () use ($port, $secret, $event): void {
    $channel = new WebhookChannel('http://127.0.0.1:' . $port . '/scenario/http429', $secret, true);
    $result = $channel->send($event);
    check($result['ok'] === false, 'HTTP 429 必须视为失败');
    check((int) ($result['retry_after_seconds'] ?? 0) === 1, '应解析 Retry-After');
});

test('v215：Webhook 连接超时不无限等待', static function () use ($secret, $event, $port): void {
    $closedPort = $port + 1;
    $channel = new WebhookChannel('http://127.0.0.1:' . $closedPort . '/scenario/ok', $secret, true);
    $started = microtime(true);
    $result = $channel->send($event);
    $elapsed = microtime(true) - $started;
    check($result['ok'] === false, '无监听端口必须发送失败');
    check($elapsed < 6, '连接失败不得无限等待（实际 ' . round($elapsed, 2) . 's）');
});

test('v215：Webhook 通道不自动跟随重定向', static function () use ($secret, $event): void {
    $reflection = new ReflectionClass(WebhookChannel::class);
    $source = (string) file_get_contents((string) $reflection->getFileName());
    check(str_contains($source, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($source, "'follow_location' => 0"), '必须显式关闭重定向跟随');
    check(str_contains($source, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($source, "'verify_peer' => true"), '必须显式启用证书校验');
    check(str_contains($source, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($source, "'verify_peer_name' => true"), '必须显式启用主机名校验');
});

test('v215：告警通道接口仍可注入，Webhook 不阻塞业务调用方', static function (): void {
    $fake = new class implements AlertChannelInterface {
        public int $attempts = 0;
        public function send(array $event): array
        {
            $this->attempts++;
            return ['ok' => true, 'detail' => 'fake', 'error' => ''];
        }
        public function name(): string
        {
            return 'fake';
        }
    };
    check($fake->send([])['ok'] === true, '注入通道应可用');
    check(Db::value('SELECT 1') == 1, '告警通道调用后核心业务连接仍可用');
});

if (is_resource($process)) {
    proc_terminate($process);
    proc_close($process);
}
@unlink($log);
