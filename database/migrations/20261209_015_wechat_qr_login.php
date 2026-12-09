<?php
declare(strict_types=1);

/**
 * v2.4.1 迁移：微信扫码登录二维会话状态机表。
 */
return [
    'version' => '20261209_015',
    'name' => 'wechat_qr_login',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS wechat_qr_sessions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            scene_token_hash CHAR(64) NOT NULL,
            purpose ENUM(\'login\',\'bind\') NOT NULL DEFAULT \'login\',
            status ENUM(\'pending\',\'scanned\',\'confirmed\',\'consumed\',\'expired\',\'cancelled\') NOT NULL DEFAULT \'pending\',
            user_id BIGINT UNSIGNED DEFAULT NULL,
            openid VARCHAR(64) DEFAULT NULL,
            next_path VARCHAR(255) NOT NULL DEFAULT \'/dashboard\',
            ip_address VARCHAR(64) NOT NULL DEFAULT \'\',
            expires_at DATETIME NOT NULL,
            confirmed_at DATETIME DEFAULT NULL,
            consumed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_wx_qr_token_hash (scene_token_hash),
            KEY idx_wx_qr_status_exp (status, expires_at),
            CONSTRAINT fk_wx_qr_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
