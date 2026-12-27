<?php
declare(strict_types=1);

/**
 * v3.2.6 支付履约并发测试子进程。
 *
 * 用法：
 *   php tests/concurrency/payment-fulfillment.php hold-lock <tradeNo> <ms>
 *   php tests/concurrency/payment-fulfillment.php markPaid <tradeNo> <providerTradeNo> <provider> <amount> <currency>
 *
 * 输出一行 JSON，测试进程解析断言。所有操作只针对当前测试数据库。
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Core\HttpException;
use App\Services\PaymentGatewayService;
use App\Services\PaymentIntegrityException;

$mode = (string) ($argv[1] ?? '');

try {
    if ($mode === 'hold-lock') {
        $tradeNo = (string) ($argv[2] ?? '');
        $ms = max(1, (int) ($argv[3] ?? 500));
        if ($tradeNo === '') {
            throw new RuntimeException('missing trade no');
        }
        Db::transaction(static function () use ($tradeNo, $ms): void {
            Db::fetch('SELECT id FROM payment_transactions WHERE trade_no = ? LIMIT 1 FOR UPDATE', [$tradeNo]);
            usleep($ms * 1000);
        });
        echo json_encode(['ok' => true, 'mode' => 'hold-lock'], JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }

    if ($mode === 'markPaid') {
        // 并发测试不触发外部 AI 同步执行，只验证支付履约数据库事务与幂等。
        $GLOBALS['config']['ai']['sync'] = false;

        $tradeNo = (string) ($argv[2] ?? '');
        $providerTradeNo = (string) ($argv[3] ?? '');
        $provider = (string) ($argv[4] ?? '');
        $amountRaw = (string) ($argv[5] ?? '');
        $currency = (string) ($argv[6] ?? '');
        $tx = PaymentGatewayService::markPaid(
            $tradeNo,
            $providerTradeNo,
            ['source' => 'v326_concurrency'],
            $provider !== '' ? $provider : null,
            $amountRaw !== '' ? (int) $amountRaw : null,
            $currency !== '' ? $currency : null
        );
        echo json_encode([
            'ok' => true,
            'status' => (string) ($tx['status'] ?? ''),
            'fulfillment_status' => (string) ($tx['fulfillment_status'] ?? ''),
            'attempts' => (int) ($tx['fulfillment_attempts'] ?? 0),
        ], JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }

    throw new RuntimeException('unknown mode: ' . $mode);
} catch (\Throwable $e) {
    echo json_encode([
        'ok' => false,
        'class' => $e::class,
        'message' => $e->getMessage(),
        'error_code' => $e instanceof PaymentIntegrityException ? $e->errorCode : null,
        'http_status' => $e instanceof HttpException ? $e->getStatusCode() : null,
    ], JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}
