<?php
declare(strict_types=1);

namespace App\Services\Alert;

/**
 * 告警闭环：规则判断 → 去重 → 发送 → 结果记录 → 失败重试 → 恢复通知。
 * 仅处理白名单字段，不把原始指标（可能含敏感内容）传给通道或日志。
 */
final class AlertDispatcher
{
    /** @return array<string,array{rule:string,level:string,value:float|int,threshold:float|int,message:string,dedup_key:string}> */
    public static function evaluate(array $collected, array $state): array
    {
        $m = $collected['metrics'] ?? [];
        $s = $collected['system'] ?? [];
        $sec = $collected['security'] ?? [];
        $th = (array) config('monitoring.thresholds', []);
        $num = static fn (string $key, float|int $default = 0): float|int => isset($m[$key]) && is_numeric($m[$key]) ? $m[$key] : $default;

        $firing = [];
        $add = static function (string $name, string $level, float|int $value, float|int $threshold, string $message) use (&$firing): void {
            $firing[self::key($name)] = [
                'rule' => $name, 'level' => $level, 'value' => $value,
                'threshold' => $threshold, 'message' => $message,
                'dedup_key' => self::key($name),
            ];
        };

        $queue = $num('ai_workflow_queue_depth');
        if ($queue > (float) ($th['queue_depth'] ?? 100)) {
            $add('ai_queue_backlog', 'P2', $queue, (float) ($th['queue_depth'] ?? 100), 'AI 队列持续积压');
        }
        $stale = $num('ai_worker_stale_heartbeat_total');
        if ($stale > 0) {
            $add('worker_heartbeat_stale', 'P1', $stale, 0, 'Worker 心跳异常');
        }
        $lease = isset($m['ai_workflow_lease_expired_now']) ? $num('ai_workflow_lease_expired_now') : $num('ai_workflow_lease_expired_total');
        if ($lease > 0) {
            $add('lease_expired', 'P1', $lease, 0, '租约过期未回收');
        }
        $done = $num('ai_workflow_completed_total');
        $failed = $num('ai_workflow_failed_total');
        $denominator = $done + $failed;
        $rate = $denominator > 0 ? $failed / $denominator : 0;
        if ($denominator > 0 && $rate > (float) ($th['failure_rate'] ?? 0.10)) {
            $add('ai_failure_rate', 'P1', round($rate, 4), (float) ($th['failure_rate'] ?? 0.10), 'AI 任务失败率超阈值');
        }
        $consecutive = (int) ($state['provider_consecutive'] ?? 0);
        if ($consecutive >= (int) ($th['provider_consecutive_failures'] ?? 5)) {
            $add('provider_consecutive_failures', 'P1', $consecutive, (int) ($th['provider_consecutive_failures'] ?? 5), 'Provider 连续失败');
        }
        // v2.1.4：Provider 超时率（避免只统计失败率而漏掉大量超时）。
        $timeoutThreshold = (float) ($th['provider_timeout_rate'] ?? 0.05);
        if ($denominator > 0) {
            $timeoutRate = round($num('ai_workflow_timeout_total') / $denominator, 4);
            if ($timeoutRate > $timeoutThreshold) {
                $add('provider_timeout_rate', 'P1', $timeoutRate, $timeoutThreshold, 'AI 任务超时率超阈值');
            }
        }
        // v2.1.4：processing 步骤长期不结束。
        $stalled = $num('ai_workflow_oldest_processing_seconds');
        $stalledThreshold = (int) ($th['processing_stalled_seconds'] ?? 900);
        if ($stalled > $stalledThreshold) {
            $add('processing_stalled', 'P1', $stalled, $stalledThreshold, 'processing 步骤长时间未结束');
        }
        // v2.1.4：数据库死锁计数（由 monitor-snapshot 采集 InnoDB 状态变量）。
        $deadlocks = $num('ai_workflow_deadlock_total');
        $deadlockThreshold = (int) ($th['deadlock_total'] ?? 0);
        if ($deadlocks > $deadlockThreshold) {
            $add('database_deadlock', 'P1', $deadlocks, $deadlockThreshold, '数据库死锁计数超过阈值');
        }
        // v2.1.5：数据库连接失败必须作为 P0 立即通知。
        $dbUp = $s['db_up'] ?? null;
        if (is_numeric($dbUp) && (int) $dbUp === 0) {
            $add('database_connection_failure', 'P0', 0, 1, '数据库连接失败');
        }
        $disk = $s['disk_free_percent'] ?? null;
        if (is_numeric($disk) && (float) $disk < (float) ($th['disk_free_percent'] ?? 10)) {
            $add('disk_low', 'P1', (float) $disk, (float) ($th['disk_free_percent'] ?? 10), '磁盘空间不足');
        }
        $age = $s['last_backup_age_hours'] ?? null;
        if (is_numeric($age) && (float) $age > (float) ($th['backup_stale_hours'] ?? 26)) {
            $add('backup_stale', 'P1', (float) $age, (float) ($th['backup_stale_hours'] ?? 26), '最近备份时间过旧');
        }
        $consistency = (int) ($sec['workflow_consistency_anomalies'] ?? 0);
        $consistencyThreshold = (int) ($th['consistency_anomalies'] ?? 0);
        if ($consistency > $consistencyThreshold) {
            $add('workflow_consistency', 'P1', $consistency, $consistencyThreshold, '工作流一致性异常');
        }
        $accounting = (int) ($sec['accounting_anomalies'] ?? 0);
        $accountingThreshold = (int) ($th['accounting_anomalies'] ?? 0);
        if ($accounting > $accountingThreshold) {
            $add('accounting_reconciliation', 'P0', $accounting, $accountingThreshold, '账务对账异常');
        }
        if (($state['restore_drill']['status'] ?? null) === 'FAIL') {
            $add('restore_drill_failed', 'P0', 1, 0, '恢复演练失败');
        }
        // v3.2.0 Phase 2.1：对象存储结构化事件聚合指标（由 StorageOperationLog 采集）。
        $storageFailures = (int) $num('cos_operation_failures');
        $storageFailureThreshold = (int) ($th['storage_failure_threshold'] ?? 5);
        if ($storageFailures > $storageFailureThreshold) {
            $add('storage_operation_failure', 'P1', $storageFailures, $storageFailureThreshold, '对象存储操作失败次数超阈值');
        }
        $storageAuth = (int) $num('cos_auth_failures');
        if ($storageAuth > 0) {
            $add('storage_auth_failure', 'P1', $storageAuth, 0, '对象存储鉴权失败');
        }
        $storageChecksum = (int) $num('cos_checksum_mismatch');
        if ($storageChecksum > 0) {
            $add('storage_checksum_mismatch', 'P0', $storageChecksum, 0, '对象存储 SHA-256 校验不一致');
        }
        $retryExhausted = (int) $num('cos_retry_exhausted');
        $retryThreshold = (int) ($th['storage_retry_exhausted_threshold'] ?? 3);
        if ($retryExhausted > $retryThreshold) {
            $add('storage_retry_exhausted', 'P1', $retryExhausted, $retryThreshold, '对象存储重试耗尽');
        }
        $mpStale = (int) $num('cos_multipart_stale');
        if ($mpStale > 0) {
            $add('storage_multipart_stale', 'P2', $mpStale, 0, '存在过期未清理的 Multipart 上传');
        }
        $migStalled = (int) $num('cos_migration_stalled');
        if ($migStalled > 0) {
            $add('storage_migration_stalled', 'P1', $migStalled, 0, '对象存储迁移任务长期卡住');
        }
        $orphanObjects = (int) $num('cos_orphan_objects');
        if ($orphanObjects > 0) {
            $add('storage_orphan_objects', 'P1', $orphanObjects, 0, '发现孤儿对象或元数据不一致');
        }
        return $firing;
    }

    public static function key(string $name): string
    {
        return substr(hash('sha256', $name), 0, 16);
    }

    /**
     * 执行一轮完整闭环。
     *
     * v2.1.6：默认使用数据库状态机 + Outbox（原子读改写、行锁、version 乐观并发）。
     * 仅当调用方显式携带旧版 --state 状态文件时走文件兼容路径，保证 v2.1.3~v2.1.5
     * 的运维脚本与既有测试继续可用；文件模式不得用于生产多进程部署。
     *
     * @return array<string,mixed>
     */
    public static function run(array $collected, ?AlertChannelInterface $channel = null, bool $useDatabase = true): array
    {
        return $useDatabase ? self::runWithDatabase($collected, $channel) : self::runWithFileState($collected, $channel);
    }

    /** @return array<string,mixed> */
    private static function runWithDatabase(array $collected, ?AlertChannelInterface $channel = null): array
    {
        $channel ??= self::makeChannel();
        $now = time();
        $transition = AlertStateStore::evaluateAndTransition($collected, [self::class, 'evaluate'], $now);
        $results = AlertStateStore::deliver($channel, $now);
        foreach ($results as $result) {
            self::appendLog(
                is_array($result['event'] ?? null) ? $result['event'] : [],
                [
                    'ok' => (bool) ($result['sent'] ?? false),
                    'attempts' => (int) ($result['attempts'] ?? 0),
                    'error' => (string) ($result['error'] ?? ''),
                ]
            );
        }
        $backlog = AlertStateStore::backlog();
        return [
            'channel' => $channel->name(),
            'firing_rules' => $transition['firing_rules'],
            'events' => $transition['events'],
            'results' => $results,
            'sent' => count(array_filter($results, static fn (array $r): bool => (bool) ($r['sent'] ?? false))),
            'failed' => count(array_filter($results, static fn (array $r): bool => !($r['sent'] ?? false))),
            'backlog' => $backlog,
        ];
    }

    /** 旧版文件状态路径：仅供显式 --state 的兼容场景使用，不得用于生产多进程。 */
    public static function runWithFileState(array $collected, ?AlertChannelInterface $channel = null): array
    {
        $state = self::loadState();
        $state = self::updateConsecutive($state, $collected);
        $firing = self::evaluate($collected, $state);
        $channel ??= self::makeChannel();
        $now = time();
        $results = [];

        foreach ($firing as $key => $alert) {
            $existing = $state['alerts'][$key] ?? null;
            $minutes = self::durationMinutes((string) $alert['rule']);
            if ($existing !== null && ($existing['status'] ?? '') === 'firing') {
                continue; // 去重：同一告警只发送一次，直到恢复
            }
            $since = is_array($existing) && isset($existing['since']) ? (int) $existing['since'] : $now;
            if (($existing['status'] ?? '') !== 'firing' && $now - $since < $minutes * 60) {
                // 未满足持续时间：记录观察起点，不发送。
                $state['alerts'][$key] = [
                    'status' => 'observing', 'since' => $since, 'level' => $alert['level'],
                    'rule' => (string) $alert['rule'], 'message' => (string) $alert['message'],
                ];
                continue;
            }
            $event = self::sanitize($alert + ['status' => 'firing', 'captured_at' => $collected['captured_at'] ?? date(DATE_ATOM)]);
            $sent = self::sendWithRetry($channel, $event);
            $state['alerts'][$key] = [
                'status' => $sent['ok'] ? 'firing' : 'send_failed',
                'since' => $since, 'level' => $alert['level'], 'last_attempt_at' => $now,
                'rule' => (string) $alert['rule'], 'message' => (string) $alert['message'],
            ];
            $results[] = ['dedup_key' => $key, 'type' => 'firing', 'sent' => $sent['ok'], 'attempts' => $sent['attempts'], 'error' => $sent['error']];
            self::appendLog($event, $sent);
        }

        foreach ($state['alerts'] as $key => $existing) {
            if (($existing['status'] ?? '') !== 'firing' || isset($firing[$key])) {
                continue;
            }
            $event = self::sanitize([
                'rule' => (string) ($existing['rule'] ?? 'unknown'),
                'level' => (string) ($existing['level'] ?? 'P2'),
                'value' => 0, 'threshold' => 0, 'message' => '告警恢复',
                'dedup_key' => $key, 'status' => 'recovered', 'captured_at' => date(DATE_ATOM),
            ]);
            $sent = self::sendWithRetry($channel, $event);
            $state['alerts'][$key] = ['status' => 'recovered', 'since' => time(), 'level' => $existing['level'] ?? 'P2', 'recovered_at' => time()];
            $results[] = ['dedup_key' => $key, 'type' => 'recovered', 'sent' => $sent['ok'], 'attempts' => $sent['attempts'], 'error' => $sent['error']];
            self::appendLog($event, $sent);
        }

        self::saveState($state);
        return [
            'channel' => $channel->name(),
            'firing_rules' => array_values(array_map(static fn (array $a): string => (string) $a['rule'], $firing)),
            'results' => $results,
            'sent' => count(array_filter($results, static fn (array $r): bool => $r['sent'])),
            'failed' => count(array_filter($results, static fn (array $r): bool => !$r['sent'])),
        ];
    }

    /** 运维入口：本地积压（pending/processing/dead），通道不可用时不得显示为已送达。 */
    public static function backlog(): array
    {
        return AlertStateStore::backlog();
    }

    /** 运维入口：手动重投死信事件。 */
    public static function redeliver(string $eventId, string $actor, string $reason): bool
    {
        return AlertStateStore::redeliver($eventId, $actor, $reason);
    }

    /** 运维入口：手动关闭告警并留下审计。 */
    public static function close(string $dedupKey, string $actor, string $reason): bool
    {
        return AlertStateStore::close($dedupKey, $actor, $reason);
    }

    /** @return array{ok:bool,attempts:int,error:string} */
    private static function sendWithRetry(AlertChannelInterface $channel, array $event): array
    {
        $attempts = 0;
        $last = ['ok' => false, 'detail' => '', 'error' => 'not_attempted'];
        $max = max(1, min(10, (int) config('monitoring.max_retries', 3)));
        $delay = 10000; // 10 ms 起步，最大 200 ms，避免告警重试阻塞业务 Worker。
        for ($i = 0; $i < $max; $i++) {
            $attempts++;
            $last = $channel->send($event);
            if ($last['ok']) {
                break;
            }
            if ($i < $max - 1) {
                $hint = isset($last['retry_after_seconds']) ? (int) $last['retry_after_seconds'] : 0;
                $wait = $hint > 0 ? min(2000000, $hint * 1000000) : $delay;
                usleep($wait);
                $delay = min($delay * 2, 200000);
            }
        }
        return ['ok' => $last['ok'], 'attempts' => $attempts, 'error' => self::sanitizeError((string) $last['error'])];
    }

    /** 白名单字段：绝不透传原始指标、口令、令牌或用户内容。 */
    public static function sanitize(array $event): array
    {
        return [
            'dedup_key' => (string) ($event['dedup_key'] ?? ''),
            'rule' => (string) ($event['rule'] ?? ''),
            'level' => (string) ($event['level'] ?? 'P2'),
            'status' => (string) ($event['status'] ?? 'firing'),
            'value' => $event['value'] ?? null,
            'threshold' => $event['threshold'] ?? null,
            'message' => mb_substr((string) ($event['message'] ?? ''), 0, 120),
            'captured_at' => (string) ($event['captured_at'] ?? date(DATE_ATOM)),
        ];
    }

    public static function sanitizeError(string $error): string
    {
        if ($error === '') {
            return '';
        }
        // 只保留已知错误码，防止底层异常文本泄露地址或密钥。
        $allowed = [
            'log_dir_unwritable', 'log_write_failed', 'webhook_url_missing',
            'webhook_url_blocked', 'webhook_response_too_large',
            'curl_init_failed', 'curl_error', 'http_error',
        ];
        return in_array($error, $allowed, true) ? $error : 'channel_error';
    }

    private static function makeChannel(): AlertChannelInterface
    {
        $channel = (string) config('monitoring.channel', 'log');
        if ($channel === 'webhook') {
            return new WebhookChannel((string) config('monitoring.webhook_url', ''), (string) config('monitoring.webhook_secret', ''));
        }
        if ($channel === 'none') {
            return new class implements AlertChannelInterface {
                public function send(array $event): array
                {
                    return ['ok' => false, 'detail' => '', 'error' => 'webhook_url_missing'];
                }

                public function name(): string
                {
                    return 'none';
                }
            };
        }
        return new LogChannel((string) config('monitoring.log_file'));
    }

    public static function durationMinutes(string $rule): int
    {
        $th = (array) config('monitoring.thresholds', []);
        return match ($rule) {
            'ai_queue_backlog' => (int) ($th['queue_depth_minutes'] ?? 5),
            'worker_heartbeat_stale' => (int) ($th['worker_heartbeat_minutes'] ?? 5),
            'lease_expired' => (int) ($th['lease_expired_minutes'] ?? 5),
            'ai_failure_rate' => (int) ($th['failure_rate_minutes'] ?? 10),
            default => 0,
        };
    }

    private static function updateConsecutive(array $state, array $collected): array
    {
        $current = 0;
        foreach (['ai_provider_error_total', 'provider_error_total'] as $key) {
            if (isset($collected['metrics'][$key]) && is_numeric($collected['metrics'][$key])) {
                $current = (int) $collected['metrics'][$key];
                break;
            }
        }
        $previous = (int) ($state['provider_error_last'] ?? 0);
        $state['provider_consecutive'] = $current > $previous ? (int) ($state['provider_consecutive'] ?? 0) + 1 : 0;
        $state['provider_error_last'] = $current;
        return $state;
    }

    private static function loadState(): array
    {
        $path = (string) config('monitoring.state_file');
        if (!is_file($path)) {
            return ['alerts' => [], 'provider_consecutive' => 0, 'provider_error_last' => 0];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return ['alerts' => [], 'provider_consecutive' => 0, 'provider_error_last' => 0];
        }
        $decoded['alerts'] ??= [];
        return $decoded;
    }

    private static function saveState(array $state): void
    {
        $path = (string) config('monitoring.state_file');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        file_put_contents($path, (string) json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    private static function appendLog(array $event, array $sent): void
    {
        $path = (string) config('monitoring.log_file');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $entry = $event + ['delivered' => $sent['ok'], 'attempts' => $sent['attempts'], 'error' => $sent['error']];
        file_put_contents($path, (string) json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
