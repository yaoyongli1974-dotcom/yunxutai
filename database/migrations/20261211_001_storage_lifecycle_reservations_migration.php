<?php
declare(strict_types=1);

/**
 * v2.7.1：存储生命周期、容量预留与迁移任务。
 *
 * 兼容性：只新增表/列，不修改既有字段语义；历史行使用安全默认值。
 * 回滚策略：应用层先回退到 v2.7.0 代码，再执行本文件末尾注释中的 DROP/ALTER 反向语句。
 * MySQL DDL 隐式提交，列新增使用 information_schema 前置判断，保证失败重试可继续。
 */
return [
    'version' => '20261211_001',
    'name' => 'storage_lifecycle_reservations_migration',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS storage_reservations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            reservation_key VARCHAR(120) NOT NULL,
            owner_type ENUM(\'user\',\'family\') NOT NULL,
            owner_id BIGINT UNSIGNED NOT NULL,
            resource_scope VARCHAR(32) NOT NULL DEFAULT \'space\',
            resource_id BIGINT UNSIGNED DEFAULT NULL,
            bytes BIGINT UNSIGNED NOT NULL,
            status ENUM(\'held\',\'committed\',\'released\') NOT NULL DEFAULT \'held\',
            expires_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            committed_at DATETIME DEFAULT NULL,
            released_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_reservation_key (reservation_key),
            KEY idx_reservation_owner (owner_type, owner_id, status),
            KEY idx_reservation_expiry (status, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS archive_deletion_tasks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            resource_type VARCHAR(32) NOT NULL DEFAULT \'archive_file\',
            resource_id BIGINT UNSIGNED NOT NULL,
            owner_type ENUM(\'user\',\'family\') NOT NULL,
            owner_id BIGINT UNSIGNED NOT NULL,
            storage_key VARCHAR(500) NOT NULL,
            object_key VARCHAR(600) DEFAULT NULL,
            deletion_status ENUM(\'pending\',\'deleting\',\'remote_pending\',\'completed\',\'failed\') NOT NULL DEFAULT \'pending\',
            local_status VARCHAR(24) NOT NULL DEFAULT \'pending\',
            remote_status VARCHAR(24) NOT NULL DEFAULT \'pending\',
            retry_count INT UNSIGNED NOT NULL DEFAULT 0,
            last_error_code VARCHAR(64) DEFAULT NULL,
            next_retry_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            completed_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_deletion_resource (resource_type, resource_id),
            KEY idx_deletion_status (deletion_status, next_retry_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS storage_migration_tasks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            migration_id VARCHAR(64) NOT NULL,
            resource_id BIGINT UNSIGNED NOT NULL,
            source_driver VARCHAR(16) NOT NULL DEFAULT \'local\',
            target_driver VARCHAR(16) NOT NULL DEFAULT \'s3\',
            source_key VARCHAR(500) NOT NULL,
            target_key VARCHAR(600) NOT NULL,
            expected_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            expected_checksum CHAR(64) DEFAULT NULL,
            actual_checksum CHAR(64) DEFAULT NULL,
            status ENUM(\'pending\',\'running\',\'completed\',\'failed\',\'skipped\') NOT NULL DEFAULT \'pending\',
            retry_count INT UNSIGNED NOT NULL DEFAULT 0,
            error_code VARCHAR(64) DEFAULT NULL,
            started_at DATETIME DEFAULT NULL,
            completed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_migration_resource (migration_id, resource_id),
            KEY idx_migration_status (migration_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        "SET @ddl_remote_sync = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'archive_files' AND column_name = 'remote_sync_status') = 0, 'ALTER TABLE archive_files ADD COLUMN remote_sync_status VARCHAR(24) NOT NULL DEFAULT ''local_only''', 'DO 0')",
        'PREPARE stmt_remote_sync FROM @ddl_remote_sync',
        'EXECUTE stmt_remote_sync',
        'DEALLOCATE PREPARE stmt_remote_sync',

        "SET @ddl_object_key = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'archive_files' AND column_name = 'object_key') = 0, 'ALTER TABLE archive_files ADD COLUMN object_key VARCHAR(600) DEFAULT NULL', 'DO 0')",
        'PREPARE stmt_object_key FROM @ddl_object_key',
        'EXECUTE stmt_object_key',
        'DEALLOCATE PREPARE stmt_object_key',

        "SET @ddl_deletion_status = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'archive_files' AND column_name = 'deletion_status') = 0, 'ALTER TABLE archive_files ADD COLUMN deletion_status VARCHAR(16) NOT NULL DEFAULT ''active''', 'DO 0')",
        'PREPARE stmt_deletion_status FROM @ddl_deletion_status',
        'EXECUTE stmt_deletion_status',
        'DEALLOCATE PREPARE stmt_deletion_status',

        "SET @ddl_chunk_result = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'chunk_upload_sessions' AND column_name = 'result_id') = 0, 'ALTER TABLE chunk_upload_sessions ADD COLUMN result_id BIGINT UNSIGNED DEFAULT NULL', 'DO 0')",
        'PREPARE stmt_chunk_result FROM @ddl_chunk_result',
        'EXECUTE stmt_chunk_result',
        'DEALLOCATE PREPARE stmt_chunk_result',

        "SET @ddl_chunk_status = IF((SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'chunk_upload_sessions' AND column_name = 'status') NOT LIKE '%completing%', 'ALTER TABLE chunk_upload_sessions MODIFY COLUMN status ENUM(''uploading'',''completing'',''completed'',''aborted'',''expired'') NOT NULL DEFAULT ''uploading''', 'DO 0')",
        'PREPARE stmt_chunk_status FROM @ddl_chunk_status',
        'EXECUTE stmt_chunk_status',
        'DEALLOCATE PREPARE stmt_chunk_status',
    ],
];

/*
 * 回滚（仅在确认无 v2.7.1 写入后执行）：
 *   DROP TABLE IF EXISTS storage_migration_tasks;
 *   DROP TABLE IF EXISTS archive_deletion_tasks;
 *   DROP TABLE IF EXISTS storage_reservations;
 *   ALTER TABLE archive_files DROP COLUMN deletion_status, DROP COLUMN object_key, DROP COLUMN remote_sync_status;
 *   ALTER TABLE chunk_upload_sessions DROP COLUMN result_id,
 *     MODIFY COLUMN status ENUM('uploading','completed','aborted','expired') NOT NULL DEFAULT 'uploading';
 * 若已产生删除任务，必须先让任务 completed，再回滚，避免本地/远端副本与数据库不一致。
 */
