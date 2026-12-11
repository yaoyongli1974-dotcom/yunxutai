<?php
declare(strict_types=1);

/**
 * v2.8：跨后端迁移状态机、探针对象台账与健康状态语义扩展。
 *
 * 兼容性：只新增表/列并放宽枚举范围，不修改既有字段语义；历史行保持默认值。
 * 回滚策略：应用层先回退到 v2.8.0 之前的代码，再执行文件末尾反向语句。
 * MySQL DDL 隐式提交，所有变更均带 information_schema 前置判断，保证失败重试可继续。
 */
return [
    'version' => '20261212_004',
    'name' => 'storage_migration_state_machine',
    'sql' => [
        // 跨后端迁移任务：每个 (资源, 组件, 源后端, 目标后端) 一条，重复执行幂等复用。
        "CREATE TABLE IF NOT EXISTS storage_object_migrations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            task_key VARCHAR(190) NOT NULL,
            batch_id VARCHAR(64) NOT NULL DEFAULT '',
            resource_type ENUM('archive_file','media','probe') NOT NULL DEFAULT 'archive_file',
            resource_id BIGINT UNSIGNED NOT NULL,
            component ENUM('main','original') NOT NULL DEFAULT 'main',
            source_backend_id BIGINT UNSIGNED NOT NULL,
            target_backend_id BIGINT UNSIGNED NOT NULL,
            source_key VARCHAR(600) NOT NULL,
            target_key VARCHAR(600) NOT NULL,
            disk_path VARCHAR(600) NOT NULL DEFAULT '',
            expected_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            expected_sha256 CHAR(64) DEFAULT NULL,
            actual_size BIGINT UNSIGNED DEFAULT NULL,
            actual_sha256 CHAR(64) DEFAULT NULL,
            status ENUM(
                'pending','source_verified','target_uploaded','target_verified',
                'metadata_committed','source_cleanup_pending','completed',
                'retryable_failed','manual_review_required','skipped'
            ) NOT NULL DEFAULT 'pending',
            source_cleanup_status ENUM('not_requested','pending','deleted','not_found','unknown','failed')
                NOT NULL DEFAULT 'not_requested',
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            cleanup_attempts INT UNSIGNED NOT NULL DEFAULT 0,
            error_code VARCHAR(64) DEFAULT NULL,
            detail VARCHAR(500) DEFAULT NULL,
            locked_until DATETIME DEFAULT NULL,
            started_at DATETIME DEFAULT NULL,
            verified_at DATETIME DEFAULT NULL,
            committed_at DATETIME DEFAULT NULL,
            completed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_som_task_key (task_key),
            KEY idx_som_batch (batch_id, status),
            KEY idx_som_resource (resource_type, resource_id, component),
            KEY idx_som_status (status, target_backend_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // 探针对象台账：记录每个探针对象的生命周期，删除失败时进入残留清单。
        "CREATE TABLE IF NOT EXISTS storage_probe_objects (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            backend_id BIGINT UNSIGNED NOT NULL,
            probe_key VARCHAR(255) NOT NULL,
            size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            sha256 CHAR(64) NOT NULL,
            status ENUM('written','verified','deleted','delete_failed','abandoned') NOT NULL DEFAULT 'written',
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            last_error VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            deleted_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_probe_key (probe_key),
            KEY idx_probe_backend (backend_id, status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // 健康状态扩展：degraded / unhealthy / cleanup_pending 与实际读写验证结果对应。
        "SET @ddl_health = IF(
            (SELECT COLUMN_TYPE FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'storage_backends' AND column_name = 'last_health_status')
            NOT LIKE '%degraded%',
            'ALTER TABLE storage_backends MODIFY COLUMN last_health_status ENUM(''unknown'',''healthy'',''degraded'',''unhealthy'',''cleanup_pending'',''failed'') NOT NULL DEFAULT ''unknown''',
            'DO 0'
        )",
        'PREPARE stmt_health FROM @ddl_health',
        'EXECUTE stmt_health',
        'DEALLOCATE PREPARE stmt_health',

        // 健康明细：保留最近一次探针各阶段结果，便于运维定位是写、读还是删除阶段异常。
        "SET @ddl_health_detail = IF((SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'storage_backends' AND column_name = 'last_health_detail') = 0,
            'ALTER TABLE storage_backends ADD COLUMN last_health_detail VARCHAR(1000) DEFAULT NULL AFTER last_error',
            'DO 0')",
        'PREPARE stmt_health_detail FROM @ddl_health_detail',
        'EXECUTE stmt_health_detail',
        'DEALLOCATE PREPARE stmt_health_detail',
    ],
];

/*
 * 回滚（仅在确认无 v2.8 迁移任务运行时执行）：
 *   ALTER TABLE storage_backends DROP COLUMN last_health_detail;
 *   ALTER TABLE storage_backends
 *     MODIFY COLUMN last_health_status ENUM('unknown','healthy','failed') NOT NULL DEFAULT 'unknown';
 *   DROP TABLE IF EXISTS storage_probe_objects;
 *   DROP TABLE IF EXISTS storage_object_migrations;
 * 回滚前必须确认 storage_object_migrations 中没有 metadata_committed/source_cleanup_pending 的任务，
 * 否则源对象与数据库归属可能不一致，应先完成或人工核验。
 */
