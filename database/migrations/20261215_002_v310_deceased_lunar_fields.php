<?php
declare(strict_types=1);

/**
 * v3.1 U1：persons 主表承载农历生卒字段后，deceased 冻结镜像需补齐同名列，
 * 保证回填 (deceased → persons) 无损、person_directory 视图口径一致。
 *
 * 只新增可空列，历史数据保持 NULL / 0。
 * 注：迁移 runner 按 ';' 拆分语句，因此这里每列单独成对（SET + PREPARE + EXECUTE）。
 *
 * 回滚：
 *   ALTER TABLE deceased
 *     DROP COLUMN death_lunar_leap, DROP COLUMN death_lunar_day, DROP COLUMN death_lunar_month,
 *     DROP COLUMN birth_lunar_leap, DROP COLUMN birth_lunar_day, DROP COLUMN birth_lunar_month;
 */
$sql = [];
$columns = [
    ['birth_lunar_month', 'TINYINT UNSIGNED DEFAULT NULL', 'bio'],
    ['birth_lunar_day', 'TINYINT UNSIGNED DEFAULT NULL', 'birth_lunar_month'],
    ['birth_lunar_leap', 'TINYINT(1) NOT NULL DEFAULT 0', 'birth_lunar_day'],
    ['death_lunar_month', 'TINYINT UNSIGNED DEFAULT NULL', 'death_place'],
    ['death_lunar_day', 'TINYINT UNSIGNED DEFAULT NULL', 'death_lunar_month'],
    ['death_lunar_leap', 'TINYINT(1) NOT NULL DEFAULT 0', 'death_lunar_day'],
];
foreach ($columns as [$col, $type, $after]) {
    $sql[] = "SET @ddl_{$col} = IF((SELECT COUNT(*) FROM information_schema.columns
          WHERE table_schema = DATABASE() AND table_name = 'deceased' AND column_name = '{$col}') = 0,
        'ALTER TABLE deceased ADD COLUMN {$col} {$type} AFTER {$after}',
        'DO 0')";
    $sql[] = "PREPARE stmt_{$col} FROM @ddl_{$col}";
    $sql[] = "EXECUTE stmt_{$col}";
    $sql[] = "DEALLOCATE PREPARE stmt_{$col}";
}

return [
    'version' => '20261215_002',
    'name' => 'v310_deceased_lunar_fields',
    'sql' => $sql,
];
