<?php
declare(strict_types=1);

/**
 * v2.8：迁移任务安全终止。
 *
 * 只新增终止请求时间与 cancelled 终态，不改变既有任务状态语义。
 * 回滚：先确认无 cancelled 任务，再执行文件末尾反向语句。
 */
return [
    'version' => '20261212_005',
    'name' => 'storage_migration_cancel',
    'sql' => [
        "SET @ddl_cancel_at = IF((SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'storage_object_migrations'
                AND column_name = 'cancel_requested_at') = 0,
            'ALTER TABLE storage_object_migrations ADD COLUMN cancel_requested_at DATETIME DEFAULT NULL AFTER locked_until',
            'DO 0')",
        'PREPARE stmt_cancel_at FROM @ddl_cancel_at',
        'EXECUTE stmt_cancel_at',
        'DEALLOCATE PREPARE stmt_cancel_at',

        "SET @ddl_cancel_status = IF((SELECT COLUMN_TYPE FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'storage_object_migrations'
                AND column_name = 'status') NOT LIKE '%cancelled%',
            'ALTER TABLE storage_object_migrations MODIFY COLUMN status ENUM(
                ''pending'',''source_verified'',''target_uploaded'',''target_verified'',
                ''metadata_committed'',''source_cleanup_pending'',''completed'',
                ''retryable_failed'',''manual_review_required'',''skipped'',''cancelled''
             ) NOT NULL DEFAULT ''pending''',
            'DO 0')",
        'PREPARE stmt_cancel_status FROM @ddl_cancel_status',
        'EXECUTE stmt_cancel_status',
        'DEALLOCATE PREPARE stmt_cancel_status',
    ],
];

/*
 * 回滚（仅在确认无 cancelled 任务运行时执行）：
 *   ALTER TABLE storage_object_migrations
 *     MODIFY COLUMN status ENUM(
 *       'pending','source_verified','target_uploaded','target_verified',
 *       'metadata_committed','source_cleanup_pending','completed',
 *       'retryable_failed','manual_review_required','skipped'
 *     ) NOT NULL DEFAULT 'pending';
 *   ALTER TABLE storage_object_migrations DROP COLUMN cancel_requested_at;
 */
