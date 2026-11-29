#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.3 只读订单账务对账：检查 ai_orders 状态、支付时间、金额与交付引用的一致性。
 * 用法：php bin/order-reconcile.php
 * 本工具绝不修改账务；差异只输出，需管理员复核。退出码：0 = 无阻断差异；1 = 存在 error 级差异。
 */
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

/** @return list<array{level:string,code:string,detail:string,order_id:?int}> */
function differences(): array
{
    $rows = Db::fetchAll(
        'SELECT id, status, price_cents, payment_ref, task_id, paid_at, created_at FROM ai_orders ORDER BY id'
    );
    $out = [];
    $add = static function (string $level, string $code, string $detail, ?int $orderId) use (&$out): void {
        $out[] = ['level' => $level, 'code' => $code, 'detail' => $detail, 'order_id' => $orderId];
    };
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $status = (string) $row['status'];
        $paidAt = $row['paid_at'];
        $paymentRef = $row['payment_ref'];
        if ($status === 'paid' && $paidAt === null) {
            $add('error', 'paid_without_paid_at', '状态为 paid 但没有支付时间', $id);
        }
        if (in_array($status, ['cancelled', 'rejected'], true) && $paidAt !== null) {
            $add('error', 'terminal_order_has_paid_at', '已取消/拒绝订单仍记录支付时间', $id);
        }
        if ($status === 'paid' && (int) $row['price_cents'] <= 0) {
            $add('error', 'paid_zero_amount', '已支付订单金额为 0', $id);
        }
        if ($paidAt !== null && $row['created_at'] !== null
            && strtotime((string) $paidAt) < strtotime((string) $row['created_at'])) {
            $add('error', 'paid_before_created', '支付时间早于订单创建时间', $id);
        }
        if ($status === 'paid' && $row['task_id'] === null) {
            $add('warning', 'paid_without_delivery', '已支付订单尚无交付任务引用', $id);
        }
        if ($status === 'pending' && $paymentRef !== null
            && strtotime((string) $row['created_at']) < time() - 86400) {
            $add('warning', 'stale_pending_with_payment_ref', 'pending 订单带支付引用且超过 24 小时', $id);
        }
    }
    $duplicates = Db::fetchAll(
        "SELECT payment_ref, COUNT(*) AS n, MIN(id) AS first_id FROM ai_orders
         WHERE payment_ref IS NOT NULL AND payment_ref <> ''
         GROUP BY payment_ref HAVING n > 1"
    );
    foreach ($duplicates as $duplicate) {
        $add('error', 'duplicate_payment_ref', '支付引用重复：' . (string) $duplicate['payment_ref'], isset($duplicate['first_id']) ? (int) $duplicate['first_id'] : null);
    }
    $missingTasks = Db::fetchAll(
        'SELECT o.id FROM ai_orders o LEFT JOIN ai_jobs j ON o.task_id = j.id
         WHERE o.task_id IS NOT NULL AND j.id IS NULL'
    );
    foreach ($missingTasks as $missing) {
        $add('error', 'delivery_task_missing', '订单引用的交付任务不存在', (int) $missing['id']);
    }
    return $out;
}

try {
    $issues = differences();
    $errors = 0;
    $warnings = 0;
    foreach ($issues as $issue) {
        $issue['level'] === 'error' ? $errors++ : $warnings++;
    }
    $report = [
        'checked_at' => date(DATE_ATOM),
        'app_version' => APP_VERSION,
        'orders' => (int) Db::value('SELECT COUNT(*) FROM ai_orders'),
        'errors' => $errors,
        'warnings' => $warnings,
        'differences' => $issues,
    ];
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit($errors > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '对账失败：' . $e->getMessage() . "\n");
    exit(1);
}
