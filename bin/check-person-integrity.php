<?php
declare(strict_types=1);

/**
 * v3.2.0 阶段 1：人物主数据完整性检查（只读，可重复执行）。
 *
 * 用法：
 *   php bin/check-person-integrity.php
 *   php bin/check-person-integrity.php --json
 *
 * 退出码：0 表示无硬性完整性问题；1 表示存在需要修复的问题。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;

$jsonOut = in_array('--json', $argv ?? [], true);

$checks = [];

$checks['active_family_persons_missing_person_id'] = (int) Db::value(
    "SELECT COUNT(*) FROM family_persons fp
     WHERE fp.deleted_at IS NULL AND fp.person_id IS NULL
       AND NOT EXISTS (
           SELECT 1 FROM person_merge_candidates c
           WHERE c.family_id = fp.family_id AND c.status = 'pending'
             AND c.reason LIKE CONCAT('%family_person_id=', fp.id, '%')
       )"
);
// 回填过程中按设计登记为「待人工复核」候选的缺 person_id 记录，属于合法历史兼容态（非自动修复），单独披露，
// 不视为硬性损坏；其余无 person_id 的活跃记录仍计入 failures。

$checks['family_persons_orphan_person_id'] = (int) Db::value(
    'SELECT COUNT(*) FROM family_persons fp
     LEFT JOIN persons p ON p.id = fp.person_id
     WHERE fp.person_id IS NOT NULL AND p.id IS NULL'
);
$checks['active_family_persons_pointing_deleted_person'] = (int) Db::value(
    'SELECT COUNT(*) FROM family_persons fp
     JOIN persons p ON p.id = fp.person_id
     WHERE fp.deleted_at IS NULL AND p.deleted_at IS NOT NULL'
);
$checks['memorials_orphan_person_id'] = (int) Db::value(
    'SELECT COUNT(*) FROM memorials m
     LEFT JOIN persons p ON p.id = m.person_id
     WHERE m.person_id IS NOT NULL AND p.id IS NULL'
);
$checks['deceased_orphan_person_id'] = (int) Db::value(
    'SELECT COUNT(*) FROM deceased d
     LEFT JOIN persons p ON p.id = d.person_id
     WHERE d.person_id IS NOT NULL AND p.id IS NULL'
);

$linkTables = [
    'person_memorial_links',
    'person_branch_members',
    'archive_person_links',
    'archive_photo_tags',
    'family_event_persons',
    'memory_facts',
    'person_relationships',
];
foreach ($linkTables as $table) {
    if ($table === 'person_relationships') {
        $checks['orphan_' . $table . '_person_a'] = (int) Db::value(
            "SELECT COUNT(*) FROM person_relationships r
             LEFT JOIN family_persons fp ON fp.id = r.person_a_id
             WHERE fp.id IS NULL"
        );
        $checks['orphan_' . $table . '_person_b'] = (int) Db::value(
            "SELECT COUNT(*) FROM person_relationships r
             LEFT JOIN family_persons fp ON fp.id = r.person_b_id
             WHERE fp.id IS NULL"
        );
        continue;
    }
    $checks['orphan_' . $table . '_person'] = (int) Db::value(
        "SELECT COUNT(*) FROM {$table} t
         LEFT JOIN family_persons fp ON fp.id = t.person_id
         WHERE t.person_id IS NOT NULL AND fp.id IS NULL"
    );
}
$checks['orphan_oral_history_sessions_interviewee'] = (int) Db::value(
    'SELECT COUNT(*) FROM oral_history_sessions s
     LEFT JOIN family_persons fp ON fp.id = s.interviewee_person_id
     WHERE s.interviewee_person_id IS NOT NULL AND fp.id IS NULL'
);

$warnings = [];
$warnings['pending_review_candidates_open'] = (int) Db::value(
    "SELECT COUNT(*) FROM person_merge_candidates WHERE status = 'pending'"
);
$warnings['active_family_persons_pending_manual_binding'] = (int) Db::value(
    "SELECT COUNT(*) FROM family_persons fp
     WHERE fp.deleted_at IS NULL AND fp.person_id IS NULL
       AND EXISTS (
           SELECT 1 FROM person_merge_candidates c
           WHERE c.family_id = fp.family_id AND c.status = 'pending'
             AND c.reason LIKE CONCAT('%family_person_id=', fp.id, '%')
       )"
);
$warnings['old_merge_logs_without_snapshot'] = (int) Db::value(
    "SELECT COUNT(*) FROM person_merge_log WHERE status = 'merged' AND (snapshot_json IS NULL OR snapshot_json = '')"
);
$warnings['same_family_duplicate_person_links'] = (int) Db::value(
    'SELECT COUNT(*) FROM (
        SELECT family_id, person_id FROM family_persons
        WHERE deleted_at IS NULL AND person_id IS NOT NULL
        GROUP BY family_id, person_id HAVING COUNT(*) > 1
    ) t'
);

$failures = 0;
foreach ($checks as $value) {
    $failures += (int) $value;
}

if ($jsonOut) {
    echo json_encode([
        'ok' => $failures === 0,
        'failures' => $failures,
        'checks' => $checks,
        'warnings' => $warnings,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    foreach ($checks as $name => $value) {
        printf("%-55s %d\n", $name, $value);
    }
    foreach ($warnings as $name => $value) {
        printf("[warn] %-48s %d\n", $name, $value);
    }
    echo $failures === 0 ? "OK: 人物主数据完整性检查通过\n" : "FAILED: 人物主数据完整性问题 {$failures} 项\n";
}
exit($failures === 0 ? 0 : 1);
