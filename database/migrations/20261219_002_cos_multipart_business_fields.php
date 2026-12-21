<?php
declare(strict_types=1);

/**
 * v3.2.0 Phase 2.1.2：扩展 COS Multipart 上传任务表，补齐业务归属、安全登记与恢复清理字段。
 *
 * 向后兼容：仅 ADD COLUMN / MODIFY state / ADD INDEX，不删除历史列、不改写历史记录。
 * 历史低层 Multipart 上传任务的 tenant_type 为空；不会被视为业务上传任务，不参与业务接口查询。
 */
return [
    'version' => '20261219_002',
    'name' => 'cos_multipart_business_fields',
    'sql' => [
        "ALTER TABLE storage_multipart_uploads
            ADD COLUMN tenant_type VARCHAR(32) NULL AFTER provider,
            ADD COLUMN tenant_id BIGINT UNSIGNED NULL AFTER tenant_type,
            ADD COLUMN owner_user_id BIGINT UNSIGNED NULL AFTER tenant_id,
            ADD COLUMN initiated_by BIGINT UNSIGNED NULL AFTER owner_user_id,
            ADD COLUMN business_type VARCHAR(64) NULL AFTER initiated_by,
            ADD COLUMN business_id BIGINT UNSIGNED NULL AFTER business_type,
            ADD COLUMN original_name VARCHAR(500) NOT NULL DEFAULT '' AFTER business_id,
            ADD COLUMN mime VARCHAR(160) NOT NULL DEFAULT '' AFTER original_name,
            ADD COLUMN registered_file_id BIGINT UNSIGNED NULL AFTER mime,
            ADD COLUMN reservation_key VARCHAR(190) NULL AFTER registered_file_id,
            ADD COLUMN cleanup_status VARCHAR(32) NOT NULL DEFAULT 'none' AFTER reservation_key,
            ADD COLUMN last_checked_at DATETIME NULL AFTER cleanup_status,
            ADD COLUMN recovery_attempts INT UNSIGNED NOT NULL DEFAULT 0 AFTER last_checked_at,
            ADD COLUMN max_recovery_attempts INT UNSIGNED NOT NULL DEFAULT 3 AFTER recovery_attempts,
            ADD COLUMN business_meta_json MEDIUMTEXT NULL AFTER max_recovery_attempts",
        "ALTER TABLE storage_multipart_uploads
            MODIFY COLUMN state ENUM(
                'INIT','UPLOADING','PARTS_UPLOADED','COMPLETING','VERIFYING','SCANNING','REGISTERING',
                'COMPLETED','FAILED','ABORTING','ABORTED','EXPIRED','RECOVERY_REQUIRED'
            ) NOT NULL DEFAULT 'INIT'",
        "ALTER TABLE storage_multipart_uploads
            ADD KEY idx_smu_tenant (tenant_type, tenant_id, state),
            ADD KEY idx_smu_business (business_type, business_id),
            ADD KEY idx_smu_registered_file (registered_file_id),
            ADD KEY idx_smu_cleanup (cleanup_status, state, expires_at),
            ADD UNIQUE KEY uq_smu_registered_file (registered_file_id)",
    ],
];
