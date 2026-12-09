<?php
declare(strict_types=1);

/**
 * v2.4.0 迁移（三）：音视频抽帧/转码元数据、对象存储驱动标记与大文件分片断点续传会话。
 */
return [
    'version' => '20261209_012',
    'name' => 'media_processing_and_chunk_uploads',
    'sql' => [
        "ALTER TABLE media ADD COLUMN storage_driver VARCHAR(16) NOT NULL DEFAULT 'local'",
        'ALTER TABLE media ADD COLUMN thumbnail_disk_path VARCHAR(255) DEFAULT NULL',
        'ALTER TABLE media ADD COLUMN transcoded_disk_path VARCHAR(255) DEFAULT NULL',
        'ALTER TABLE media ADD COLUMN duration_sec INT UNSIGNED DEFAULT NULL',

        "ALTER TABLE archive_files ADD COLUMN storage_driver VARCHAR(16) NOT NULL DEFAULT 'local'",
        'ALTER TABLE archive_files ADD COLUMN thumbnail_disk_path VARCHAR(255) DEFAULT NULL',

        'CREATE TABLE IF NOT EXISTS chunk_upload_sessions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            upload_uid CHAR(32) NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            target_type ENUM(\'memorial_media\',\'archive_file\') NOT NULL,
            target_id BIGINT UNSIGNED NOT NULL,
            original_name VARCHAR(200) NOT NULL,
            mime VARCHAR(120) NOT NULL,
            total_size BIGINT UNSIGNED NOT NULL,
            chunk_size INT UNSIGNED NOT NULL,
            total_chunks INT UNSIGNED NOT NULL,
            uploaded_chunks_json MEDIUMTEXT NULL,
            meta_json TEXT NULL,
            status ENUM(\'uploading\',\'completed\',\'aborted\',\'expired\') NOT NULL DEFAULT \'uploading\',
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_chunk_upload_uid (upload_uid),
            KEY idx_chunk_upload_user (user_id, status, id),
            CONSTRAINT fk_chunk_upload_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
