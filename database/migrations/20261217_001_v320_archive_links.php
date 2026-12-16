<?php
declare(strict_types=1);

/**
 * v3.2.0 阶段 3：跨领域关联表（档案↔纪念馆、档案↔事件、口述历史↔多相关人物）。
 *
 * 仅新增关联行，不修改档案文件实体与现有存储迁移系统；重复执行安全。
 *
 * 回滚（仅在确认无关联数据依赖时执行）：
 *   DROP TABLE IF EXISTS archive_memorial_links;
 *   DROP TABLE IF EXISTS archive_event_links;
 *   DROP TABLE IF EXISTS oral_history_session_persons;
 */
return [
    'version' => '20261217_001',
    'name' => 'v320_cross_domain_links',
    'sql' => [
        "CREATE TABLE IF NOT EXISTS archive_memorial_links (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id BIGINT UNSIGNED NOT NULL,
            archive_id BIGINT UNSIGNED NOT NULL,
            memorial_id BIGINT UNSIGNED NOT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_archive_memorial (archive_id, memorial_id),
            KEY idx_archive_memorial_family (family_id),
            CONSTRAINT fk_archive_memorial_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE,
            CONSTRAINT fk_archive_memorial_archive FOREIGN KEY (archive_id) REFERENCES archives (id) ON DELETE CASCADE,
            CONSTRAINT fk_archive_memorial_memorial FOREIGN KEY (memorial_id) REFERENCES memorials (id) ON DELETE CASCADE,
            CONSTRAINT fk_archive_memorial_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS archive_event_links (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id BIGINT UNSIGNED NOT NULL,
            archive_id BIGINT UNSIGNED NOT NULL,
            event_id BIGINT UNSIGNED NOT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_archive_event (archive_id, event_id),
            KEY idx_archive_event_family (family_id),
            CONSTRAINT fk_archive_event_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE,
            CONSTRAINT fk_archive_event_archive FOREIGN KEY (archive_id) REFERENCES archives (id) ON DELETE CASCADE,
            CONSTRAINT fk_archive_event_event FOREIGN KEY (event_id) REFERENCES family_events (id) ON DELETE CASCADE,
            CONSTRAINT fk_archive_event_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS oral_history_session_persons (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id BIGINT UNSIGNED NOT NULL,
            session_id BIGINT UNSIGNED NOT NULL,
            person_id BIGINT UNSIGNED NOT NULL,
            relation_role VARCHAR(40) NOT NULL DEFAULT 'related',
            created_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_oral_session_person (session_id, person_id),
            KEY idx_oral_session_person_family (family_id),
            CONSTRAINT fk_oral_session_person_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE,
            CONSTRAINT fk_oral_session_person_session FOREIGN KEY (session_id) REFERENCES oral_history_sessions (id) ON DELETE CASCADE,
            CONSTRAINT fk_oral_session_person_person FOREIGN KEY (person_id) REFERENCES family_persons (id) ON DELETE CASCADE,
            CONSTRAINT fk_oral_session_person_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
