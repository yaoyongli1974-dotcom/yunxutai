<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 C：告警状态机 + Outbox。
 *
 * 旧实现把 loadState → 判断 → 发送 → saveState 放在文件上，非原子且多进程互相覆盖。
 * 本迁移引入数据库持久化状态与 Outbox 事件表：
 *   - alert_states：每个 dedup_key 一行，行锁 + version 乐观并发控制。
 *   - alert_outbox：状态变更与待投递事件在同一事务产生，event_id 唯一防重复投递。
 *   - alert_deliveries：每次真实投递尝试的审计记录。
 *   - alert_runtime_state：Provider 连续失败计数等全局游标。
 *   - alert_ops_log：人工重投/关闭等运维操作审计。
 *
 * 全部 DDL 可重复执行；不删除任何历史数据。
 */
return [
    'version' => '20261129_002',
    'name' => 'alert_outbox_state_machine',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS alert_states (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            dedup_key CHAR(16) NOT NULL,
            rule VARCHAR(80) NOT NULL,
            level VARCHAR(8) NOT NULL DEFAULT \'P2\',
            status VARCHAR(32) NOT NULL DEFAULT \'OBSERVING\',
            observing_since DATETIME DEFAULT NULL,
            first_fired_at DATETIME DEFAULT NULL,
            last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_notified_at DATETIME DEFAULT NULL,
            recovered_at DATETIME DEFAULT NULL,
            last_error VARCHAR(64) DEFAULT NULL,
            pending_recovery TINYINT(1) NOT NULL DEFAULT 0,
            version INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_alert_states_dedup (dedup_key),
            KEY idx_alert_states_status (status, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS alert_outbox (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_id CHAR(32) NOT NULL,
            dedup_key CHAR(16) NOT NULL,
            type VARCHAR(16) NOT NULL DEFAULT \'firing\',
            channel VARCHAR(32) NOT NULL DEFAULT \'log\',
            payload_json TEXT NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT \'pending\',
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            next_retry_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            locked_by VARCHAR(128) DEFAULT NULL,
            locked_until DATETIME DEFAULT NULL,
            last_error VARCHAR(64) DEFAULT NULL,
            delivered_at DATETIME DEFAULT NULL,
            version INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_alert_outbox_event (event_id),
            KEY idx_alert_outbox_pending (status, next_retry_at, id),
            KEY idx_alert_outbox_dedup (dedup_key, type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS alert_deliveries (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_id CHAR(32) NOT NULL,
            attempt INT UNSIGNED NOT NULL DEFAULT 1,
            status VARCHAR(16) NOT NULL,
            error_code VARCHAR(64) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_alert_deliveries_attempt (event_id, attempt),
            KEY idx_alert_deliveries_event (event_id, attempt)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS alert_runtime_state (
            name VARCHAR(64) NOT NULL,
            value_json TEXT NOT NULL,
            version INT UNSIGNED NOT NULL DEFAULT 1,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS alert_ops_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            action VARCHAR(32) NOT NULL,
            dedup_key CHAR(16) DEFAULT NULL,
            event_id CHAR(32) DEFAULT NULL,
            actor VARCHAR(128) NOT NULL DEFAULT \'system\',
            reason VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_alert_ops_log_target (dedup_key, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
