<?php
declare(strict_types=1);

/** Web 单任务领取子进程：输出 claimOneById 领取到的任务 id（未领取输出 0）。 */
define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

$workflowId = (int) ($argv[1] ?? 0);
$workerId = (string) ($argv[2] ?? 'web-child');
$claim = \App\Services\AiWorkflowService::claimOneById($workflowId, $workerId);
echo json_encode(['id' => $claim === null ? 0 : (int) $claim['id']]), PHP_EOL;
