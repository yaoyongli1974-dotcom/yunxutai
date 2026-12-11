<?php
declare(strict_types=1);

/**
 * v2.8：每个存储后端独立 CDN / 公共访问域名。
 *
 * 兼容性：只新增可空列，历史后端 public_cdn_base 为 NULL，继续使用全局配置。
 * 回滚：见文件末尾。
 */
return [
    'version' => '20261212_003',
    'name' => 'storage_backend_cdn_migration',
    'sql' => [
        "SET @ddl_backend_cdn = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'storage_backends' AND column_name = 'public_cdn_base') = 0, 'ALTER TABLE storage_backends ADD COLUMN public_cdn_base VARCHAR(255) DEFAULT NULL AFTER addressing_style', 'DO 0')",
        'PREPARE stmt_backend_cdn FROM @ddl_backend_cdn',
        'EXECUTE stmt_backend_cdn',
        'DEALLOCATE PREPARE stmt_backend_cdn',
    ],
];

/*
 * 回滚：
 *   ALTER TABLE storage_backends DROP COLUMN public_cdn_base;
 */
