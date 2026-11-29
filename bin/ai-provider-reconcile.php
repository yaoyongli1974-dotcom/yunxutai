#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 B：Provider 不确定请求人工对账入口。
 * 用法：php bin/ai-provider-reconcile.php --pending
 *       php bin/ai-provider-reconcile.php --resolve=REQUEST_ID --status=SUCCEEDED|FAILED_FINAL|RETRYABLE
 *           [--remote-task=...] --actor=ops --reason='已通过 Provider 控制台核实'
 *
 * 退出码：0=成功；1=参数/状态错误。不输出任何密钥或用户隐私内容。
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$argv = $argv ?? [];
$options = getopt('', ['pending', 'resolve::', 'status::', 'remote-task::', 'actor::', 'reason::', 'help']);
if (in_array('--help', $argv, true) || isset($options['help'])) {
    fwrite(STDOUT, "用法：php bin/ai-provider-reconcile.php --pending\n");
    fwrite(STDOUT, "      php bin/ai-provider-reconcile.php --resolve=REQUEST_ID --status=SUCCEEDED|FAILED_FINAL|RETRYABLE [--remote-task=...] --actor=ops --reason=...\n");
    exit(0);
}

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\Ai\ProviderRequestRegistry;

try {
    if (isset($options['pending'])) {
        fwrite(STDOUT, (string) json_encode([
            'pending' => ProviderRequestRegistry::pendingReconciliation(100),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
        exit(0);
    }
    $requestId = is_string($options['resolve'] ?? null) ? $options['resolve'] : '';
    $status = is_string($options['status'] ?? null) ? $options['status'] : '';
    $actor = is_string($options['actor'] ?? null) ? $options['actor'] : 'cli';
    $reason = is_string($options['reason'] ?? null) ? $options['reason'] : '';
    $remote = is_string($options['remote-task'] ?? null) ? $options['remote-task'] : null;
    if ($requestId === '' || $status === '') {
        throw new RuntimeException('必须提供 --resolve 与 --status');
    }
    $row = ProviderRequestRegistry::reconcile($requestId, $status, $actor, $reason, $remote);
    fwrite(STDOUT, (string) json_encode([
        'request_id' => $row['request_id'],
        'status' => $row['status'],
        'cost_status' => $row['cost_status'],
        'actor' => $actor,
    ], JSON_UNESCAPED_UNICODE) . "\n");
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '对账失败：' . $e->getMessage() . "\n");
    exit(1);
}
