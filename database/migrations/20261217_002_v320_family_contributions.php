<?php
declare(strict_types=1);

/**
 * v3.2.0 阶段 4：家族建设贡献记录（与安全审计 audit_logs 分离）。
 *
 * 回滚（仅在确认无需保留贡献数据时执行）：
 *   DROP TABLE IF EXISTS family_contributions;
 */
return [
    'version' => '20261217_002',
    'name' => 'v320_family_contributions',
    'sql' => [
        "CREATE TABLE IF NOT EXISTS family_contributions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            contribution_type VARCHAR(40) NOT NULL,
            resource_type VARCHAR(40) NOT NULL,
            resource_id BIGINT UNSIGNED DEFAULT NULL,
            review_status ENUM('pending','confirmed','rejected') NOT NULL DEFAULT 'confirmed',
            result_note VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_contribution_user (user_id, created_at),
            KEY idx_contribution_family (family_id, created_at),
            CONSTRAINT fk_contribution_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE,
            CONSTRAINT fk_contribution_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
