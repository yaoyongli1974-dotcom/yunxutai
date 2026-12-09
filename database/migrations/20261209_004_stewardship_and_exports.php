<?php
declare(strict_types=1);

/**
 * 馆主移交、接任保管人预设与全量离线导出记录表。
 */
return [
    'version' => '20261209_004',
    'name' => 'stewardship_and_exports',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS memorial_stewards (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            memorial_id BIGINT UNSIGNED NOT NULL,
            steward_name VARCHAR(80) NOT NULL,
            steward_email VARCHAR(190) NOT NULL,
            relation VARCHAR(80) DEFAULT NULL,
            inactivity_days INT UNSIGNED NOT NULL DEFAULT 365,
            note VARCHAR(500) DEFAULT NULL,
            updated_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_memorial_stewards_memorial (memorial_id),
            CONSTRAINT fk_memorial_stewards_memorial FOREIGN KEY (memorial_id) REFERENCES memorials (id) ON DELETE CASCADE,
            CONSTRAINT fk_memorial_stewards_actor FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS memorial_ownership_transfers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            memorial_id BIGINT UNSIGNED NOT NULL,
            from_user_id BIGINT UNSIGNED NOT NULL,
            to_user_id BIGINT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            status ENUM(\'pending\',\'accepted\',\'cancelled\') NOT NULL DEFAULT \'pending\',
            expires_at DATETIME NOT NULL,
            accepted_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_ownership_transfers_token (token_hash),
            KEY idx_ownership_transfers_memorial (memorial_id, status, expires_at),
            CONSTRAINT fk_ownership_transfers_memorial FOREIGN KEY (memorial_id) REFERENCES memorials (id) ON DELETE CASCADE,
            CONSTRAINT fk_ownership_transfers_from FOREIGN KEY (from_user_id) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT fk_ownership_transfers_to FOREIGN KEY (to_user_id) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS export_packages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            scope ENUM(\'memorial\',\'family\') NOT NULL,
            target_id BIGINT UNSIGNED NOT NULL,
            requested_by BIGINT UNSIGNED NOT NULL,
            file_name VARCHAR(180) NOT NULL,
            relative_path VARCHAR(255) NOT NULL,
            sha256 CHAR(64) NOT NULL,
            size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_export_packages_target (scope, target_id, id),
            KEY idx_export_packages_user (requested_by, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
