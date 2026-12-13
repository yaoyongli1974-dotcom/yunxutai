<?php
declare(strict_types=1);

/**
 * v3.1 U1：person 统一化回填器（幂等、可重跑、可分批、可演练）。
 *
 * 职责：
 *  1. 把 deceased 全量回填为 persons（legacy_deceased_id 反查）；
 *  2. 回写 deceased.person_id / memorials.person_id；
 *  3. 按"同家族 + 同名 + 同生卒"把 family_persons 关联到已有 person；
 *     无法唯一确定或字段冲突时写入 person_merge_candidates，**绝不自动合并**；
 *  4. 新建的 family_persons 若尚无 person，则为其创建 person 再关联。
 *
 * 用法：
 *   php bin/migrate-persons.php --dry-run
 *   php bin/migrate-persons.php --batch=500
 *   php bin/migrate-persons.php --resume
 *
 * 回滚：本脚本不删除任何源数据；如需撤销，按迁移文件末尾语句回收结构与列。
 */

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/app/bootstrap.php';

use App\Core\Audit;
use App\Core\Db;

$opts = getopt('', ['dry-run', 'batch::', 'resume', 'help']);
if (isset($opts['help'])) {
    echo "用法：php bin/migrate-persons.php [--dry-run] [--batch=500] [--resume]\n";
    exit(0);
}
$dryRun = isset($opts['dry-run']);
$batch = max(50, min(2000, (int) ($opts['batch'] ?? 500)));

$stats = [
    'deceased_scanned' => 0,
    'persons_created_from_deceased' => 0,
    'memorials_linked' => 0,
    'family_persons_linked' => 0,
    'persons_created_from_family' => 0,
    'merge_candidates' => 0,
    'skipped' => 0,
];

function sameDate(mixed $a, mixed $b): bool
{
    return (string) ($a ?? '') === (string) ($b ?? '');
}

/**
 * 在 persons 中查找与给定家族人物字段一致的唯一 person；返回 [personId|null, 候选数量]。
 *
 * @return array{0:int|null,1:int}
 */
function findUniquePersonByFields(string $name, mixed $birth, mixed $death): array
{
    $rows = Db::fetchAll(
        'SELECT id, birth_date, death_date, birth_place, death_place FROM persons
         WHERE full_name = ? AND deleted_at IS NULL LIMIT 5',
        [$name]
    );
    $exact = [];
    $loose = [];
    foreach ($rows as $r) {
        $b = sameDate($r['birth_date'], $birth);
        $d = sameDate($r['death_date'], $death);
        if ($b && $d) {
            $exact[] = (int) $r['id'];
        } elseif ((string) ($r['birth_date'] ?? '') === '' || (string) ($birth ?? '') === ''
            || (string) ($r['death_date'] ?? '') === '' || (string) ($death ?? '') === '') {
            $loose[] = (int) $r['id'];
        }
    }
    if (count($exact) === 1) {
        return [$exact[0], 1];
    }
    if (count($exact) > 1) {
        return [null, count($exact)];
    }
    if (count($loose) > 0) {
        return [null, count($loose)];
    }
    // 同名但字段不可比（缺出生或离世日期）——视为不确定，需人工复核。
    if (count($rows) > 0) {
        return [null, count($rows)];
    }
    return [null, 0];
}

/* ---------- 1. deceased → persons ---------- */

$lastId = 0;
while (true) {
    $rows = Db::fetchAll(
        'SELECT * FROM deceased WHERE id > ? ORDER BY id ASC LIMIT ' . $batch,
        [$lastId]
    );
    if ($rows === []) {
        break;
    }
    foreach ($rows as $d) {
        $stats['deceased_scanned']++;
        $lastId = (int) $d['id'];
        $existing = Db::fetch(
            'SELECT id FROM persons WHERE legacy_deceased_id = ? LIMIT 1',
            [(int) $d['id']]
        );
        if ($existing !== null) {
            $stats['skipped']++;
            $personId = (int) $existing['id'];
        } else {
            if ($dryRun) {
                $stats['persons_created_from_deceased']++;
                continue;
            }
            $personId = Db::insert('persons', [
                'full_name' => $d['full_name'],
                'gender' => $d['gender'] ?? 'unknown',
                'birth_date' => $d['birth_date'] ?? null,
                'death_date' => $d['death_date'] ?? null,
                'birth_place' => $d['birth_place'] ?? null,
                'death_place' => $d['death_place'] ?? null,
                'bio' => $d['bio'] ?? null,
                'cover_media_id' => $d['cover_media_id'] ?? null,
                'birth_lunar_month' => $d['birth_lunar_month'] ?? null,
                'birth_lunar_day' => $d['birth_lunar_day'] ?? null,
                'birth_lunar_leap' => (int) ($d['birth_lunar_leap'] ?? 0),
                'death_lunar_month' => $d['death_lunar_month'] ?? null,
                'death_lunar_day' => $d['death_lunar_day'] ?? null,
                'death_lunar_leap' => (int) ($d['death_lunar_leap'] ?? 0),
                'verification_status' => 'none',
                'created_by' => $d['created_by'] ?? null,
                'legacy_deceased_id' => (int) $d['id'],
            ]);
            $stats['persons_created_from_deceased']++;
        }
        if (!$dryRun && (int) ($d['person_id'] ?? 0) !== $personId) {
            Db::update('deceased', ['person_id' => $personId], 'id = ?', [(int) $d['id']]);
        }
    }
}

/* ---------- 2. memorials → persons ---------- */

if (!$dryRun) {
    Db::query(
        'UPDATE memorials m JOIN deceased d ON d.id = m.deceased_id
         SET m.person_id = d.person_id
         WHERE m.person_id IS NULL AND d.person_id IS NOT NULL'
    );
    $stats['memorials_linked'] = (int) Db::value('SELECT COUNT(*) FROM memorials WHERE person_id IS NOT NULL');
} else {
    $stats['memorials_linked'] = (int) Db::value('SELECT COUNT(*) FROM memorials WHERE person_id IS NULL');
}

/* ---------- 3. family_persons → persons ---------- */

$lastId = 0;
while (true) {
    $rows = Db::fetchAll(
        'SELECT id, family_id, name, birth_date, death_date, birth_place, death_place, biography, is_deceased, created_by, person_id
         FROM family_persons WHERE id > ? AND deleted_at IS NULL ORDER BY id ASC LIMIT ' . $batch,
        [$lastId]
    );
    if ($rows === []) {
        break;
    }
    foreach ($rows as $fp) {
        $lastId = (int) $fp['id'];
        if ((int) ($fp['person_id'] ?? 0) > 0) {
            $stats['skipped']++;
            continue;
        }
        [$matchId, $candidates] = findUniquePersonByFields(
            (string) $fp['name'],
            $fp['birth_date'],
            $fp['death_date']
        );
        if ($matchId !== null) {
            if ($dryRun) {
                $stats['family_persons_linked']++;
                continue;
            }
            Db::update('family_persons', ['person_id' => $matchId], 'id = ?', [(int) $fp['id']]);
            $stats['family_persons_linked']++;
            continue;
        }
        if ($candidates >= 1) {
            // 不确定：登记同名候选进行人工复核，绝不自动关联/合并。
            if (!$dryRun) {
                $sameName = Db::fetchAll(
                    'SELECT id FROM persons WHERE full_name = ? AND deleted_at IS NULL ORDER BY id ASC',
                    [(string) $fp['name']]
                );
                $ids = array_map(static fn (array $r): int => (int) $r['id'], $sameName);
                if ($ids === []) {
                    $stats['skipped']++;
                    continue;
                }
                $pairs = 0;
                for ($i = 0; $i < count($ids); $i++) {
                    for ($j = $i + 1; $j < count($ids); $j++) {
                        if (Db::value(
                            'SELECT 1 FROM person_merge_candidates WHERE person_id = ? AND candidate_person_id = ? LIMIT 1',
                            [$ids[$i], $ids[$j]]
                        )) {
                            continue;
                        }
                        Db::insert('person_merge_candidates', [
                            'family_id' => (int) $fp['family_id'],
                            'person_id' => $ids[$i],
                            'candidate_person_id' => $ids[$j],
                            'reason' => '同名多候选，字段不完全一致，需人工判定（family_person_id=' . (int) $fp['id'] . '）',
                        ]);
                        $pairs++;
                    }
                }
                if ($pairs === 0 && count($ids) === 1) {
                    // 仅一个同名 person 但字段不可比：登记待人工绑定（person_id = candidate_person_id）。
                    if (!Db::value(
                        'SELECT 1 FROM person_merge_candidates WHERE person_id = ? AND candidate_person_id = ? AND family_id = ? LIMIT 1',
                        [$ids[0], $ids[0], (int) $fp['family_id']]
                    )) {
                        Db::insert('person_merge_candidates', [
                            'family_id' => (int) $fp['family_id'],
                            'person_id' => $ids[0],
                            'candidate_person_id' => $ids[0],
                            'reason' => '同名单一候选，生卒字段缺失无法自动判定，需人工绑定（family_person_id=' . (int) $fp['id'] . '）',
                        ]);
                        $pairs = 1;
                    }
                }
                $stats['merge_candidates'] += $pairs;
            } else {
                $stats['merge_candidates']++;
            }
            continue;
        }
        // 无匹配：为家族人物创建 person 主体
        if ($dryRun) {
            $stats['persons_created_from_family']++;
            continue;
        }
        $pid = Db::insert('persons', [
            'full_name' => $fp['name'],
            'gender' => 'unknown',
            'birth_date' => $fp['birth_date'] ?? null,
            'death_date' => $fp['death_date'] ?? null,
            'birth_place' => $fp['birth_place'] ?? null,
            'death_place' => $fp['death_place'] ?? null,
            'bio' => $fp['biography'] ?? null,
            'verification_status' => 'none',
            'created_by' => $fp['created_by'] ?? null,
        ]);
        Db::update('family_persons', ['person_id' => $pid], 'id = ?', [(int) $fp['id']]);
        $stats['persons_created_from_family']++;
    }
}

echo ($dryRun ? "[dry-run] " : '') . "回填完成：\n";
foreach ($stats as $k => $v) {
    echo "  {$k}: {$v}\n";
}
if (!$dryRun) {
    Audit::log('persons.backfill', 'system', null, $stats, null);
}
