<?php
declare(strict_types=1);

/**
 * 亲友免注册记忆征集链接与待审投稿表。
 * 征集令牌仅存 SHA-256 摘要，投稿一律进入待审核池，经馆主/协作者审核后方可入馆。
 */
return [
    'version' => '20261209_003',
    'name' => 'memory_collection',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS memory_collect_links (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            memorial_id BIGINT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            title VARCHAR(160) NOT NULL,
            prompt VARCHAR(500) DEFAULT NULL,
            max_submissions INT UNSIGNED NOT NULL DEFAULT 30,
            submission_count INT UNSIGNED NOT NULL DEFAULT 0,
            allow_photo TINYINT(1) NOT NULL DEFAULT 1,
            status ENUM(\'active\',\'revoked\') NOT NULL DEFAULT \'active\',
            expires_at DATETIME NOT NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_collect_links_token (token_hash),
            KEY idx_collect_links_memorial (memorial_id, status, expires_at),
            CONSTRAINT fk_collect_links_memorial FOREIGN KEY (memorial_id) REFERENCES memorials (id) ON DELETE CASCADE,
            CONSTRAINT fk_collect_links_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS memory_submissions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            memorial_id BIGINT UNSIGNED NOT NULL,
            link_id BIGINT UNSIGNED NOT NULL,
            contributor_name VARCHAR(80) NOT NULL,
            relation VARCHAR(80) DEFAULT NULL,
            title VARCHAR(180) DEFAULT NULL,
            content TEXT NULL,
            media_disk_path VARCHAR(255) DEFAULT NULL,
            media_original_name VARCHAR(200) DEFAULT NULL,
            media_mime VARCHAR(100) DEFAULT NULL,
            media_size_bytes BIGINT UNSIGNED DEFAULT NULL,
            status ENUM(\'pending\',\'approved\',\'rejected\') NOT NULL DEFAULT \'pending\',
            reviewed_by BIGINT UNSIGNED DEFAULT NULL,
            reviewed_at DATETIME DEFAULT NULL,
            review_note VARCHAR(255) DEFAULT NULL,
            published_target_type VARCHAR(32) DEFAULT NULL,
            published_target_id BIGINT UNSIGNED DEFAULT NULL,
            ip_hash CHAR(64) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_memory_submissions_memorial (memorial_id, status, id),
            KEY idx_memory_submissions_link (link_id),
            CONSTRAINT fk_memory_submissions_memorial FOREIGN KEY (memorial_id) REFERENCES memorials (id) ON DELETE CASCADE,
            CONSTRAINT fk_memory_submissions_link FOREIGN KEY (link_id) REFERENCES memory_collect_links (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
