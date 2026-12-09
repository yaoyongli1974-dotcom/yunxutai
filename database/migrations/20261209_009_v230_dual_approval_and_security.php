<?php
declare(strict_types=1);

/**
 * v2.3.0 迁移（二）：高敏操作双人共审护栏、核验证件防挪用水印与定时脱敏追踪、异地加密备份同步日志。
 */
return [
    'version' => '20261209_009',
    'name' => 'v230_dual_approval_and_security',
    'sql' => [
        'ALTER TABLE families ADD COLUMN dual_approval_enabled TINYINT(1) NOT NULL DEFAULT 0',

        'CREATE TABLE IF NOT EXISTS family_dual_approvals (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id BIGINT UNSIGNED NOT NULL,
            action_type VARCHAR(60) NOT NULL,
            target_type VARCHAR(60) NOT NULL,
            target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            payload_json TEXT NULL,
            requested_by BIGINT UNSIGNED NOT NULL,
            approved_by BIGINT UNSIGNED DEFAULT NULL,
            status ENUM(\'pending\',\'executed\',\'rejected\',\'expired\') NOT NULL DEFAULT \'pending\',
            reason VARCHAR(300) NOT NULL,
            review_note VARCHAR(300) DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            executed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_dual_approvals_family (family_id, status, id),
            CONSTRAINT fk_dual_approvals_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE,
            CONSTRAINT fk_dual_approvals_req FOREIGN KEY (requested_by) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'ALTER TABLE memorial_verifications ADD COLUMN watermarked TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE memorial_verifications ADD COLUMN proof_sha256 CHAR(64) DEFAULT NULL',
        'ALTER TABLE memorial_verifications ADD COLUMN proof_purged_at DATETIME DEFAULT NULL',

        'CREATE TABLE IF NOT EXISTS backup_sync_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            backup_file VARCHAR(255) NOT NULL,
            sha256 CHAR(64) NOT NULL,
            remote_target VARCHAR(255) NOT NULL,
            remote_key VARCHAR(255) NOT NULL,
            encrypted TINYINT(1) NOT NULL DEFAULT 0,
            size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status ENUM(\'synced\',\'failed\',\'dry_run\') NOT NULL DEFAULT \'dry_run\',
            message VARCHAR(500) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_backup_sync_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
