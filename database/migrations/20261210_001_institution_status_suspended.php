<?php
declare(strict_types=1);

/**
 * v2.5.0 迁移：机构状态扩展“暂停（suspended）”语义。
 *
 * 保留 disabled（停用）与 suspended（暂停）的区别，避免服务层写入被 ENUM 截断。
 * MODIFY COLUMN 为幂等 DDL，可重复执行。
 */
return [
    'version' => '20261210_001',
    'name' => 'institution_status_suspended',
    'sql' => [
        "ALTER TABLE institutions MODIFY COLUMN status ENUM('active','disabled','suspended') NOT NULL DEFAULT 'active'",
    ],
];
