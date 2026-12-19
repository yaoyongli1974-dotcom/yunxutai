<?php
declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Core\Db;

/**
 * 只读指标采集：聚合 bin/monitor-snapshot.php 的快照，并补充系统与安全指标。
 * 严禁采集用户口述内容、档案正文、密钥或访问令牌。
 */
final class MetricsCollector
{
    /**
     * @param string|null $snapshotJson 可选：外部注入的快照 JSON（用于可控测试通道），null 时现场采集
     * @return array{captured_at:string,metrics:array<string,float|int>,system:array<string,float|int|bool|string|null>,security:array<string,int>}
     */
    public static function collect(?string $snapshotJson = null): array
    {
        $injected = $snapshotJson !== null;
        if ($snapshotJson === null) {
            $snapshotJson = self::runSnapshot();
        }
        $decoded = json_decode($snapshotJson, true);
        $raw = is_array($decoded['metrics'] ?? null) ? $decoded['metrics'] : [];
        $metrics = [];
        foreach ($raw as $key => $value) {
            if (is_numeric($value)) {
                $metrics[(string) $key] = is_float($value) ? (float) $value : (int) $value;
            }
        }

        // v3.2.0 Phase 2.1：仅现场采集时合并对象存储事件指标；
        // 注入快照（snapshotJson）用于可控测试通道，不合并现场日志，避免污染测试输入。
        if (!$injected) {
            foreach (\App\Services\StorageOperationLog::aggregate() as $k => $v) {
                if (!array_key_exists($k, $metrics)) {
                    $metrics[$k] = $v;
                }
            }
        }

        $dbUp = 1;
        $latency = 0;
        $t = microtime(true);
        try {
            Db::value('SELECT 1');
            $latency = (int) round((microtime(true) - $t) * 1000);
        } catch (\Throwable $e) {
            $dbUp = 0;
        }

        $total = (float) @disk_total_space(dirname(__DIR__, 2));
        $free = (float) @disk_free_space(dirname(__DIR__, 2));
        $freePercent = $total > 0 ? round(($free / $total) * 100, 2) : null;
        $lastBackup = self::lastBackupTimestamp();

        $system = [
            'db_up' => $dbUp,
            'db_latency_ms' => $latency,
            'disk_free_percent' => $freePercent,
            'uploads_writable' => is_writable(dirname(__DIR__, 2) . '/storage/uploads'),
            'backups_writable' => is_writable(dirname(__DIR__, 2) . '/storage/backups'),
            'last_backup_at' => $lastBackup === null ? null : date(DATE_ATOM, $lastBackup),
            'last_backup_age_hours' => $lastBackup === null ? null : round((time() - $lastBackup) / 3600, 2),
        ];
        $security = [
            'login_anomaly_24h' => self::count("SELECT COUNT(*) FROM throttle WHERE throttle_key LIKE 'login:%' AND hits >= 5 AND reset_at > NOW()"),
            'permission_denied_24h' => self::count("SELECT COUNT(*) FROM audit_logs WHERE action IN ('policy.denied','ai.result.review.denied') AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)"),
            'file_integrity_anomalies' => self::count("SELECT COUNT(*) FROM ai_workflow_steps WHERE status = 'processing' AND finished_at IS NOT NULL"),
            'workflow_consistency_anomalies' => self::count(
                "SELECT COUNT(*) FROM ai_workflows w WHERE (w.status = 'completed' AND EXISTS (
                    SELECT 1 FROM ai_workflow_steps s WHERE s.workflow_id = w.id AND s.status IN ('queued','processing','failed')
                 )) OR (w.status = 'cancelled' AND EXISTS (
                    SELECT 1 FROM ai_workflow_steps s WHERE s.workflow_id = w.id AND s.status IN ('queued','processing','awaiting_review','failed')
                 ))"
            ),
            'accounting_anomalies' => self::count(
                "SELECT COUNT(*) FROM ai_orders WHERE status = 'paid' AND (payment_ref IS NULL OR payment_ref = '')"
            ),
        ];
        return [
            'captured_at' => (string) ($decoded['captured_at'] ?? date(DATE_ATOM)),
            'metrics' => $metrics,
            'system' => $system,
            'security' => $security,
        ];
    }

    private static function count(string $sql): int
    {
        try {
            return (int) Db::value($sql);
        } catch (\Throwable $e) {
            return 0; // 表不存在时安全降级为 0，并由 Doctor/迁移检查暴露结构问题
        }
    }

    private static function lastBackupTimestamp(): ?int
    {
        $root = dirname(__DIR__, 2) . '/storage/backups';
        if (!is_dir($root)) {
            return null;
        }
        $latest = null;
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!is_file($dir . '/manifest.json')) {
                continue;
            }
            $mtime = (int) @filemtime($dir . '/manifest.json');
            if ($mtime > 0 && ($latest === null || $mtime > $latest)) {
                $latest = $mtime;
            }
        }
        return $latest;
    }

    private static function runSnapshot(): string
    {
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/monitor-snapshot.php'];
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('无法启动 monitor-snapshot.php');
        }
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException('指标采集失败：' . trim($err));
        }
        return $out;
    }
}
