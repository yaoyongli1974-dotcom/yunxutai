<?php
declare(strict_types=1);

/**
 * 老照片/数字档案语音附注表（支持手机/网页一键录音、文字说明与 AI 转写工作流关联）。
 */
return [
    'version' => '20261209_006',
    'name' => 'photo_voice_notes',
    'sql' => [
        'CREATE TABLE IF NOT EXISTS archive_voice_notes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id BIGINT UNSIGNED NOT NULL,
            archive_id BIGINT UNSIGNED NOT NULL,
            file_id BIGINT UNSIGNED DEFAULT NULL,
            speaker_name VARCHAR(80) NOT NULL,
            audio_disk_path VARCHAR(255) DEFAULT NULL,
            audio_mime VARCHAR(100) DEFAULT NULL,
            audio_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            duration_sec INT UNSIGNED DEFAULT NULL,
            transcript TEXT NULL,
            workflow_id BIGINT UNSIGNED DEFAULT NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_voice_notes_archive (archive_id, id),
            KEY idx_voice_notes_family (family_id, id),
            CONSTRAINT fk_voice_notes_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE,
            CONSTRAINT fk_voice_notes_archive FOREIGN KEY (archive_id) REFERENCES archives (id) ON DELETE CASCADE,
            CONSTRAINT fk_voice_notes_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
