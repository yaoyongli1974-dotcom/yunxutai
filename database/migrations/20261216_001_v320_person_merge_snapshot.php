<?php
declare(strict_types=1);

/**
 * v3.2.0 阶段 1：人物合并快照与撤销字段（非破坏性）。
 *
 * 为 person_merge_log 增加快照 JSON 与撤销状态，支持可验证的合并撤销；
 * 不修改既有合并记录字段，重复执行安全。
 *
 * 回滚（仅在确认无需保留撤销能力时执行）：
 *   ALTER TABLE person_merge_log DROP COLUMN snapshot_json;
 *   ALTER TABLE person_merge_log DROP COLUMN status;
 *   ALTER TABLE person_merge_log DROP COLUMN reverted_at;
 *   ALTER TABLE person_merge_log DROP COLUMN reverted_by;
 *   ALTER TABLE person_merge_log DROP INDEX idx_merge_log_status;
 */
$sql = [];
$columns = [
    ['snapshot_json', "ALTER TABLE person_merge_log ADD COLUMN snapshot_json LONGTEXT DEFAULT NULL"],
    ['status', "ALTER TABLE person_merge_log ADD COLUMN status ENUM('merged','reverted') NOT NULL DEFAULT 'merged'"],
    ['reverted_at', "ALTER TABLE person_merge_log ADD COLUMN reverted_at DATETIME DEFAULT NULL"],
    ['reverted_by', "ALTER TABLE person_merge_log ADD COLUMN reverted_by BIGINT UNSIGNED DEFAULT NULL"],
];
foreach ($columns as [$column, $ddl]) {
    $sql[] = "SET @ddl_merge_log_{$column} = IF((SELECT COUNT(*) FROM information_schema.columns
          WHERE table_schema = DATABASE() AND table_name = 'person_merge_log' AND column_name = '{$column}') = 0,
        '" . str_replace("'", "''", $ddl) . "',
        'DO 0')";
    $sql[] = "PREPARE stmt_merge_log_{$column} FROM @ddl_merge_log_{$column}";
    $sql[] = "EXECUTE stmt_merge_log_{$column}";
    $sql[] = "DEALLOCATE PREPARE stmt_merge_log_{$column}";
}
$sql[] = "SET @ddl_merge_log_status_idx = IF((SELECT COUNT(*) FROM information_schema.statistics
      WHERE table_schema = DATABASE() AND table_name = 'person_merge_log' AND index_name = 'idx_merge_log_status') = 0,
    'ALTER TABLE person_merge_log ADD KEY idx_merge_log_status (status)',
    'DO 0')";
$sql[] = 'PREPARE stmt_merge_log_status_idx FROM @ddl_merge_log_status_idx';
$sql[] = 'EXECUTE stmt_merge_log_status_idx';
$sql[] = 'DEALLOCATE PREPARE stmt_merge_log_status_idx';

return [
    'version' => '20261216_001',
    'name' => 'v320_person_merge_snapshot',
    'sql' => $sql,
];
