<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Services\PaymentGatewayService;
use App\Services\WechatPayService;

test('v3.2.4 微信支付 v3 Native 下单载荷与请求签名可验证', static function (): void {
    $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    check($res !== false, '应能生成本地测试 RSA 密钥');
    $privPem = '';
    openssl_pkey_export($res, $privPem);
    $details = openssl_pkey_get_details($res);
    $pubPem = is_array($details) ? (string) ($details['key'] ?? '') : '';
    $privFile = tempnam(sys_get_temp_dir(), 'yxt-wx-priv-');
    check(is_string($privFile), '临时私钥文件创建失败');
    file_put_contents($privFile, $privPem);
    $oldCfg = $GLOBALS['config']['payment']['wechat'] ?? null;
    try {
        $cfg = [
            'appid' => 'wx_test_appid',
            'mchid' => '1900000109',
            'api_v3_key' => str_repeat('k', 32),
            'merchant_serial' => 'SERIAL123',
            'private_key_path' => $privFile,
            'platform_public_key_path' => '',
            'platform_cert_path' => '',
            'platform_serial' => 'PLAT456',
            'notify_url' => 'https://example.test/payments/notify/wechat',
            'api_base' => 'https://api.mch.weixin.qq.com',
            'timeout_seconds' => 15,
        ];
        $GLOBALS['config']['payment']['wechat'] = $cfg;
        $tx = ['trade_no' => 'YXT202612240001', 'biz_type' => 'storage_plan', 'amount_cents' => 6800];
        $payload = WechatPayService::nativeOrderPayload($tx, $cfg);
        check(($payload['out_trade_no'] ?? '') === 'YXT202612240001', 'Native 订单号应正确');
        check(($payload['amount']['total'] ?? 0) === 6800, 'Native 订单金额应为分');
        check(($payload['notify_url'] ?? '') === $cfg['notify_url'], 'Native 回调地址应正确');
        check(str_contains((string) ($payload['description'] ?? ''), '存储扩容套餐'), 'Native 商品描述应可读');

        $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $auth = WechatPayService::buildAuthorization('POST', '/v3/pay/transactions/native', $body, $cfg, 'fixednonce', '1700000000');
        check(str_starts_with($auth, 'WECHATPAY2-SHA256-RSA2048 '), 'Authorization 应使用 WECHATPAY2-SHA256-RSA2048');
        check(str_contains($auth, 'mchid="1900000109"'), 'Authorization 应包含 mchid');
        check(str_contains($auth, 'serial_no="SERIAL123"'), 'Authorization 应包含商户证书序列号');
        preg_match('/signature="([^"]+)"/', $auth, $m);
        $sig = base64_decode((string) ($m[1] ?? ''), true);
        $message = "POST\n/v3/pay/transactions/native\n1700000000\nfixednonce\n" . $body . "\n";
        $pubKey = openssl_pkey_get_public($pubPem);
        check($sig !== false && $pubKey !== false && openssl_verify($message, $sig, $pubKey, OPENSSL_ALGO_SHA256) === 1, '请求签名应可被商户公钥验证');
    } finally {
        if ($oldCfg === null) {
            unset($GLOBALS['config']['payment']['wechat']);
        } else {
            $GLOBALS['config']['payment']['wechat'] = $oldCfg;
        }
        @unlink($privFile);
    }
});

test('v3.2.4 微信支付回调验签与 AES-256-GCM 解密通过且伪造签名被拒', static function (): void {
    $platform = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    check($platform !== false, '应能生成平台测试密钥');
    $platformPriv = '';
    openssl_pkey_export($platform, $platformPriv);
    $details = openssl_pkey_get_details($platform);
    $platformPub = is_array($details) ? (string) ($details['key'] ?? '') : '';
    $pubFile = tempnam(sys_get_temp_dir(), 'yxt-wx-pub-');
    check(is_string($pubFile), '临时公钥文件创建失败');
    file_put_contents($pubFile, $platformPub);
    $oldCfg = $GLOBALS['config']['payment']['wechat'] ?? null;
    try {
        $apiV3Key = str_repeat('v', 32);
        $cfg = [
            'appid' => 'wx_test_appid',
            'mchid' => '1900000109',
            'api_v3_key' => $apiV3Key,
            'merchant_serial' => 'SERIAL123',
            'private_key_path' => '',
            'platform_public_key_path' => $pubFile,
            'platform_cert_path' => '',
            'platform_serial' => 'PLAT456',
            'notify_url' => 'https://example.test/payments/notify/wechat',
            'api_base' => 'https://api.mch.weixin.qq.com',
            'timeout_seconds' => 15,
        ];
        $GLOBALS['config']['payment']['wechat'] = $cfg;

        $transaction = [
            'appid' => 'wx_test_appid',
            'mchid' => '1900000109',
            'out_trade_no' => 'YXT202612240002',
            'transaction_id' => '4200000000202612240000000001',
            'trade_state' => 'SUCCESS',
            'amount' => ['total' => 6800, 'currency' => 'CNY'],
        ];
        $nonce12 = 'abcdefghijkl';
        $tag = '';
        $cipher = openssl_encrypt((string) json_encode($transaction), 'aes-256-gcm', $apiV3Key, OPENSSL_RAW_DATA, $nonce12, $tag, 'transaction');
        check($cipher !== false, '测试回调密文生成失败');
        $body = (string) json_encode([
            'id' => 'notify-id-1',
            'event_type' => 'TRANSACTION.SUCCESS',
            'resource_type' => 'encrypt-resource',
            'resource' => [
                'algorithm' => 'AEAD_AES_256_GCM',
                'ciphertext' => base64_encode($cipher . $tag),
                'nonce' => $nonce12,
                'associated_data' => 'transaction',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = (string) time();
        $nonce = 'notifynonce';
        $signMessage = $ts . "\n" . $nonce . "\n" . $body . "\n";
        $signature = '';
        openssl_sign($signMessage, $signature, $platform, OPENSSL_ALGO_SHA256);
        $headers = [
            'wechatpay-signature' => base64_encode($signature),
            'wechatpay-timestamp' => $ts,
            'wechatpay-nonce' => $nonce,
            'wechatpay-serial' => 'PLAT456',
        ];
        $decoded = WechatPayService::verifyAndDecryptNotify($headers, $body, $cfg);
        check(($decoded['out_trade_no'] ?? '') === 'YXT202612240002', '解密后的商户订单号应正确');
        check(($decoded['trade_state'] ?? '') === 'SUCCESS', '解密后的交易状态应正确');
        check((int) ($decoded['amount']['total'] ?? 0) === 6800, '解密后的金额应正确');

        // 伪造签名必须拒绝
        $bad = $headers;
        $bad['wechatpay-signature'] = base64_encode(str_repeat('x', 32));
        $threw = false;
        try {
            WechatPayService::verifyAndDecryptNotify($bad, $body, $cfg);
        } catch (HttpException $e) {
            $threw = $e->getStatusCode() === 401;
        }
        check($threw, '伪造微信支付回调签名必须返回 401');

        // 商户号不匹配也必须拒绝
        $wrong = $transaction;
        $wrong['mchid'] = '1900000999';
        $tag2 = '';
        $cipher2 = openssl_encrypt((string) json_encode($wrong), 'aes-256-gcm', $apiV3Key, OPENSSL_RAW_DATA, $nonce12, $tag2, 'transaction');
        check($cipher2 !== false, '错误商户号密文生成失败');
        $body2 = (string) json_encode([
            'id' => 'notify-id-2',
            'event_type' => 'TRANSACTION.SUCCESS',
            'resource_type' => 'encrypt-resource',
            'resource' => [
                'algorithm' => 'AEAD_AES_256_GCM',
                'ciphertext' => base64_encode($cipher2 . $tag2),
                'nonce' => $nonce12,
                'associated_data' => 'transaction',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        openssl_sign($ts . "\n" . $nonce . "\n" . $body2 . "\n", $signature, $platform, OPENSSL_ALGO_SHA256);
        $headers2 = [
            'wechatpay-signature' => base64_encode($signature),
            'wechatpay-timestamp' => $ts,
            'wechatpay-nonce' => $nonce,
            'wechatpay-serial' => 'PLAT456',
        ];
        $rejected = false;
        try {
            WechatPayService::verifyAndDecryptNotify($headers2, $body2, $cfg);
        } catch (HttpException $e) {
            $rejected = $e->getStatusCode() === 400;
        }
        check($rejected, '商户号不匹配的微信支付回调必须拒绝');
    } finally {
        if ($oldCfg === null) {
            unset($GLOBALS['config']['payment']['wechat']);
        } else {
            $GLOBALS['config']['payment']['wechat'] = $oldCfg;
        }
        @unlink($pubFile);
    }
});

test('v3.2.4 后台支付接口设置校验、保存与 APIv3 密钥加密存储', static function (): void {
    $cleanup = static function (): void {
        Db::query("DELETE FROM platform_settings WHERE name LIKE 'payment.%'");
        Settings::reset();
    };
    $privFile = tempnam(sys_get_temp_dir(), 'yxt-admin-wx-priv-');
    $pubFile = tempnam(sys_get_temp_dir(), 'yxt-admin-wx-pub-');
    check(is_string($privFile) && is_string($pubFile), '创建临时证书文件失败');
    try {
        login('admin@example.com', 'TestAdmin@123');
        $page = http('GET', '/admin/payment-settings');
        check($page['status'] === 200, '管理员访问支付接口设置应 200');
        check_contains($page['body'], '支付接口设置', '应展示支付接口设置标题');
        check_contains($page['body'], '微信支付 v3 Native', '应展示微信支付 v3 Native 配置区');
        $token = csrf_token('/admin/payment-settings');

        // 开启商业化 + wechat 但缺少必填项 -> 422
        $bad = http('POST', '/admin/payment-settings', [
            '_token' => $token,
            'commerce_enabled' => '1',
            'payment_driver' => 'wechat',
            'wechat_appid' => '',
        ]);
        check($bad['status'] === 422, '微信支付配置不完整时应 422 拒绝开启商业化');
        check_contains($bad['body'], '必须填写 AppID', '错误信息应说明缺少 AppID');

        // 完整配置保存，密钥应加密落库且不回显
        $apiKey = '0123456789abcdef0123456789abcdef';
        $good = http('POST', '/admin/payment-settings', [
            '_token' => $token,
            'commerce_enabled' => '1',
            'payment_driver' => 'wechat',
            'wechat_appid' => 'wx_admin_test',
            'wechat_mchid' => '1900000109',
            'wechat_merchant_serial' => 'SERIAL123',
            'wechat_platform_serial' => 'PLAT456',
            'wechat_api_v3_key' => $apiKey,
            'wechat_private_key_path' => $privFile,
            'wechat_platform_public_key_path' => $pubFile,
            'wechat_platform_cert_path' => '',
            'wechat_notify_url' => 'https://example.test/payments/notify/wechat',
            'wechat_api_base' => 'https://api.mch.weixin.qq.com',
            'wechat_timeout_seconds' => '15',
        ], [], false);
        check(in_array($good['status'], [302, 303], true), '完整微信支付配置保存应重定向，实际 ' . $good['status']);
        $savedRaw = (string) Db::value("SELECT value FROM platform_settings WHERE name = 'payment.wechat.api_v3_key'");
        check(str_starts_with($savedRaw, 'enc:v1:'), 'APIv3 密钥落库必须加密');
        check(!str_contains($savedRaw, $apiKey), '数据库不得保存明文 APIv3 密钥');

        $after = http('GET', '/admin/payment-settings');
        check($after['status'] === 200, '保存后支付设置页应 200');
        check_contains($after['body'], '微信支付配置完整', '保存完整配置后应显示配置完整');
        check(!str_contains($after['body'], $apiKey), '页面不得回显 APIv3 密钥明文');
        check_contains($after['body'], '****cdef', '页面仅可显示密钥末四位掩码');
    } finally {
        $cleanup();
        @unlink($privFile);
        @unlink($pubFile);
        logout();
    }
});

test('v3.2.4 微信支付缺少配置时拒绝下单且生产禁止 demo', static function (): void {
    $oldWechat = $GLOBALS['config']['payment']['wechat'] ?? null;
    $oldEnv = $GLOBALS['config']['app']['env'] ?? null;
    try {
        $GLOBALS['config']['payment']['wechat'] = [
            'appid' => '',
            'mchid' => '',
            'api_v3_key' => '',
            'merchant_serial' => '',
            'private_key_path' => '',
            'platform_public_key_path' => '',
            'platform_cert_path' => '',
            'notify_url' => '',
        ];
        check(!WechatPayService::isConfigured(), '缺少商户配置时应判定未配置');
        $missingThrow = false;
        try {
            $GLOBALS['config']['app']['env'] = 'testing';
            PaymentGatewayService::createTransaction(['id' => 1], 'storage_plan', 0, 100, 'wechat');
        } catch (HttpException $e) {
            $missingThrow = $e->getStatusCode() === 503;
        }
        check($missingThrow, '微信支付配置不完整时创建交易应返回 503');

        $GLOBALS['config']['app']['env'] = 'production';
        $prodDemo = false;
        try {
            PaymentGatewayService::createTransaction(['id' => 1], 'storage_plan', 0, 100, 'demo');
        } catch (HttpException $e) {
            $prodDemo = in_array($e->getStatusCode(), [403, 503], true);
        }
        check($prodDemo, '生产环境禁止通过 demo 创建交易');
    } finally {
        if ($oldWechat === null) {
            unset($GLOBALS['config']['payment']['wechat']);
        } else {
            $GLOBALS['config']['payment']['wechat'] = $oldWechat;
        }
        if ($oldEnv === null) {
            unset($GLOBALS['config']['app']['env']);
        } else {
            $GLOBALS['config']['app']['env'] = $oldEnv;
        }
    }
});
