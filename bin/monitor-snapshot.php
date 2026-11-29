#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.3 AI 工作流只读指标快照（供监控采集/告警规则使用）。
 * 用法：php bin/monitor-snapshot.php
 * 退出码恒为 0（采集失败除外）；指标命名与 docs/development/v2.1.3/02_*.md 一致。
 */
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

/** @return array<string,int|float> */
function metrics(): array
{
    $count = static fn (string $sql, array $params = []): int => (int) Db::value($sql, $params);
    $staleAt = date('Y-m-d H:i:s', time() - 180);
    // InnoDB 死锁计数：MySQL 8.4 / MariaDB 11 的变量名可能不同，优先 Innodb_deadlocks。
    $deadlockRow = null;
    foreach (['Innodb_deadlocks', 'Deadlocks'] as $deadlockVariable) {
        try {
            $deadlockRow = Db::fetch("SHOW GLOBAL STATUS LIKE '" . $deadlockVariable . "'");
        } catch (Throwable $e) {
            $deadlockRow = null;
        }
        if ($deadlockRow !== null) {
            break;
        }
    }
    $metrics = [
        'ai_workflow_queue_depth' => $count("SELECT COUNT(*) FROM ai_workflows WHERE status = 'queued' AND run_after <= NOW()"),
        'ai_workflow_scheduled_total' => $count("SELECT COUNT(*) FROM ai_workflows WHERE status = 'queued' AND run_after > NOW()"),
        'ai_workflow_processing_total' => $count("SELECT COUNT(*) FROM ai_workflows WHERE status = 'processing'"),
        'ai_workflow_completed_total' => $count("SELECT COUNT(*) FROM ai_workflows WHERE status = 'completed'"),
        'ai_workflow_failed_total' => $count("SELECT COUNT(*) FROM ai_workflows WHERE status = 'failed'"),
        'ai_workflow_cancelled_total' => $count("SELECT COUNT(*) FROM ai_workflows WHERE status = 'cancelled'"),
        'ai_workflow_timeout_total' => $count("SELECT COUNT(*) FROM ai_workflows WHERE failure_class IN ('workflow_timeout','step_timeout')"),
        'ai_workflow_deadlock_total' => $deadlockRow === null ? 0 : (int) $deadlockRow['Value'],
        'ai_workflow_retry_total' => (int) (Db::value('SELECT COALESCE(SUM(retry_count), 0) FROM ai_workflows') ?? 0),
        'ai_workflow_lease_expired_total' => $count("SELECT COUNT(*) FROM ai_workflows WHERE failure_class = 'lease_expired'"),
        'ai_workflow_lease_expired_now' => $count("SELECT COUNT(*) FROM ai_workflows WHERE status = 'processing' AND lease_until IS NOT NULL AND lease_until < NOW()"),
        'ai_workflow_dead_letter_total' => $count('SELECT COUNT(*) FROM ai_workflows WHERE status = \'failed\' AND retry_count >= max_retries'),
        'ai_workflow_review_wait_total' => $count("SELECT COUNT(*) FROM ai_workflow_steps WHERE status = 'awaiting_review'"),
        'ai_provider_error_total' => $count("SELECT COUNT(*) FROM ai_workflows WHERE failure_class = 'provider_error'"),
        'ai_worker_count' => $count("SELECT COUNT(DISTINCT locked_by) FROM ai_workflows WHERE status = 'processing' AND locked_by IS NOT NULL"),
        'ai_worker_stale_heartbeat_total' => $count(
            "SELECT COUNT(*) FROM ai_workflows WHERE status = 'processing' AND (heartbeat_at IS NULL OR heartbeat_at < ?)",
            [$staleAt]
        ),
        'ai_workflow_oldest_wait_seconds' => (int) (Db::value(
            "SELECT COALESCE(TIMESTAMPDIFF(SECOND, MIN(created_at), NOW()), 0) FROM ai_workflows
             WHERE status = 'queued' AND run_after <= NOW()"
        ) ?? 0),
        'ai_workflow_oldest_processing_seconds' => (int) (Db::value(
            "SELECT COALESCE(TIMESTAMPDIFF(SECOND, MIN(started_at), NOW()), 0) FROM ai_workflows WHERE status = 'processing'"
        ) ?? 0),
        'ai_workflow_success_rate' => 0.0,
    ];
    $total = $metrics['ai_workflow_completed_total'] + $metrics['ai_workflow_failed_total']
        + $metrics['ai_workflow_cancelled_total'] + $metrics['ai_workflow_processing_total'];
    if ($total > 0) {
        $metrics['ai_workflow_success_rate'] = round($metrics['ai_workflow_completed_total'] / $total, 4);
    }
    return $metrics;
}

try {
    $snapshot = ['captured_at' => date(DATE_ATOM), 'metrics' => metrics()];
    echo json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '指标采集失败：' . $e->getMessage() . "\n");
    exit(1);
}
