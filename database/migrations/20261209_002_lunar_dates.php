<?php
declare(strict_types=1);

/**
 * 为逝者档案与家族人物补充可选农历生卒月日字段，支持农历诞辰/忌日提醒。
 */
return [
    'version' => '20261209_002',
    'name' => 'lunar_anniversary_dates',
    'sql' => [
        'ALTER TABLE deceased ADD COLUMN birth_lunar_month TINYINT UNSIGNED DEFAULT NULL',
        'ALTER TABLE deceased ADD COLUMN birth_lunar_day TINYINT UNSIGNED DEFAULT NULL',
        'ALTER TABLE deceased ADD COLUMN birth_lunar_leap TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE deceased ADD COLUMN death_lunar_month TINYINT UNSIGNED DEFAULT NULL',
        'ALTER TABLE deceased ADD COLUMN death_lunar_day TINYINT UNSIGNED DEFAULT NULL',
        'ALTER TABLE deceased ADD COLUMN death_lunar_leap TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE family_persons ADD COLUMN birth_lunar_month TINYINT UNSIGNED DEFAULT NULL',
        'ALTER TABLE family_persons ADD COLUMN birth_lunar_day TINYINT UNSIGNED DEFAULT NULL',
        'ALTER TABLE family_persons ADD COLUMN birth_lunar_leap TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE family_persons ADD COLUMN death_lunar_month TINYINT UNSIGNED DEFAULT NULL',
        'ALTER TABLE family_persons ADD COLUMN death_lunar_day TINYINT UNSIGNED DEFAULT NULL',
        'ALTER TABLE family_persons ADD COLUMN death_lunar_leap TINYINT(1) NOT NULL DEFAULT 0',
    ],
];
