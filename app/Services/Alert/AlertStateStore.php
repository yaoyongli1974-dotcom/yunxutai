<?php
declare(strict_types=1);

namespace App\Services\Alert;

use App\Core\Db;

/**
 * v2.1.6 专项 C：告警状态的数据库权威存储与 Outbox 投递。
 *
 * 并发模型：
 *  1) 规则评估 + 状态转换 + Outbox 事件写入在同一个数据库事务内完成；
 *     dedup_key 使用 SELECT ... FOR UPDATE 行锁串行化，version 作为乐观并发校验。
 *  2) 网络投递在事务外执行；领取事件用条件 UPDATE（带 version）原子抢占。
 *  3) 投递结果再用一个短事务回写 Outbox 与告警状态，不持有长事务做网络 IO。
 *  4) event_id 唯一约束 + 确定性生成，保证同一状态事件不会被重复投递。
 *  5) 通道全部不可用时事件保持 pending/dead，backlog() 如实暴露积压，不显示为已送达。
 */
final class AlertStateStore
{
    private const ACTIVE_STATUSES = ['FIRING', 'PENDING_DELIVERY', 'DELIVERED'];

    /**
     * 并发写事务的瞬态失败重试：死锁(1213)、锁等待超时(1205)、
     * MariaDB 读后变更(1020)、并发 DDL/锁冲突(3572) 必须重试，不能丢失事件。
     * 重试只包裹数据库短事务，不包裹网络投递。
     */
    private static function withRetry(callable $callback): mixed
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                return $callback();
            } catch (\PDOException $e) {
                $code = (int) ($e->errorInfo[1] ?? 0);
                $sqlState = (string) ($e->errorInfo[0] ?? '');
                $retryable = in_array($code, [1205, 1213, 1020, 3572], true) || $sqlState === '40001';
                if (!$retryable || $attempt >= 30) {
                    throw $e;
                }
                usleep(min(120000, random_int(3000, 20000) * $attempt));
            }
        }
    }

    /** 在一个事务内完成计数游标更新、规则评估、状态转换与 Outbox 写入。 */
    public static function evaluateAndTransition(array $collected, callable $evaluate, int $now): array
    {
        $stamp = date('Y-m-d H:i:s', $now);
        return self::withRetry(static fn (): array => Db::transaction(static function () use ($collected, $evaluate, $now, $stamp): array {
            $current = 0;
            foreach (['ai_provider_error_total', 'provider_error_total'] as $metric) {
                if (isset($collected['metrics'][$metric]) && is_numeric($collected['metrics'][$metric])) {
                    $current = (int) $collected['metrics'][$metric];
                    break;
                }
            }
            $runtime = self::providerCounterLocked($stamp, $current);
            $state = [
                'provider_consecutive' => $runtime['consecutive'],
                'restore_drill' => $runtime['restore_drill'],
            ];
            /** @var array<string,array<string,mixed>> $firing */
            $firing = $evaluate($collected, $state);
            $events = [];

            foreach ($firing as $key => $alert) {
                $events = array_merge($events, self::transitionFiring((string) $key, $alert, $now, $stamp));
            }
            $events = array_merge($events, self::transitionRecoveries(array_keys($firing), $now, $stamp));

            return [
                'firing_rules' => array_values(array_map(
                    static fn (array $a): string => (string) ($a['rule'] ?? ''),
                    $firing
                )),
                'events' => $events,
            ];
        }));
    }

    /** 领取并投递待处理事件；网络调用不占用事务。 */
    public static function deliver(AlertChannelInterface $channel, int $now): array
    {
        $maxAttempts = max(1, min(10, (int) config('monitoring.max_retries', 3)));
        $workerId = bin2hex(random_bytes(8));
        $stamp = date('Y-m-d H:i:s', $now);
        // Worker 崩溃恢复：租约过期的领取自动回到 pending，避免事件永久卡在 processing。
        // 必须包裹在 withRetry 内，防止多进程并发投递/恢复时在 alert_outbox 上遭遇瞬态死锁（1213/1205/1020）。
        self::withRetry(static function () use ($stamp): void {
            Db::query(
                "UPDATE alert_outbox SET status = 'pending', locked_by = NULL, locked_until = NULL
                 WHERE status = 'processing' AND locked_until < ?",
                [$stamp]
            );
        });
        $rows = self::withRetry(static function () use ($stamp): array {
            return Db::fetchAll(
                "SELECT * FROM alert_outbox
                 WHERE status = 'pending' AND next_retry_at <= ?
                 ORDER BY (type = 'firing') DESC, id ASC LIMIT 25",
                [$stamp]
            );
        });
        $results = [];

        foreach ($rows as $row) {
            /** @var array<string,mixed> $row */
            $eventId = (string) ($row['event_id'] ?? '');
            $claimed = self::withRetry(static function () use ($row, $workerId, $now): int {
                return Db::update(
                    'alert_outbox',
                    [
                        'status' => 'processing',
                        'locked_by' => $workerId,
                        'locked_until' => date('Y-m-d H:i:s', $now + 60),
                        'version' => (int) ($row['version'] ?? 0) + 1,
                    ],
                    'id = ? AND status = ? AND version = ?',
                    [(int) ($row['id'] ?? 0), 'pending', (int) ($row['version'] ?? 0)]
                );
            });
            if ($claimed !== 1) {
                continue; // 其他进程已抢占，绝不重复投递。
            }

            $payload = self::decodePayload((string) ($row['payload_json'] ?? ''));
            $sent = $channel->send($payload);
            $ok = $sent['ok'] === true;
            $error = AlertDispatcher::sanitizeError($sent['error']);
            $attempts = (int) ($row['attempts'] ?? 0) + 1;
            $type = (string) ($row['type'] ?? 'firing');

            $key = (string) ($row['dedup_key'] ?? '');
            self::withRetry(static fn () => Db::transaction(static function () use (
                $row, $eventId, $ok, $error, $attempts, $type, $stamp, $now, $maxAttempts, $workerId, $key
            ): void {
                $stateRow = Db::fetch('SELECT version FROM alert_states WHERE dedup_key = ? FOR UPDATE', [$key]);
                $stateVersion = (int) ($stateRow['version'] ?? 0);
                Db::query(
                    "INSERT IGNORE INTO alert_deliveries (event_id, attempt, status, error_code) VALUES (?, ?, ?, ?)",
                    [$eventId, $attempts, $ok ? 'ok' : 'failed', $ok ? null : $error]
                );

                if ($ok) {
                    Db::update(
                        'alert_outbox',
                        [
                            'status' => 'delivered',
                            'delivered_at' => $stamp,
                            'locked_by' => null,
                            'locked_until' => null,
                            'last_error' => null,
                            'version' => (int) ($row['version'] ?? 0) + 2,
                        ],
                        'id = ? AND status = ? AND locked_by = ?',
                        [(int) ($row['id'] ?? 0), 'processing', $workerId]
                    );
                    $target = $type === 'recovered' ? 'RECOVERY_DELIVERED' : 'DELIVERED';
                    Db::update(
                        'alert_states',
                        [
                            'status' => $target,
                            'last_notified_at' => $stamp,
                            'last_error' => null,
                            'version' => $stateVersion + 1,
                        ],
                        'dedup_key = ? AND version = ?',
                        [$key, $stateVersion]
                    );
                    return;
                }

                $exhausted = $attempts >= $maxAttempts;
                $backoff = min(300, 2 ** min($attempts, 8)) + random_int(0, 250);
                Db::update(
                    'alert_outbox',
                    [
                        'status' => $exhausted ? 'dead' : 'pending',
                        'attempts' => $attempts,
                        'next_retry_at' => date('Y-m-d H:i:s', $now + $backoff),
                        'locked_by' => null,
                        'locked_until' => null,
                        'last_error' => $error,
                        'version' => (int) ($row['version'] ?? 0) + 2,
                    ],
                    'id = ? AND status = ? AND locked_by = ?',
                    [(int) ($row['id'] ?? 0), 'processing', $workerId]
                );
                $target = $type === 'recovered'
                    ? 'RECOVERY_PENDING'
                    : ($exhausted ? 'DELIVERY_FAILED' : 'PENDING_DELIVERY');
                Db::update(
                    'alert_states',
                    ['status' => $target, 'last_error' => $error, 'version' => $stateVersion + 1],
                    'dedup_key = ? AND version = ?',
                    [$key, $stateVersion]
                );
            }));

            $results[] = [
                'dedup_key' => (string) ($row['dedup_key'] ?? ''),
                'type' => $type,
                'sent' => $ok,
                'attempts' => $attempts,
                'error' => $error,
                'event' => $payload,
            ];
        }
        return $results;
    }

    /** 本地积压必须如实暴露，通道全不可用时不能显示为已送达。 */
    public static function backlog(): array
    {
        $rows = self::withRetry(static fn (): array => Db::fetchAll(
            "SELECT status, COUNT(*) AS n FROM alert_outbox
             WHERE status IN ('pending','processing','dead') GROUP BY status"
        ));
        $counts = ['pending' => 0, 'processing' => 0, 'dead' => 0];
        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) ($row['n'] ?? 0);
            }
        }
        return $counts;
    }

    /** 运维手动重投死信事件；必须记录操作者与原因。 */
    public static function redeliver(string $eventId, string $actor, string $reason): bool
    {
        return Db::transaction(static function () use ($eventId, $actor, $reason): bool {
            $row = Db::fetch('SELECT * FROM alert_outbox WHERE event_id = ? FOR UPDATE', [$eventId]);
            if ($row === null || !in_array((string) ($row['status'] ?? ''), ['dead', 'failed', 'pending'], true)) {
                return false;
            }
            $updated = Db::update(
                'alert_outbox',
                [
                    'status' => 'pending', 'attempts' => 0,
                    'next_retry_at' => date('Y-m-d H:i:s'),
                    'locked_by' => null, 'locked_until' => null,
                    'last_error' => null, 'version' => (int) ($row['version'] ?? 0) + 1,
                ],
                'event_id = ? AND version = ?',
                [$eventId, (int) ($row['version'] ?? 0)]
            );
            if ($updated === 1) {
                self::audit('redeliver', (string) ($row['dedup_key'] ?? ''), $eventId, $actor, $reason);
            }
            return $updated === 1;
        });
    }

    /** 运维手动关闭告警；同时终止该告警尚未投递的事件。 */
    public static function close(string $dedupKey, string $actor, string $reason): bool
    {
        return Db::transaction(static function () use ($dedupKey, $actor, $reason): bool {
            $state = Db::fetch('SELECT version FROM alert_states WHERE dedup_key = ? FOR UPDATE', [$dedupKey]);
            if ($state === null) {
                return false;
            }
            Db::update(
                'alert_states',
                ['status' => 'CLOSED', 'version' => (int) ($state['version'] ?? 0) + 1],
                'dedup_key = ? AND version = ?',
                [$dedupKey, (int) ($state['version'] ?? 0)]
            );
            Db::query(
                "UPDATE alert_outbox SET status = 'dead', locked_by = NULL, locked_until = NULL, version = version + 1
                 WHERE dedup_key = ? AND status IN ('pending','processing')",
                [$dedupKey]
            );
            self::audit('close', $dedupKey, null, $actor, $reason);
            return true;
        });
    }

    /** @return array{consecutive:int,restore_drill:array<string,mixed>|null} */
    private static function providerCounterLocked(string $stamp, int $currentErrorCount): array
    {
        Db::query(
            "INSERT IGNORE INTO alert_runtime_state (name, value_json, version) VALUES
                ('provider_counter', '{\"consecutive\":0,\"error_last\":0}', 1),
                ('restore_drill', '{}', 1)"
        );
        // 一次锁定读取取回两行，避免事务内对同一表重复读取触发 MariaDB 1020。
        $rows = Db::fetchAll(
            "SELECT name, value_json, version FROM alert_runtime_state
             WHERE name IN ('provider_counter','restore_drill') ORDER BY name FOR UPDATE"
        );
        $locked = [];
        foreach ($rows as $row) {
            $locked[(string) ($row['name'] ?? '')] = $row;
        }
        $row = $locked['provider_counter'] ?? [];
        $value = json_decode((string) ($row['value_json'] ?? '{}'), true);
        $value = is_array($value) ? $value : [];
        $previous = (int) ($value['error_last'] ?? 0);
        $consecutive = $currentErrorCount > $previous ? (int) ($value['consecutive'] ?? 0) + 1 : 0;
        $value['consecutive'] = $consecutive;
        $value['error_last'] = $currentErrorCount;
        Db::update(
            'alert_runtime_state',
            ['value_json' => (string) json_encode($value, JSON_UNESCAPED_UNICODE), 'version' => (int) ($row['version'] ?? 0) + 1],
            'name = ? AND version = ?',
            ['provider_counter', (int) ($row['version'] ?? 0)]
        );
        $restore = json_decode((string) (($locked['restore_drill']['value_json'] ?? '{}')), true);
        return [
            'consecutive' => $consecutive,
            'restore_drill' => is_array($restore) ? $restore : null,
        ];
    }

    public static function setRestoreDrill(string $status): void
    {
        Db::query(
            "INSERT INTO alert_runtime_state (name, value_json, version) VALUES ('restore_drill', ?, 1)
             ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), version = version + 1",
            [(string) json_encode(['status' => $status], JSON_UNESCAPED_UNICODE)]
        );
    }

    /** @param array<string,mixed> $alert */
    private static function transitionFiring(string $key, array $alert, int $now, string $stamp): array
    {
        $rule = (string) ($alert['rule'] ?? '');
        $level = (string) ($alert['level'] ?? 'P2');
        Db::query(
            "INSERT IGNORE INTO alert_states (dedup_key, rule, level, status, observing_since, last_seen_at, version)
             VALUES (?, ?, ?, 'OBSERVING', ?, ?, 1)",
            [$key, $rule, $level, $stamp, $stamp]
        );
        $state = Db::fetch('SELECT * FROM alert_states WHERE dedup_key = ? FOR UPDATE', [$key]);
        if ($state === null) {
            return [];
        }
        $status = (string) ($state['status'] ?? 'OBSERVING');
        if (in_array($status, self::ACTIVE_STATUSES, true)) {
            Db::update('alert_states', ['last_seen_at' => $stamp], 'dedup_key = ?', [$key]);
            return []; // 同一告警只产生一个有效触发事件。
        }
        $since = strtotime((string) ($state['observing_since'] ?? $stamp));
        $since = $since === false ? $now : $since;
        $minutes = AlertDispatcher::durationMinutes($rule);
        if ($now - $since < $minutes * 60) {
            Db::update(
                'alert_states',
                ['status' => 'OBSERVING', 'last_seen_at' => $stamp, 'version' => (int) ($state['version'] ?? 0) + 1],
                'dedup_key = ? AND version = ?',
                [$key, (int) ($state['version'] ?? 0)]
            );
            return [];
        }

        $version = (int) ($state['version'] ?? 0) + 1;
        $eventId = self::eventId($key, 'firing', $stamp, $version);
        $payload = AlertDispatcher::sanitize($alert + [
            'dedup_key' => $key, 'status' => 'firing', 'captured_at' => $stamp,
        ]);
        if (self::insertOutbox($eventId, $key, 'firing', $payload, $stamp) === false) {
            return [];
        }
        Db::update(
            'alert_states',
            [
                'status' => 'FIRING', 'first_fired_at' => $stamp, 'last_seen_at' => $stamp,
                'level' => $level, 'pending_recovery' => 0, 'last_error' => null, 'version' => $version,
            ],
            'dedup_key = ? AND version = ?',
            [$key, (int) ($state['version'] ?? 0)]
        );
        return [['event_id' => $eventId, 'dedup_key' => $key, 'type' => 'firing']];
    }

    /** @param list<string> $firingKeys */
    private static function transitionRecoveries(array $firingKeys, int $now, string $stamp): array
    {
        sort($firingKeys);
        if ($firingKeys === []) {
            $candidates = Db::fetchAll(
                "SELECT dedup_key FROM alert_states
                 WHERE status IN ('FIRING','PENDING_DELIVERY','DELIVERED','DELIVERY_FAILED')
                 ORDER BY dedup_key ASC"
            );
        } else {
            $placeholders = implode(', ', array_fill(0, count($firingKeys), '?'));
            $candidates = Db::fetchAll(
                "SELECT dedup_key FROM alert_states
                 WHERE status IN ('FIRING','PENDING_DELIVERY','DELIVERED','DELIVERY_FAILED')
                   AND dedup_key NOT IN ({$placeholders}) ORDER BY dedup_key ASC",
                $firingKeys
            );
        }
        $events = [];
        foreach ($candidates as $candidate) {
            // 按 dedup_key 升序加锁，所有并发进程锁顺序一致，避免交叉死锁。
            $row = Db::fetch('SELECT * FROM alert_states WHERE dedup_key = ? FOR UPDATE', [(string) ($candidate['dedup_key'] ?? '')]);
            if ($row === null) {
                continue;
            }
            $status = (string) ($row['status'] ?? '');
            $key = (string) ($row['dedup_key'] ?? '');
            if ($status === 'FIRING' || $status === 'PENDING_DELIVERY') {
                // 触发事件尚未完成投递，恢复事件必须等待，不能覆盖未完成任务。
                Db::update('alert_states', ['pending_recovery' => 1], 'dedup_key = ?', [$key]);
                continue;
            }
            if (!in_array($status, ['DELIVERED', 'DELIVERY_FAILED'], true)) {
                // 已被并发进程完成恢复或人工关闭，直接跳过，避免重复写入 alert_outbox 与额外锁竞争。
                continue;
            }
            $version = (int) ($row['version'] ?? 0) + 1;
            $eventId = self::eventId($key, 'recovered', $stamp, $version);
            $payload = AlertDispatcher::sanitize([
                'dedup_key' => $key,
                'rule' => (string) ($row['rule'] ?? 'unknown'),
                'level' => (string) ($row['level'] ?? 'P2'),
                'status' => 'recovered',
                'value' => 0,
                'threshold' => 0,
                'message' => '告警恢复',
                'captured_at' => $stamp,
            ]);
            if (self::insertOutbox($eventId, $key, 'recovered', $payload, $stamp) === false) {
                continue;
            }
            Db::update(
                'alert_states',
                [
                    'status' => 'RECOVERED', 'recovered_at' => $stamp,
                    'pending_recovery' => 0, 'version' => $version,
                ],
                'dedup_key = ? AND version = ?',
                [$key, (int) ($row['version'] ?? 0)]
            );
            $events[] = ['event_id' => $eventId, 'dedup_key' => $key, 'type' => 'recovered'];
        }
        return $events;
    }

    /** @param array<string,mixed> $payload */
    private static function insertOutbox(string $eventId, string $key, string $type, array $payload, string $stamp): bool
    {
        $inserted = Db::query(
            "INSERT IGNORE INTO alert_outbox
                (event_id, dedup_key, type, channel, payload_json, status, attempts, next_retry_at, version)
             VALUES (?, ?, ?, ?, ?, 'pending', 0, ?, 1)",
            [
                $eventId, $key, $type, (string) config('monitoring.channel', 'log'),
                (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $stamp,
            ]
        )->rowCount();
        return $inserted === 1;
    }

    private static function eventId(string $key, string $type, string $stamp, int $version): string
    {
        return substr(hash('sha256', $key . '|' . $type . '|' . $stamp . '|' . $version), 0, 32);
    }

    /** @return array<string,mixed> */
    private static function decodePayload(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function audit(string $action, string $dedupKey, ?string $eventId, string $actor, string $reason): void
    {
        Db::insert('alert_ops_log', [
            'action' => $action,
            'dedup_key' => $dedupKey,
            'event_id' => $eventId,
            'actor' => mb_substr(preg_replace('/[^A-Za-z0-9_\-]/', '', $actor) ?: 'unknown', 0, 128),
            'reason' => mb_substr($reason, 0, 255),
        ]);
    }
}
