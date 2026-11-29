<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 A：统一 Provider/Webhook 出站安全策略测试。
 * 全部为确定性用例：受限地址判定、URL 校验、DNS 全量检查、IP 固定、客户端接入。
 */

use App\Services\Ai\OpenAiClient;
use App\Services\Ai\ProcessingClient;
use App\Services\Ai\ProcessingException;
use App\Services\Ai\ProviderNetworkPolicy;
use App\Services\Alert\WebhookChannel;

echo "\n[v2.1.6 专项 A：Provider 出站安全]\n";

test('v216：受限 IPv4 与特殊用途地址全部拒绝', static function (): void {
    foreach ([
        '0.0.0.0', '0.1.2.3', '10.0.0.1', '100.64.0.1', '100.127.255.255',
        '127.0.0.1', '127.255.255.254', '169.254.169.254', '172.16.0.1',
        '172.31.255.255', '192.168.1.1', '192.0.0.1', '192.0.2.1',
        '198.18.0.1', '198.19.255.255', '198.51.100.7', '203.0.113.9',
        '224.0.0.1', '240.0.0.1', '255.255.255.255',
    ] as $ip) {
        check(ProviderNetworkPolicy::isBlockedIp($ip), '应拒绝 IPv4：' . $ip);
    }
});

test('v216：公网 IPv4 不被误杀', static function (): void {
    foreach (['8.8.8.8', '1.1.1.1', '93.184.216.34', '100.128.0.1', '172.32.0.1', '192.170.0.1'] as $ip) {
        check(!ProviderNetworkPolicy::isBlockedIp($ip), '不应拒绝公网 IPv4：' . $ip);
    }
});

test('v216：受限 IPv6、IPv4-mapped IPv6 全部拒绝', static function (): void {
    foreach ([
        '::', '::1', 'fc00::1', 'fd12:3456::1', 'fe80::1', 'fec0::1',
        '2001:db8::1', '100::1', 'ff02::1',
        '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::ffff:192.168.1.1',
        '::ffff:169.254.169.254', '::127.0.0.1', '::10.0.0.1',
    ] as $ip) {
        check(ProviderNetworkPolicy::isBlockedIp($ip), '应拒绝 IPv6：' . $ip);
    }
});

test('v216：公网 IPv6 不被误杀', static function (): void {
    foreach (['2606:4700:4700::1111', '2001:4860:4860::8888', '2400:cb00::1'] as $ip) {
        check(!ProviderNetworkPolicy::isBlockedIp($ip), '不应拒绝公网 IPv6：' . $ip);
    }
});

test('v216：危险 URL 由统一策略拒绝', static function (): void {
    foreach ([
        'http://api.example.com/v1',
        'http://localhost/ocr',
        'http://127.0.0.1:8110/ocr',
        'https://192.168.1.10/',
        'https://10.0.0.5/',
        'https://169.254.169.254/latest/meta-data/',
        'https://[::1]/',
        'https://[fc00::1]/',
        'https://user:pass@api.example.com/',
        'https://api.example.com:8443/v1',
        'https://metadata.google.internal/',
        'ftp://api.example.com/',
    ] as $url) {
        try {
            ProviderNetworkPolicy::validateEndpoint($url);
            check(false, '危险 URL 未被拒绝：' . $url);
        } catch (ProcessingException $e) {
            check(in_array($e->category, ['validation_error', 'dns_error'], true), '拒绝类别异常：' . $e->category);
        }
    }
});

test('v216：DNS A/AAAA 全量检查，混合公网/内网记录被拒绝', static function (): void {
    $mixed = static fn (string $host): array => ['93.184.216.34', '10.0.0.5'];
    try {
        ProviderNetworkPolicy::validateEndpoint('https://cdn.example.com/v1', false, $mixed);
        check(false, '混合 DNS 记录不应通过');
    } catch (ProcessingException $e) {
        check($e->category === 'validation_error', '应归类 validation_error，实际 ' . $e->category);
    }
    $mapped = static fn (string $host): array => ['93.184.216.34', '::ffff:192.168.0.9'];
    try {
        ProviderNetworkPolicy::validateEndpoint('https://cdn.example.com/v1', false, $mapped);
        check(false, 'IPv4-mapped 内网记录不应通过');
    } catch (ProcessingException $e) {
        check($e->category === 'validation_error', '应归类 validation_error');
    }
});

test('v216：DNS 解析空结果被拒绝且目标 IP 固定', static function (): void {
    $empty = static fn (string $host): array => [];
    try {
        ProviderNetworkPolicy::validateEndpoint('https://cdn.example.com/v1', false, $empty);
        check(false, 'DNS 空结果不应通过');
    } catch (ProcessingException $e) {
        check($e->category === 'dns_error', '应归类 dns_error');
    }
    $resolver = static fn (string $host): array => ['93.184.216.34', '2606:4700:4700::1111'];
    $target = ProviderNetworkPolicy::validateEndpoint('https://cdn.example.com/v1', false, $resolver);
    check($target['ip'] === '93.184.216.34', '应固定到首个已验证 IP，实际 ' . $target['ip']);
    check($target['host'] === 'cdn.example.com', 'TLS 主机名必须保留原域名');
});

test('v216：OpenAiClient 图片下载统一走出站策略', static function (): void {
    $client = new OpenAiClient('https://api.example.com/v1', 'sk-DO-NOT-LOG', 'm', 'i', 2, 2, 5);
    $method = new ReflectionMethod(OpenAiClient::class, 'downloadProviderImage');
    foreach ([
        'https://user:pass@api.example.com/img.png',
        'http://api.example.com/img.png',
        'https://127.0.0.1/img.png',
        'https://10.0.0.5/img.png',
        'https://[::1]/img.png',
        'https://169.254.169.254/img.png',
    ] as $url) {
        try {
            $method->invoke($client, $url);
            check(false, '图片下载未拒绝危险地址：' . $url);
        } catch (ProcessingException $e) {
            check($e->category === 'validation_error', '图片下载拒绝类别异常：' . $e->category);
        }
    }
});

test('v216：Webhook 管理员配置地址同样受策略约束且密钥不泄露', static function (): void {
    $secret = 'whsec-DO-NOT-LOG-1234';
    foreach (['http://webhook.example.com/hook', 'https://10.0.0.5/hook', 'https://user:pass@webhook.example.com/hook'] as $url) {
        $channel = new WebhookChannel($url, $secret);
        $result = $channel->send(['dedup_key' => 'v216test', 'rule' => 'x', 'level' => 'P1', 'status' => 'firing']);
        check($result['ok'] === false, '危险 Webhook 地址必须发送失败');
        check($result['error'] === 'webhook_url_blocked', '应返回 webhook_url_blocked');
        check(!str_contains((string) $result['error'], $secret), '错误中不得包含密钥');
    }
});

test('v216：管理端模型拉取使用统一有界出站请求', static function (): void {
    $source = (string) file_get_contents((string) (new ReflectionClass(\App\Controllers\Admin\AiServiceController::class))->getFileName());
    check(str_contains($source, 'ProviderNetworkPolicy::get'), '管理端必须走统一出站策略');
    check(!str_contains($source, 'file_get_contents($baseUrl'), '不得再使用直连 URL 的 file_get_contents');
    try {
        ProviderNetworkPolicy::get('http://127.0.0.1:1/models');
        check(false, '管理端出站不得访问 loopback HTTP');
    } catch (ProcessingException $e) {
        check($e->category === 'validation_error', '应归类 validation_error');
    }
});

test('v216：ProcessingClient 复用统一策略，不再维护独立副本', static function (): void {
    $source = (string) file_get_contents((string) (new ReflectionClass(ProcessingClient::class))->getFileName());
    check(str_contains($source, 'ProviderNetworkPolicy::validateEndpoint'), 'ProcessingClient 必须调用统一策略');
    check(!str_contains($source, 'function isBlockedIp'), 'ProcessingClient 不应保留独立 IP 判定副本');
    foreach (['http://provider.example.com/ocr', 'https://127.0.0.1/ocr', 'https://10.0.0.5/ocr'] as $url) {
        try {
            ProcessingClient::validateEndpoint($url);
            check(false, 'ProcessingClient 未拒绝：' . $url);
        } catch (ProcessingException $e) {
            check(in_array($e->category, ['validation_error', 'dns_error'], true), '类别异常：' . $e->category);
        }
    }
});
