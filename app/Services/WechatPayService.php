<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use App\Core\Request;

/**
 * 微信支付 v3 Native 扫码适配器（零第三方 SDK，直接 HTTPS JSON API）。
 *
 * 仅使用服务端商户证书签名与平台公钥验签；密钥只从受限文件/环境读取，不写入日志。
 */
final class WechatPayService
{
    private const API_TIMEOUT_MIN = 3;
    private const API_TIMEOUT_MAX = 60;
    private const NOTIFY_MAX_SKEW_SECONDS = 300;

    /** @return array<string,mixed> */
    public static function config(): array
    {
        $cfg = config('payment.wechat', []);
        return is_array($cfg) ? $cfg : [];
    }

    /** @return list<string> */
    public static function missingConfig(): array
    {
        $cfg = self::config();
        $missing = [];
        foreach (['appid', 'mchid', 'api_v3_key', 'merchant_serial', 'platform_serial', 'notify_url'] as $key) {
            if (trim((string) ($cfg[$key] ?? '')) === '') {
                $missing[] = $key;
            }
        }
        $privateKey = trim((string) ($cfg['private_key_path'] ?? ''));
        if ($privateKey === '' || !is_readable($privateKey)) {
            $missing[] = 'private_key_path';
        }
        $platformKey = trim((string) ($cfg['platform_public_key_path'] ?? ''));
        $platformCert = trim((string) ($cfg['platform_cert_path'] ?? ''));
        if (($platformKey === '' || !is_readable($platformKey)) && ($platformCert === '' || !is_readable($platformCert))) {
            $missing[] = 'platform_public_key_path_or_platform_cert_path';
        }
        $apiV3Key = (string) ($cfg['api_v3_key'] ?? '');
        if ($apiV3Key !== '' && strlen($apiV3Key) !== 32) {
            $missing[] = 'api_v3_key(32 bytes)';
        }
        $notifyUrl = trim((string) ($cfg['notify_url'] ?? ''));
        if ($notifyUrl !== '' && !str_starts_with($notifyUrl, 'https://')) {
            $missing[] = 'notify_url(https)';
        }
        return array_values(array_unique($missing));
    }

    public static function isConfigured(): bool
    {
        return self::missingConfig() === [];
    }

    public static function assertConfigured(): void
    {
        $missing = self::missingConfig();
        if ($missing !== []) {
            throw new HttpException(503, '微信支付尚未配置完整，请联系管理员完成商户参数配置');
        }
        $problem = self::apiBaseProblem((string) (self::config()['api_base'] ?? ''));
        if ($problem !== null) {
            throw new HttpException(503, '微信支付 API 地址配置不安全：' . $problem);
        }
    }

    /**
     * 校验微信支付 API 基地址。
     *
     * 生产环境只允许官方 HTTPS 主机；任意环境都拒绝 URL 用户信息段、非 http(s) 协议、非法端口与查询串；
     * 非生产环境仅允许对本地回环地址使用 HTTP，便于受控 Mock 注入。
     */
    public static function apiBaseProblem(string $apiBase, ?string $env = null): ?string
    {
        $apiBase = trim($apiBase);
        if ($apiBase === '') {
            $apiBase = 'https://api.mch.weixin.qq.com';
        }
        $env ??= (string) config('app.env', '');
        $parts = parse_url($apiBase);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '必须是合法的 http(s) URL。';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return '禁止包含 URL 用户信息段（userinfo）。';
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            return '禁止包含查询串或片段。';
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['https', 'http'], true)) {
            return '仅支持 HTTPS（本地受控 Mock 可使用 HTTP 回环地址）。';
        }
        $host = strtolower((string) $parts['host']);
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
        if ($env === 'production') {
            if ($scheme !== 'https') {
                return '生产环境微信支付 API 地址必须使用 HTTPS。';
            }
            if ($host !== 'api.mch.weixin.qq.com') {
                return '生产环境微信支付 API 地址只允许 api.mch.weixin.qq.com。';
            }
            if (isset($parts['port']) && (int) $parts['port'] !== 443) {
                return '生产环境微信支付 API 地址只允许默认 443 端口。';
            }
            $path = (string) ($parts['path'] ?? '');
            if ($path !== '' && $path !== '/') {
                return '生产环境微信支付 API 地址不得包含额外路径。';
            }
            return null;
        }
        if ($scheme === 'http' && !$isLoopback) {
            return '非生产环境仅允许对本机回环 Mock 地址使用 HTTP。';
        }
        return null;
    }

    /**
     * 生成 Native 下单请求包（不含网络副作用，便于测试与审计）。
     *
     * @param array<string,mixed> $tx
     * @return array<string,mixed>
     */
    public static function nativeOrderPayload(array $tx, ?array $cfg = null): array
    {
        $cfg ??= self::config();
        $expire = time() + 1800;
        return [
            'appid' => (string) ($cfg['appid'] ?? ''),
            'mchid' => (string) ($cfg['mchid'] ?? ''),
            'description' => self::description($tx),
            'out_trade_no' => (string) ($tx['trade_no'] ?? ''),
            'time_expire' => date('c', $expire),
            'notify_url' => (string) ($cfg['notify_url'] ?? ''),
            'amount' => [
                'total' => (int) ($tx['amount_cents'] ?? 0),
                'currency' => 'CNY',
            ],
        ];
    }

    /**
     * 调用微信支付 Native 下单接口，返回 code_url。
     *
     * @param array<string,mixed> $tx
     * @return array{code_url:string,prepay_id:string,raw:array<string,mixed>}
     */
    public static function createNativeOrder(array $tx): array
    {
        self::assertConfigured();
        $cfg = self::config();
        $path = '/v3/pay/transactions/native';
        $payload = self::nativeOrderPayload($tx, $cfg);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new HttpException(500, '微信支付请求序列化失败');
        }
        $authorization = self::buildAuthorization('POST', $path, $body, $cfg);
        $base = rtrim(self::assertApiBaseAllowed($cfg), '/');
        $timeout = max(self::API_TIMEOUT_MIN, min(self::API_TIMEOUT_MAX, (int) ($cfg['timeout_seconds'] ?? 15)));
        $ch = curl_init($base . $path);
        if ($ch === false) {
            throw new HttpException(502, '微信支付请求初始化失败');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'User-Agent: YunXuTai/1.0 WechatPayNative',
                'Authorization: ' . $authorization,
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        if (!is_string($response)) {
            throw new HttpException(502, '微信支付网络请求失败：' . ($curlError !== '' ? $curlError : '无响应'));
        }
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        if ($status < 200 || $status >= 300) {
            $msg = (string) ($decoded['message'] ?? $decoded['code'] ?? '上游错误');
            throw new HttpException(502, '微信支付下单失败：' . $msg);
        }
        $codeUrl = trim((string) ($decoded['code_url'] ?? ''));
        if ($codeUrl === '' || !str_starts_with($codeUrl, 'weixin://')) {
            throw new HttpException(502, '微信支付下单失败：未返回有效二维码');
        }
        return [
            'code_url' => $codeUrl,
            'prepay_id' => trim((string) ($decoded['prepay_id'] ?? '')),
            'raw' => $decoded,
        ];
    }

    /**
     * 构造 WECHATPAY2-SHA256-RSA2048 Authorization 头。
     *
     * @param array<string,mixed>|null $cfg
     */
    public static function buildAuthorization(
        string $method,
        string $urlPath,
        string $body,
        ?array $cfg = null,
        ?string $nonce = null,
        ?string $timestamp = null
    ): string {
        $cfg ??= self::config();
        $mchid = (string) ($cfg['mchid'] ?? '');
        $serial = (string) ($cfg['merchant_serial'] ?? '');
        $keyPath = (string) ($cfg['private_key_path'] ?? '');
        if ($mchid === '' || $serial === '' || $keyPath === '' || !is_readable($keyPath)) {
            throw new HttpException(503, '微信支付商户签名配置不完整');
        }
        $privateKeyPem = file_get_contents($keyPath);
        $privateKey = is_string($privateKeyPem) ? openssl_pkey_get_private($privateKeyPem) : false;
        if ($privateKey === false) {
            throw new HttpException(503, '微信支付商户私钥不可用');
        }
        $ts = $timestamp ?? (string) time();
        $ns = $nonce ?? bin2hex(random_bytes(16));
        $message = strtoupper($method) . "\n" . $urlPath . "\n" . $ts . "\n" . $ns . "\n" . $body . "\n";
        $signature = '';
        $ok = openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        if (!$ok) {
            throw new HttpException(500, '微信支付请求签名失败');
        }
        return sprintf(
            'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",signature="%s",timestamp="%s",serial_no="%s"',
            $mchid,
            $ns,
            base64_encode($signature),
            $ts,
            $serial
        );
    }

    /**
     * 验证微信支付回调签名并解密 resource，返回解密后的交易对象。
     *
     * @param array<string,mixed> $headers
     * @return array<string,mixed>
     */
    /** @param array<string,mixed> $cfg */
    public static function assertApiBaseAllowed(array $cfg): string
    {
        $base = trim((string) ($cfg['api_base'] ?? ''));
        if ($base === '') {
            $base = 'https://api.mch.weixin.qq.com';
        }
        $problem = self::apiBaseProblem($base);
        if ($problem !== null) {
            throw new HttpException(503, '微信支付 API 地址配置不安全：' . $problem);
        }
        return $base;
    }

    /**
     * 验证微信支付回调签名并解密 resource，返回解密后的交易对象。
     *
     * @param array<string,mixed> $headers
     * @return array<string,mixed>
     */
    public static function verifyAndDecryptNotify(array $headers, string $rawBody, ?array $cfg = null): array
    {
        $cfg ??= self::config();
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower((string) $k)] = is_string($v) ? trim($v) : '';
        }
        $signature = (string) ($normalized['wechatpay-signature'] ?? '');
        $timestamp = (string) ($normalized['wechatpay-timestamp'] ?? '');
        $nonce = (string) ($normalized['wechatpay-nonce'] ?? '');
        $serial = (string) ($normalized['wechatpay-serial'] ?? '');
        if ($signature === '' || $timestamp === '' || $nonce === '') {
            throw new HttpException(400, '微信支付回调缺少验签头');
        }
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::NOTIFY_MAX_SKEW_SECONDS) {
            throw new HttpException(400, '微信支付回调时间戳超出允许范围');
        }
        $expectedSerial = trim((string) ($cfg['platform_serial'] ?? ''));
        if ($expectedSerial === '') {
            throw new HttpException(503, '微信支付平台证书序列号未配置，拒绝回调');
        }
        if ($serial === '' || strcasecmp($expectedSerial, $serial) !== 0) {
            throw new HttpException(401, '微信支付平台证书序列号不匹配');
        }
        $publicKey = self::loadPlatformPublicKey($cfg);
        if ($publicKey === null) {
            throw new HttpException(503, '微信支付平台公钥不可用');
        }
        $message = $timestamp . "\n" . $nonce . "\n" . $rawBody . "\n";
        $signatureBin = base64_decode($signature, true);
        if ($signatureBin === false || openssl_verify($message, $signatureBin, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            throw new HttpException(401, '微信支付回调签名验证失败');
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new HttpException(400, '微信支付回调内容不是合法 JSON');
        }
        $resource = $payload['resource'] ?? null;
        if (!is_array($resource)) {
            throw new HttpException(400, '微信支付回调缺少 resource');
        }
        if ((string) ($resource['algorithm'] ?? '') !== 'AEAD_AES_256_GCM') {
            throw new HttpException(400, '微信支付回调解密算法不受支持');
        }
        $nonceStr = (string) ($resource['nonce'] ?? '');
        if ($nonceStr === '' || strlen($nonceStr) > 16) {
            throw new HttpException(400, '微信支付回调 nonce 不合法');
        }
        $apiV3Key = (string) ($cfg['api_v3_key'] ?? '');
        if (strlen($apiV3Key) !== 32) {
            throw new HttpException(503, '微信支付 APIv3 密钥配置不合法');
        }
        $cipher = base64_decode((string) ($resource['ciphertext'] ?? ''), true);
        if (!is_string($cipher) || strlen($cipher) < 17) {
            throw new HttpException(400, '微信支付回调密文不合法');
        }
        $tag = substr($cipher, -16);
        $data = substr($cipher, 0, -16);
        $plain = openssl_decrypt(
            $data,
            'aes-256-gcm',
            $apiV3Key,
            OPENSSL_RAW_DATA,
            $nonceStr,
            $tag,
            (string) ($resource['associated_data'] ?? '')
        );
        if (!is_string($plain)) {
            throw new HttpException(400, '微信支付回调解密失败');
        }
        $transaction = json_decode($plain, true);
        if (!is_array($transaction)) {
            throw new HttpException(400, '微信支付回调交易内容不合法');
        }
        $cfgMchid = trim((string) ($cfg['mchid'] ?? ''));
        $cfgAppid = trim((string) ($cfg['appid'] ?? ''));
        if ($cfgMchid === '') {
            throw new HttpException(503, '微信支付商户号未配置，拒绝回调');
        }
        if ((string) ($transaction['mchid'] ?? '') !== $cfgMchid) {
            throw new HttpException(400, '微信支付回调商户号不匹配');
        }
        if ($cfgAppid === '') {
            throw new HttpException(503, '微信支付 AppID 未配置，拒绝回调');
        }
        if ((string) ($transaction['appid'] ?? '') !== $cfgAppid) {
            throw new HttpException(400, '微信支付回调 AppID 不匹配');
        }
        /** @var array<string,mixed> $transaction */
        return $transaction;
    }

    public static function extractNotifyCodeUrl(array $tx): string
    {
        $payload = self::decodePayload($tx);
        return trim((string) ($payload['wechat_code_url'] ?? ''));
    }

    /** @return array<string,mixed> */
    public static function decodePayload(array $tx): array
    {
        $raw = (string) ($tx['payload_json'] ?? '');
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function description(array $tx): string
    {
        $biz = (string) ($tx['biz_type'] ?? 'order');
        $label = match ($biz) {
            'storage_plan' => '云叙台存储扩容套餐',
            'ai_order' => '云叙台 AI 记忆整理服务',
            'service_request' => '云叙台人工整理服务',
            default => '云叙台订单',
        };
        return mb_substr($label . ' ' . (string) ($tx['trade_no'] ?? ''), 0, 120);
    }

    /** @param array<string,mixed> $cfg */
    public static function loadPlatformPublicKey(array $cfg): \OpenSSLAsymmetricKey|null
    {
        $pubPath = trim((string) ($cfg['platform_public_key_path'] ?? ''));
        if ($pubPath !== '' && is_readable($pubPath)) {
            $pem = file_get_contents($pubPath);
            $key = is_string($pem) ? openssl_pkey_get_public($pem) : false;
            if ($key !== false) {
                return $key;
            }
        }
        $certPath = trim((string) ($cfg['platform_cert_path'] ?? ''));
        if ($certPath !== '' && is_readable($certPath)) {
            $certPem = file_get_contents($certPath);
            if (is_string($certPem)) {
                $cert = @openssl_x509_read($certPem);
                if ($cert !== false) {
                    $key = openssl_pkey_get_public($cert);
                    if ($key !== false) {
                        return $key;
                    }
                }
                // 兼容直接存放 PEM 公钥的路径
                $key = openssl_pkey_get_public($certPem);
                if ($key !== false) {
                    return $key;
                }
            }
        }
        return null;
    }
}
