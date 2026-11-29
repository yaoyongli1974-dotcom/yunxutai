<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 B：Provider 请求状态与费用核对记录。
 *
 * 现有 ai_workflows / ai_orders 承担业务幂等和订单账务，本迁移不重建、不改动其结构。
 * 新增两张只追加的审计表：
 *   - ai_provider_requests：每个 Provider 请求独立 request_id，记录结果状态与费用核对状态。
 *   - ai_provider_request_ops：状态变更与人工对账操作审计。
 *
 * 所有 DDL 均为 CREATE TABLE IF NOT EXISTS，可重复执行；不删除历史数据。
 */
return [
    'version' => '20261130_003',
    'name' => 'provider_request_state',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS ai_provider_requests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            request_id CHAR(32) NOT NULL,
            business_key CHAR(64) NOT NULL,
            workflow_id BIGINT UNSIGNED DEFAULT NULL,
            step_id BIGINT UNSIGNED DEFAULT NULL,
            execution_id CHAR(32) DEFAULT NULL,
            provider VARCHAR(40) NOT NULL DEFAULT \'\',
            kind VARCHAR(24) NOT NULL DEFAULT \'text\',
            status VARCHAR(32) NOT NULL DEFAULT \'NOT_SENT\',
            http_status SMALLINT UNSIGNED DEFAULT NULL,
            error_class VARCHAR(64) DEFAULT NULL,
            remote_task_id VARCHAR(190) DEFAULT NULL,
            cost_status VARCHAR(24) NOT NULL DEFAULT \'not_applicable\',
            cost_reference VARCHAR(190) DEFAULT NULL,
            request_at DATETIME DEFAULT NULL,
            response_at DATETIME DEFAULT NULL,
            version INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_ai_provider_request_id (request_id),
            KEY idx_ai_provider_request_business (business_key, status, id),
            KEY idx_ai_provider_request_status (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS ai_provider_request_ops (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            request_id CHAR(32) NOT NULL,
            actor VARCHAR(128) NOT NULL DEFAULT \'system\',
            action VARCHAR(40) NOT NULL,
            from_status VARCHAR(32) DEFAULT NULL,
            to_status VARCHAR(32) DEFAULT NULL,
            reason VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_ai_provider_request_ops (request_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
