<?php
declare(strict_types=1);

/**
 * v2.8：多存储池（fill-first）。
 *
 * 兼容性：只新增表/列，不修改既有字段语义；历史行 storage_backend_id 为 NULL，
 * 运行时回退到旧 storage.s3.* 配置，不迁移、不重写历史数据。
 * 回滚策略：先停用存储池（删除 active 后端），回退代码后再执行文件末尾反向语句。
 */
return [
    'version' => '20261212_001',
    'name' => 'storage_pool_migration',
    'sql' => [
        "CREATE TABLE IF NOT EXISTS storage_backends (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(80) NOT NULL,
            provider VARCHAR(32) NOT NULL DEFAULT 'custom',
            endpoint VARCHAR(255) NOT NULL,
            bucket VARCHAR(160) NOT NULL,
            region VARCHAR(80) NOT NULL DEFAULT '',
            object_prefix VARCHAR(120) NOT NULL DEFAULT 'media',
            addressing_style ENUM('auto','virtual','path') NOT NULL DEFAULT 'auto',
            access_key_encrypted TEXT NOT NULL,
            secret_key_encrypted TEXT NOT NULL,
            capacity_bytes BIGINT UNSIGNED DEFAULT NULL,
            priority INT NOT NULL DEFAULT 100,
            status ENUM('active','draining','disabled') NOT NULL DEFAULT 'active',
            last_health_status ENUM('unknown','healthy','failed') NOT NULL DEFAULT 'unknown',
            last_error VARCHAR(500) DEFAULT NULL,
            last_checked_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_backend_name (name),
            KEY idx_backend_status_priority (status, priority, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "SET @ddl_af_backend = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'archive_files' AND column_name = 'storage_backend_id') = 0, 'ALTER TABLE archive_files ADD COLUMN storage_backend_id BIGINT UNSIGNED DEFAULT NULL AFTER storage_driver, ADD KEY idx_af_backend (storage_backend_id)', 'DO 0')",
        'PREPARE stmt_af_backend FROM @ddl_af_backend',
        'EXECUTE stmt_af_backend',
        'DEALLOCATE PREPARE stmt_af_backend',

        "SET @ddl_media_backend = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'media' AND column_name = 'storage_backend_id') = 0, 'ALTER TABLE media ADD COLUMN storage_backend_id BIGINT UNSIGNED DEFAULT NULL AFTER storage_driver, ADD KEY idx_media_backend (storage_backend_id)', 'DO 0')",
        'PREPARE stmt_media_backend FROM @ddl_media_backend',
        'EXECUTE stmt_media_backend',
        'DEALLOCATE PREPARE stmt_media_backend',
    ],
];

/*
 * 回滚（先删除所有 storage_backends 行，使运行时不选路）：
 *   ALTER TABLE media DROP COLUMN storage_backend_id;
 *   ALTER TABLE archive_files DROP COLUMN storage_backend_id;
 *   DROP TABLE IF EXISTS storage_backends;
 */
