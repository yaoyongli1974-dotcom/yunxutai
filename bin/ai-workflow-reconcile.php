#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.3 只读一致性核对：工作流最终状态 / 步骤状态 / 步骤历史 / 工作流状态历史。
 * 用法：php bin/ai-workflow-reconcile.php [workflowId]
 * 退出码：0 = 无异常；1 = 发现不一致。不修改任何数据。
 */
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\AiWorkflowService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$argv = $argv ?? [];
$workflowId = isset($argv[1]) && ctype_digit((string) $argv[1]) ? (int) $argv[1] : null;
$result = AiWorkflowService::reconcileWorkflowStatus($workflowId);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
printf("checked=%d issues=%d\n", $result['checked'], count($result['issues']));
exit($result['issues'] === [] ? 0 : 1);
