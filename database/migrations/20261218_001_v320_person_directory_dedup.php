<?php
declare(strict_types=1);

/**
 * v3.2.0 发布复审 P0：person_directory 视图在「同一 persons 被多个家族 shared family_persons 引用」时
 * 会产生重复行（LEFT JOIN family_persons 一对多）。纪念馆列表/计数等多处 `JOIN person_directory d
 * ON d.deceased_id = m.deceased_id` 会放大结果行（重复纪念馆、publicCount 翻倍）。
 *
 * 统一收敛为「每个 persons 一行」：
 *  - family_person_id/family_id/privacy/is_deceased/avatar_file_id 取该 person 的首条活跃 family_persons
 *    （MIN(id) 关联，确定性）；
 *  - 仍保留 LEFT JOIN deceased（deceased.person_id 与 persons 1:1，唯一键约束）。
 *
 * 可重复执行（CREATE OR REPLACE VIEW）。回滚：以 20261215_001 中的原视图定义重新 CREATE OR REPLACE。
 */
return [
    'version' => '20261218_001',
    'name' => 'v320_person_directory_dedup',
    'sql' => [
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
         LEFT JOIN family_persons fp ON fp.id = (
             SELECT MIN(fp2.id) FROM family_persons fp2
             WHERE fp2.person_id = p.id AND fp2.deleted_at IS NULL
         )",
    ],
];
