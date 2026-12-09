<?php
declare(strict_types=1);

/**
 * 密码重置令牌表（仅存 SHA-256 摘要，一次性消费，默认 30 分钟过期）。
 */
return [
    'version' => '20261209_001',
    'name' => 'create_password_resets',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS password_resets (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            ip_hash CHAR(64) DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_password_resets_token (token_hash),
            KEY idx_password_resets_user (user_id, used_at, expires_at),
            CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
