<?php
declare(strict_types=1);

/**
 * v2.3.0 迁移（一）：传家宝器物馆、时间胶囊（未来寄语信）与沉浸式数字展馆章节/口令分享。
 */
return [
    'version' => '20261209_008',
    'name' => 'v230_heirlooms_capsules_exhibitions',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS family_heirlooms (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id BIGINT UNSIGNED NOT NULL,
            archive_id BIGINT UNSIGNED DEFAULT NULL,
            name VARCHAR(180) NOT NULL,
            era_label VARCHAR(80) DEFAULT NULL,
            material VARCHAR(100) DEFAULT NULL,
            dimensions VARCHAR(100) DEFAULT NULL,
            current_custodian VARCHAR(120) DEFAULT NULL,
            provenance TEXT NULL,
            story TEXT NULL,
            privacy ENUM(\'private\',\'family\',\'public\') NOT NULL DEFAULT \'family\',
            status ENUM(\'active\',\'archived\') NOT NULL DEFAULT \'active\',
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_heirlooms_family (family_id, status, id),
            CONSTRAINT fk_heirlooms_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE,
            CONSTRAINT fk_heirlooms_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS time_capsules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id BIGINT UNSIGNED NOT NULL,
            memorial_id BIGINT UNSIGNED DEFAULT NULL,
            sender_user_id BIGINT UNSIGNED NOT NULL,
            sender_name VARCHAR(80) NOT NULL,
            recipient_label VARCHAR(120) NOT NULL,
            title VARCHAR(180) NOT NULL,
            content TEXT NOT NULL,
            unlock_at DATETIME NOT NULL,
            unlock_lunar_label VARCHAR(60) DEFAULT NULL,
            status ENUM(\'sealed\',\'unlocked\',\'revoked\') NOT NULL DEFAULT \'sealed\',
            unlocked_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_capsules_family_unlock (family_id, status, unlock_at),
            CONSTRAINT fk_capsules_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE,
            CONSTRAINT fk_capsules_sender FOREIGN KEY (sender_user_id) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'ALTER TABLE exhibitions ADD COLUMN share_token_hash CHAR(64) DEFAULT NULL',
        'ALTER TABLE exhibitions ADD COLUMN access_passcode_hash VARCHAR(255) DEFAULT NULL',
        'ALTER TABLE exhibitions ADD COLUMN chapters_json MEDIUMTEXT NULL',
        'ALTER TABLE exhibitions ADD COLUMN narration_note TEXT NULL',
        'ALTER TABLE exhibitions ADD UNIQUE KEY uq_exhibitions_share_token (share_token_hash)',
    ],
];
