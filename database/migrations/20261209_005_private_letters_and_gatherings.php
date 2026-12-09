<?php
declare(strict_types=1);

/**
 * 私密寄语信箱（messages.visibility）与追思会线上签到表。
 */
return [
    'version' => '20261209_005',
    'name' => 'private_letters_and_gatherings',
    'sql' => [
        "ALTER TABLE messages ADD COLUMN visibility ENUM('public','private') NOT NULL DEFAULT 'public'",
        'ALTER TABLE messages ADD KEY idx_messages_memorial_vis (memorial_id, status, visibility, created_at)',
        'CREATE TABLE IF NOT EXISTS memorial_gatherings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            memorial_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(180) NOT NULL,
            description TEXT NULL,
            starts_at DATETIME DEFAULT NULL,
            ends_at DATETIME DEFAULT NULL,
            token_hash CHAR(64) NOT NULL,
            status ENUM(\'active\',\'ended\') NOT NULL DEFAULT \'active\',
            archived_article_id BIGINT UNSIGNED DEFAULT NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_gatherings_token (token_hash),
            KEY idx_gatherings_memorial (memorial_id, status, id),
            CONSTRAINT fk_gatherings_memorial FOREIGN KEY (memorial_id) REFERENCES memorials (id) ON DELETE CASCADE,
            CONSTRAINT fk_gatherings_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS memorial_gathering_entries (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            gathering_id BIGINT UNSIGNED NOT NULL,
            memorial_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED DEFAULT NULL,
            attendee_name VARCHAR(80) NOT NULL,
            relation VARCHAR(80) DEFAULT NULL,
            tribute_type ENUM(\'flower\',\'candle\',\'incense\',\'bow\') NOT NULL DEFAULT \'flower\',
            eulogy TEXT NULL,
            ip_hash CHAR(64) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_gathering_entries (gathering_id, id),
            CONSTRAINT fk_gathering_entries_gathering FOREIGN KEY (gathering_id) REFERENCES memorial_gatherings (id) ON DELETE CASCADE,
            CONSTRAINT fk_gathering_entries_memorial FOREIGN KEY (memorial_id) REFERENCES memorials (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
