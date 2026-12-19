<?php
declare(strict_types=1);

/**
 * v3.2.0 Phase 2.1：腾讯云 COS Multipart 上传任务状态表。
 *
 * 仅保存上传任务生命周期与分片清单，不保存文件正文/密钥；未完成任务由清理命令按 expires_at 收敛。
 * 重复执行幂等（CREATE TABLE IF NOT EXISTS）。
 */
return [
    'version' => '20261219_001',
    'name' => 'cos_multipart_uploads',
    'sql' => [
        "CREATE TABLE IF NOT EXISTS storage_multipart_uploads (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            upload_key VARCHAR(190) NOT NULL,
            disk_path VARCHAR(600) NOT NULL DEFAULT '',
            object_key VARCHAR(700) NOT NULL,
            backend_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            provider VARCHAR(32) NOT NULL DEFAULT 'cos',
            upload_id VARCHAR(255) NOT NULL DEFAULT '',
            state ENUM(
                'INIT','UPLOADING','PARTS_UPLOADED','COMPLETING','VERIFYING',
                'COMPLETED','FAILED','ABORTING','ABORTED','EXPIRED'
            ) NOT NULL DEFAULT 'INIT',
            part_size INT UNSIGNED NOT NULL DEFAULT 8388608,
            total_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            parts_json MEDIUMTEXT NULL,
            expected_sha256 CHAR(64) DEFAULT NULL,
            actual_sha256 CHAR(64) DEFAULT NULL,
            conditional_create TINYINT(1) NOT NULL DEFAULT 0,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            error_code VARCHAR(64) DEFAULT NULL,
            detail VARCHAR(500) DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            completed_at DATETIME DEFAULT NULL,
            aborted_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_smu_upload_key (upload_key),
            KEY idx_smu_state_expires (state, expires_at),
            KEY idx_smu_backend (backend_id, state),
            KEY idx_smu_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
