<?php
declare(strict_types=1);

/**
 * v2.8：存储池后端容量预留（并发安全）。
 *
 * 兼容性：只给 storage_reservations 增加 backend_id/backend_bytes 两列与索引；
 * 历史预留行 backend_id 为 NULL，不影响读取，按旧口径自然过期。
 * 回滚策略：先停用存储池并等待持有中的预留过期，再执行文件末尾反向语句。
 */
return [
    'version' => '20261212_002',
    'name' => 'storage_backend_reservations_migration',
    'sql' => [
        "SET @ddl_res_backend = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'storage_reservations' AND column_name = 'backend_id') = 0, 'ALTER TABLE storage_reservations ADD COLUMN backend_id BIGINT UNSIGNED DEFAULT NULL AFTER resource_id, ADD COLUMN backend_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER bytes, ADD KEY idx_res_backend (backend_id, status, expires_at)', 'DO 0')",
        'PREPARE stmt_res_backend FROM @ddl_res_backend',
        'EXECUTE stmt_res_backend',
        'DEALLOCATE PREPARE stmt_res_backend',
    ],
];

/*
 * 回滚（先确认没有 status='held' 的存储池预留）：
 *   ALTER TABLE storage_reservations DROP KEY idx_res_backend;
 *   ALTER TABLE storage_reservations DROP COLUMN backend_bytes;
 *   ALTER TABLE storage_reservations DROP COLUMN backend_id;
 */
