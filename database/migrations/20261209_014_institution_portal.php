<?php
declare(strict_types=1);

/**
 * v2.4.0 迁移（五）：机构独立工作台品牌配置与机构托管纪念馆移交表。
 */
return [
    'version' => '20261209_014',
    'name' => 'institution_portal',
    'sql' => [
        'ALTER TABLE institutions ADD COLUMN brand_title VARCHAR(190) DEFAULT NULL',
        'ALTER TABLE institutions ADD COLUMN brand_intro TEXT NULL',
        'ALTER TABLE institutions ADD COLUMN contact_phone VARCHAR(40) DEFAULT NULL',
        'ALTER TABLE institutions ADD COLUMN contact_email VARCHAR(190) DEFAULT NULL',
        'ALTER TABLE institutions ADD COLUMN public_enabled TINYINT(1) NOT NULL DEFAULT 0',

        'CREATE TABLE IF NOT EXISTS institution_memorials (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            institution_id BIGINT UNSIGNED NOT NULL,
            memorial_id BIGINT UNSIGNED NOT NULL,
            managed_by_user_id BIGINT UNSIGNED NOT NULL,
            handover_status ENUM(\'managed\',\'transfer_pending\',\'handed_over\') NOT NULL DEFAULT \'managed\',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_inst_memorial (memorial_id),
            KEY idx_inst_memorials_list (institution_id, handover_status, id),
            CONSTRAINT fk_inst_memorial_inst FOREIGN KEY (institution_id) REFERENCES institutions (id) ON DELETE CASCADE,
            CONSTRAINT fk_inst_memorial_m FOREIGN KEY (memorial_id) REFERENCES memorials (id) ON DELETE CASCADE,
            CONSTRAINT fk_inst_memorial_u FOREIGN KEY (managed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
