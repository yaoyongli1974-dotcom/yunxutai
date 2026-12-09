<?php
declare(strict_types=1);

/**
 * v2.4.0 迁移（一）：日历订阅令牌、手机号短信验证码、通知多通道偏好与微信订阅消息额度。
 */
return [
    'version' => '20261209_010',
    'name' => 'calendar_sms_notifications',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS calendar_subscriptions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            family_id BIGINT UNSIGNED DEFAULT NULL,
            token_hash CHAR(64) NOT NULL,
            label VARCHAR(120) NOT NULL,
            status ENUM(\'active\',\'revoked\') NOT NULL DEFAULT \'active\',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            revoked_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_calendar_sub_token (token_hash),
            KEY idx_calendar_sub_user (user_id, status),
            CONSTRAINT fk_calendar_sub_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS phone_otp_codes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            phone VARCHAR(32) NOT NULL,
            purpose ENUM(\'login\',\'register\',\'bind\') NOT NULL DEFAULT \'login\',
            code_hash CHAR(64) NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at DATETIME NOT NULL,
            used_at DATETIME DEFAULT NULL,
            ip_address VARCHAR(64) NOT NULL DEFAULT \'\',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_phone_otp_lookup (phone, purpose, used_at, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'ALTER TABLE notification_preferences ADD COLUMN sms TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE notification_preferences ADD COLUMN wechat TINYINT(1) NOT NULL DEFAULT 0',
        "ALTER TABLE notifications MODIFY COLUMN channel ENUM('in_app','email','sms','wechat') NOT NULL DEFAULT 'in_app'",

        'CREATE TABLE IF NOT EXISTS wechat_subscribe_grants (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            openid VARCHAR(128) NOT NULL DEFAULT \'\',
            template_id VARCHAR(128) NOT NULL DEFAULT \'\',
            scene VARCHAR(64) NOT NULL DEFAULT \'anniversary\',
            remaining_quota INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_wx_sub_grant (user_id, template_id, scene),
            CONSTRAINT fk_wx_sub_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
