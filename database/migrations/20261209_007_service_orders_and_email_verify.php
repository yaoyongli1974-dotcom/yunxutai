<?php
declare(strict_types=1);

/**
 * 专项服务书面报价/样稿进度字段与账号邮箱验证令牌表。
 */
return [
    'version' => '20261209_007',
    'name' => 'service_orders_and_email_verify',
    'sql' => [
        'ALTER TABLE service_requests ADD COLUMN quoted_price_cents INT UNSIGNED DEFAULT NULL',
        'ALTER TABLE service_requests ADD COLUMN quote_note VARCHAR(500) DEFAULT NULL',
        "ALTER TABLE service_requests ADD COLUMN delivery_stage VARCHAR(32) NOT NULL DEFAULT 'submitted'",
        'ALTER TABLE service_requests ADD COLUMN sample_note VARCHAR(500) DEFAULT NULL',
        'ALTER TABLE service_requests ADD COLUMN customer_confirmed_at DATETIME DEFAULT NULL',
        'CREATE TABLE IF NOT EXISTS email_verifications (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            email VARCHAR(190) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            verified_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_email_verifications_hash (token_hash),
            KEY idx_email_verifications_user (user_id, created_at),
            CONSTRAINT fk_email_verifications_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
