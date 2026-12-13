<?php
declare(strict_types=1);

/**
 * v3.1 U1：person 统一化（方案 A）——新增 persons 主表并建立桥接列。
 *
 * 设计要点：
 *  - persons 为唯一人物主体；family_persons.person_id → persons.id；
 *  - memorials.person_id → persons.id（deceased_id 迁移期保留为兼容外键，不再作为读取主键）；
 *  - deceased 表回填后冻结为只读镜像，deceased.person_id 记录回填归属，便于回滚与抽样核对。
 *
 * 本迁移仅做结构，不含数据回填（回填由 bin/migrate-persons.php 幂等执行）。
 * 空库可执行：所有 DDL 均有 information_schema 守卫。
 *
 * 回滚（仅在确认已无写入依赖 persons 时执行，顺序相反）：
 *   ALTER TABLE memorials DROP FOREIGN KEY fk_memorials_person;
 *   ALTER TABLE memorials DROP KEY idx_memorials_person;
 *   ALTER TABLE memorials DROP COLUMN person_id;
 *   ALTER TABLE family_persons DROP FOREIGN KEY fk_persons_person;
 *   ALTER TABLE family_persons DROP KEY idx_persons_person;
 *   ALTER TABLE family_persons DROP COLUMN person_id;
 *   DROP VIEW IF EXISTS person_directory;
 *   DROP TABLE IF EXISTS person_merge_candidates;
 *   DROP TABLE IF EXISTS persons;
 */
return [
    'version' => '20261215_001',
    'name' => 'v310_persons_core',
    'sql' => [
        // 1. persons 主体表
        "CREATE TABLE IF NOT EXISTS persons (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            full_name VARCHAR(190) NOT NULL,
            gender ENUM('unknown','male','female','other') NOT NULL DEFAULT 'unknown',
            birth_date DATE DEFAULT NULL,
            death_date DATE DEFAULT NULL,
            birth_place VARCHAR(190) DEFAULT NULL,
            death_place VARCHAR(190) DEFAULT NULL,
            bio TEXT DEFAULT NULL,
            cover_media_id BIGINT UNSIGNED DEFAULT NULL,
            birth_lunar_month TINYINT UNSIGNED DEFAULT NULL,
            birth_lunar_day TINYINT UNSIGNED DEFAULT NULL,
            birth_lunar_leap TINYINT(1) NOT NULL DEFAULT 0,
            death_lunar_month TINYINT UNSIGNED DEFAULT NULL,
            death_lunar_day TINYINT UNSIGNED DEFAULT NULL,
            death_lunar_leap TINYINT(1) NOT NULL DEFAULT 0,
            verification_status ENUM('none','pending','verified','disputed','rejected') NOT NULL DEFAULT 'none',
            created_by BIGINT UNSIGNED DEFAULT NULL,
            legacy_deceased_id BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            deleted_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_persons_legacy_deceased (legacy_deceased_id),
            KEY idx_persons_name (full_name),
            KEY idx_persons_dates (birth_date, death_date),
            CONSTRAINT fk_persons_core_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // 2. 合并候选队列（不自动合并冲突记录）
        "CREATE TABLE IF NOT EXISTS person_merge_candidates (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id BIGINT UNSIGNED NOT NULL,
            person_id BIGINT UNSIGNED NOT NULL,
            candidate_person_id BIGINT UNSIGNED NOT NULL,
            reason VARCHAR(255) NOT NULL,
            status ENUM('pending','merged','rejected') NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reviewed_at DATETIME DEFAULT NULL,
            reviewed_by BIGINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_merge_pair (person_id, candidate_person_id),
            KEY idx_merge_status (status),
            CONSTRAINT fk_merge_candidates_family FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE,
            CONSTRAINT fk_merge_primary_person FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE CASCADE,
            CONSTRAINT fk_merge_candidate_person FOREIGN KEY (candidate_person_id) REFERENCES persons (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        // 3. family_persons.person_id
        "SET @ddl_fp_person = IF((SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'family_persons'
                AND column_name = 'person_id') = 0,
            'ALTER TABLE family_persons ADD COLUMN person_id BIGINT UNSIGNED DEFAULT NULL AFTER family_id',
            'DO 0')",
        'PREPARE stmt_fp_person FROM @ddl_fp_person',
        'EXECUTE stmt_fp_person',
        'DEALLOCATE PREPARE stmt_fp_person',

        "SET @ddl_fp_person_idx = IF((SELECT COUNT(*) FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = 'family_persons'
                AND index_name = 'idx_persons_person') = 0,
            'ALTER TABLE family_persons ADD KEY idx_persons_person (person_id)',
            'DO 0')",
        'PREPARE stmt_fp_person_idx FROM @ddl_fp_person_idx',
        'EXECUTE stmt_fp_person_idx',
        'DEALLOCATE PREPARE stmt_fp_person_idx',

        "SET @ddl_fp_person_fk = IF((SELECT COUNT(*) FROM information_schema.table_constraints
              WHERE table_schema = DATABASE() AND table_name = 'family_persons'
                AND constraint_name = 'fk_persons_person') = 0,
            'ALTER TABLE family_persons ADD CONSTRAINT fk_persons_person FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE SET NULL',
            'DO 0')",
        'PREPARE stmt_fp_person_fk FROM @ddl_fp_person_fk',
        'EXECUTE stmt_fp_person_fk',
        'DEALLOCATE PREPARE stmt_fp_person_fk',

        // 4. memorials.person_id
        "SET @ddl_m_person = IF((SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'memorials'
                AND column_name = 'person_id') = 0,
            'ALTER TABLE memorials ADD COLUMN person_id BIGINT UNSIGNED DEFAULT NULL AFTER deceased_id',
            'DO 0')",
        'PREPARE stmt_m_person FROM @ddl_m_person',
        'EXECUTE stmt_m_person',
        'DEALLOCATE PREPARE stmt_m_person',

        "SET @ddl_m_person_idx = IF((SELECT COUNT(*) FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = 'memorials'
                AND index_name = 'idx_memorials_person') = 0,
            'ALTER TABLE memorials ADD KEY idx_memorials_person (person_id)',
            'DO 0')",
        'PREPARE stmt_m_person_idx FROM @ddl_m_person_idx',
        'EXECUTE stmt_m_person_idx',
        'DEALLOCATE PREPARE stmt_m_person_idx',

        "SET @ddl_m_person_fk = IF((SELECT COUNT(*) FROM information_schema.table_constraints
              WHERE table_schema = DATABASE() AND table_name = 'memorials'
                AND constraint_name = 'fk_memorials_person') = 0,
            'ALTER TABLE memorials ADD CONSTRAINT fk_memorials_person FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT',
            'DO 0')",
        'PREPARE stmt_m_person_fk FROM @ddl_m_person_fk',
        'EXECUTE stmt_m_person_fk',
        'DEALLOCATE PREPARE stmt_m_person_fk',

        // 5. deceased.person_id（冻结镜像的回链，用于回滚与差分核对）
        "SET @ddl_d_person = IF((SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'deceased'
                AND column_name = 'person_id') = 0,
            'ALTER TABLE deceased ADD COLUMN person_id BIGINT UNSIGNED DEFAULT NULL',
            'DO 0')",
        'PREPARE stmt_d_person FROM @ddl_d_person',
        'EXECUTE stmt_d_person',
        'DEALLOCATE PREPARE stmt_d_person',

        "SET @ddl_d_person_idx = IF((SELECT COUNT(*) FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = 'deceased'
                AND index_name = 'idx_deceased_person') = 0,
            'ALTER TABLE deceased ADD KEY idx_deceased_person (person_id)',
            'DO 0')",
        'PREPARE stmt_d_person_idx FROM @ddl_d_person_idx',
        'EXECUTE stmt_d_person_idx',
        'DEALLOCATE PREPARE stmt_d_person_idx',

        // 6. 兼容视图：一次改动、全站 33 处 deceased 读取点统一改读该视图。
        //    字段名保持 deceased 侧旧名（full_name/bio），保证 Memoria 与 AI 生成链路无需改名。
        "CREATE OR REPLACE VIEW person_directory AS
         SELECT p.id AS person_id,
                p.full_name,
                p.gender,
                p.birth_date,
                p.death_date,
                p.birth_place,
                p.death_place,
                p.bio,
                p.cover_media_id,
                p.birth_lunar_month, p.birth_lunar_day, p.birth_lunar_leap,
                p.death_lunar_month, p.death_lunar_day, p.death_lunar_leap,
                p.verification_status,
                p.legacy_deceased_id,
                d.id AS deceased_id,
                fp.id AS family_person_id,
                fp.family_id AS family_id,
                fp.privacy,
                fp.is_deceased,
                fp.avatar_file_id
         FROM persons p
         LEFT JOIN deceased d ON d.person_id = p.id
         LEFT JOIN family_persons fp ON fp.person_id = p.id AND fp.deleted_at IS NULL",
    ],
];
