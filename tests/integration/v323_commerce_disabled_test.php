<?php
declare(strict_types=1);

use App\Services\PaymentGatewayService;

test('v3.2.3 生产关闭商业化入口时启动不失败且付费入口显式不可用', static function (): void {
    $origCommerce = getenv('COMMERCE_ENABLED');
    $origEnv = getenv('APP_ENV');
    $origDriver = getenv('PAYMENT_DRIVER');
    $origDebug = getenv('APP_DEBUG');
    $loadConfig = static function (): array {
        return require BASE_PATH . '/config/config.php';
    };
    try {
        putenv('APP_ENV=production');
        putenv('APP_DEBUG=false');
        putenv('PAYMENT_DRIVER=demo');
        putenv('COMMERCE_ENABLED=false');
        $cfg = $loadConfig();
        $GLOBALS['config'] = $cfg;
        check((bool) config('payment.commerce_enabled') === false, 'COMMERCE_ENABLED=false 应写入配置');
        check((string) config('payment.driver') === 'demo', '驱动配置仍可读取 demo，但入口禁用');
        $threw = false;
        try {
            PaymentGatewayService::createTransaction(['id' => 1], 'storage_plan', 0, 100, 'demo');
        } catch (\App\Core\HttpException $e) {
            $threw = $e->getStatusCode() === 503;
        }
        check($threw, '商业化关闭时应拒绝创建交易并返回 503');
    } finally {
        $origCommerce === false ? putenv('COMMERCE_ENABLED') : putenv('COMMERCE_ENABLED=' . $origCommerce);
        $origEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $origEnv);
        $origDriver === false ? putenv('PAYMENT_DRIVER') : putenv('PAYMENT_DRIVER=' . $origDriver);
        $origDebug === false ? putenv('APP_DEBUG') : putenv('APP_DEBUG=' . $origDebug);
        $GLOBALS['config'] = $loadConfig();
    }
});

test('v3.2.3 生产开启商业化时仍禁止 demo 支付启动', static function (): void {
    $origCommerce = getenv('COMMERCE_ENABLED');
    $origEnv = getenv('APP_ENV');
    $origDriver = getenv('PAYMENT_DRIVER');
    $origDebug = getenv('APP_DEBUG');
    $loadConfig = static function (): array {
        return require BASE_PATH . '/config/config.php';
    };
    try {
        putenv('APP_ENV=production');
        putenv('APP_DEBUG=false');
        putenv('PAYMENT_DRIVER=demo');
        putenv('COMMERCE_ENABLED=true');
        $threw = false;
        try {
            $loadConfig();
        } catch (RuntimeException $e) {
            $threw = str_contains($e->getMessage(), '未接入真实支付渠道');
        }
        check($threw, '生产开启商业化仍须阻止 demo 支付');
    } finally {
        $origCommerce === false ? putenv('COMMERCE_ENABLED') : putenv('COMMERCE_ENABLED=' . $origCommerce);
        $origEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $origEnv);
        $origDriver === false ? putenv('PAYMENT_DRIVER') : putenv('PAYMENT_DRIVER=' . $origDriver);
        $origDebug === false ? putenv('APP_DEBUG') : putenv('APP_DEBUG=' . $origDebug);
    }
});
