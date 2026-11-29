<?php
declare(strict_types=1);

/**
 * v2.1.2：工作流级状态历史。
 * 步骤级历史已有 ai_workflow_step_transitions；本表补齐工作流自身状态变更，
 * 与业务状态更新在同一事务写入，便于完整还原执行过程与一致性对账。
 */
return [
    'version' => '20261129_001',
    'name' => 'workflow_status_history',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS ai_workflow_status_history (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            workflow_id BIGINT UNSIGNED NOT NULL,
            from_status VARCHAR(32) DEFAULT NULL,
            to_status VARCHAR(32) NOT NULL,
            actor_type VARCHAR(32) NOT NULL DEFAULT \'worker\',
            actor_id BIGINT UNSIGNED DEFAULT NULL,
            worker_id VARCHAR(128) DEFAULT NULL,
            execution_id CHAR(32) DEFAULT NULL,
            error_code VARCHAR(64) DEFAULT NULL,
            note VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_wsh_workflow (workflow_id, id),
            KEY idx_wsh_status (to_status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
