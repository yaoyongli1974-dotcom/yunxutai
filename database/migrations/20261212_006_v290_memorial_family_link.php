<?php
declare(strict_types=1);

/**
 * v2.9.0 E1-1：纪念馆可选归属家族。
 *
 * 只新增可空 family_id 与外键，历史数据保持 NULL（未归属），语义向后兼容；
 * 家族归档/删除不牵连纪念馆（ON DELETE SET NULL）。
 *
 * 回滚：确认无纪念馆归属后执行文件末尾反向语句。
 */
return [
    'version' => '20261212_006',
    'name' => 'memorial_family_link',
    'sql' => [
        "SET @ddl_memorial_family = IF((SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'memorials'
                AND column_name = 'family_id') = 0,
            'ALTER TABLE memorials ADD COLUMN family_id BIGINT UNSIGNED DEFAULT NULL AFTER deceased_id',
            'DO 0')",
        'PREPARE stmt_memorial_family FROM @ddl_memorial_family',
        'EXECUTE stmt_memorial_family',
        'DEALLOCATE PREPARE stmt_memorial_family',

        "SET @ddl_memorial_family_idx = IF((SELECT COUNT(*) FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = 'memorials'
                AND index_name = 'idx_memorials_family') = 0,
            'ALTER TABLE memorials ADD KEY idx_memorials_family (family_id)',
            'DO 0')",
        'PREPARE stmt_memorial_family_idx FROM @ddl_memorial_family_idx',
        'EXECUTE stmt_memorial_family_idx',
        'DEALLOCATE PREPARE stmt_memorial_family_idx',

        "SET @ddl_memorial_family_fk = IF((SELECT COUNT(*) FROM information_schema.table_constraints
              WHERE table_schema = DATABASE() AND table_name = 'memorials'
                AND constraint_name = 'fk_memorials_family') = 0,
            'ALTER TABLE memorials ADD CONSTRAINT fk_memorials_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE SET NULL',
            'DO 0')",
        'PREPARE stmt_memorial_family_fk FROM @ddl_memorial_family_fk',
        'EXECUTE stmt_memorial_family_fk',
        'DEALLOCATE PREPARE stmt_memorial_family_fk',
    ],
];

/*
 * 回滚（确认无误后执行）：
 *   ALTER TABLE memorials DROP FOREIGN KEY fk_memorials_family;
 *   ALTER TABLE memorials DROP KEY idx_memorials_family;
 *   ALTER TABLE memorials DROP COLUMN family_id;
 */
