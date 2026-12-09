<?php
declare(strict_types=1);

/**
 * v2.4.0 迁移（二）：多套视觉主题、免登录语音回忆征集与采访卡片、追思会大屏与背景轻音乐设置。
 */
return [
    'version' => '20261209_011',
    'name' => 'themes_and_voice_collection',
    'sql' => [
        'ALTER TABLE memory_collect_links ADD COLUMN allow_voice TINYINT(1) NOT NULL DEFAULT 1',
        'ALTER TABLE memory_collect_links ADD COLUMN interview_questions_json TEXT NULL',

        'ALTER TABLE memory_submissions ADD COLUMN audio_disk_path VARCHAR(255) DEFAULT NULL',
        'ALTER TABLE memory_submissions ADD COLUMN audio_original_name VARCHAR(200) DEFAULT NULL',
        'ALTER TABLE memory_submissions ADD COLUMN audio_mime VARCHAR(100) DEFAULT NULL',
        'ALTER TABLE memory_submissions ADD COLUMN audio_size_bytes INT UNSIGNED DEFAULT NULL',
        'ALTER TABLE memory_submissions ADD COLUMN audio_duration_sec SMALLINT UNSIGNED DEFAULT NULL',
        'ALTER TABLE memory_submissions ADD COLUMN question_prompt VARCHAR(300) DEFAULT NULL',

        'ALTER TABLE memorial_gatherings ADD COLUMN bgm_enabled TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE memorial_gatherings ADD COLUMN slideshow_interval_sec SMALLINT UNSIGNED NOT NULL DEFAULT 8',

        'ALTER TABLE exhibitions ADD COLUMN bgm_enabled TINYINT(1) NOT NULL DEFAULT 0',
    ],
];
