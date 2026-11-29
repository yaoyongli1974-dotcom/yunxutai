<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 E：文件资产生命周期。
 *
 * 新增三张表（全部 CREATE TABLE IF NOT EXISTS，不修改/删除历史数据）：
 *   - file_assets：资产状态机、SHA-256、隔离位置与乐观并发版本。
 *   - file_asset_approvals：审批令牌只存 SHA-256 摘要，支持一次性消费与撤销。
 *   - file_asset_events：状态转换、消费/撤销/回滚的不可篡改操作审计。
 *
 * 本迁移不引入任何自动永久删除能力；DELETED 状态不在状态机转换表中开放。
 */
return [
    'version' => '20261130_004',
    'name' => 'file_asset_lifecycle',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS file_assets (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            asset_id CHAR(32) NOT NULL,
            relative_path VARCHAR(512) NOT NULL,
            sha256 CHAR(64) NOT NULL,
            size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            mime_type VARCHAR(128) DEFAULT NULL,
            status VARCHAR(32) NOT NULL DEFAULT \'ACTIVE\',
            resource_type VARCHAR(32) NOT NULL DEFAULT \'unknown\',
            owner_id BIGINT UNSIGNED DEFAULT NULL,
            family_id BIGINT UNSIGNED DEFAULT NULL,
            resource_id BIGINT UNSIGNED DEFAULT NULL,
            quarantine_path VARCHAR(512) DEFAULT NULL,
            version INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_file_assets_asset (asset_id),
            UNIQUE KEY uq_file_assets_path (relative_path),
            KEY idx_file_assets_status (status, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS file_asset_approvals (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            token_hash CHAR(64) NOT NULL,
            file_path VARCHAR(512) NOT NULL,
            sha256 CHAR(64) NOT NULL,
            operation VARCHAR(32) NOT NULL DEFAULT \'quarantine\',
            approver VARCHAR(128) NOT NULL,
            operator VARCHAR(128) DEFAULT NULL,
            reason VARCHAR(255) DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT \'ACTIVE\',
            consumed_at DATETIME DEFAULT NULL,
            consumed_by VARCHAR(128) DEFAULT NULL,
            source VARCHAR(16) NOT NULL DEFAULT \'db\',
            version INT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_file_asset_approvals_token (token_hash),
            KEY idx_file_asset_approvals_status (status, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

        'CREATE TABLE IF NOT EXISTS file_asset_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            asset_id CHAR(32) NOT NULL,
            action VARCHAR(32) NOT NULL,
            from_status VARCHAR(32) DEFAULT NULL,
            to_status VARCHAR(32) DEFAULT NULL,
            actor VARCHAR(128) NOT NULL DEFAULT \'system\',
            reason VARCHAR(255) DEFAULT NULL,
            token_hash CHAR(64) DEFAULT NULL,
            detail_json TEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_file_asset_events_asset (asset_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
