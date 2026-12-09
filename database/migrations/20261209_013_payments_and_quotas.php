<?php
declare(strict_types=1);

/**
 * v2.4.0 迁移（四）：在线支付交易流水与个人/家族存储空间配额套餐。
 */
return [
    'version' => '20261209_013',
    'name' => 'payments_and_quotas',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS payment_transactions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            trade_no VARCHAR(64) NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            family_id BIGINT UNSIGNED DEFAULT NULL,
            memorial_id BIGINT UNSIGNED DEFAULT NULL,
            biz_type ENUM(\'ai_order\',\'storage_plan\',\'service_request\') NOT NULL,
            biz_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            provider ENUM(\'demo\',\'wechat\',\'alipay\') NOT NULL DEFAULT \'demo\',
            amount_cents INT UNSIGNED NOT NULL DEFAULT 0,
            currency VARCHAR(8) NOT NULL DEFAULT \'CNY\',
            status ENUM(\'pending\',\'paid\',\'failed\',\'refunded\',\'closed\') NOT NULL DEFAULT \'pending\',
            provider_trade_no VARCHAR(128) DEFAULT NULL,
            pay_url VARCHAR(500) DEFAULT NULL,
            payload_json MEDIUMTEXT NULL,
            paid_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_payment_trade_no (trade_no),
            KEY idx_payment_user (user_id, status, id),
            KEY idx_payment_biz (biz_type, biz_id, status),
            CONSTRAINT fk_payment_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS storage_quotas (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            owner_type ENUM(\'user\',\'family\') NOT NULL,
            owner_id BIGINT UNSIGNED NOT NULL,
            plan_slug VARCHAR(32) NOT NULL DEFAULT \'free\',
            quota_bytes BIGINT UNSIGNED NOT NULL,
            used_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_quota_owner (owner_type, owner_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
