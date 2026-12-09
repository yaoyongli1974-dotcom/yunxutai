<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\LunarCalendar;
use App\Core\Policy;

/**
 * 整族可印刷《家族世谱》编纂服务：
 * 按家族隐私权限聚合支系目录、按世代分层的世系总表、人物小传（含公历/农历与关联纪念馆）及大事记。
 */
final class GenealogyBookService
{
    /**
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>
     */
    public static function compile(?array $user, int $familyId): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }

        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        $isMember = $role !== null;
        $isEditor = in_array($role, ['owner', 'admin', 'genealogy_editor', 'archive_editor'], true);
        $userId = (int) ($user['id'] ?? 0);

        $pSql = "SELECT fp.*, m.slug AS memorial_slug, m.title AS memorial_title,
                        m.visibility AS memorial_visibility, m.verification_status AS memorial_verified,
                        pbm.branch_id AS linked_branch_id
                 FROM family_persons fp
                 LEFT JOIN person_memorial_links pml ON pml.person_id = fp.id AND pml.family_id = fp.family_id AND pml.status = 'active'
                 LEFT JOIN memorials m ON m.id = pml.memorial_id AND m.status = 'active'
                 LEFT JOIN person_branch_members pbm ON pbm.person_id = fp.id AND pbm.family_id = fp.family_id
                 WHERE fp.family_id = ? AND fp.deleted_at IS NULL";
        $pParams = [$familyId];
        if (!$isMember) {
            $pSql .= " AND fp.privacy = 'public' AND fp.verification_status = 'verified' AND fp.death_date IS NOT NULL";
        } elseif (!$isEditor) {
            $pSql .= " AND (fp.privacy IN ('public','family') OR fp.created_by = ?)";
            $pParams[] = $userId;
        }
        $pSql .= ' ORDER BY fp.birth_date ASC, fp.id ASC LIMIT 300';
        $persons = Db::fetchAll($pSql, $pParams);

        $branches = GenealogyService::branches($user, $familyId);
        $branchMap = [];
        foreach ($branches as $b) {
            $branchMap[(int) $b['id']] = (string) $b['name'];
        }

        $visibleIds = array_column($persons, 'id');
        $visibleSet = array_flip(array_map('intval', $visibleIds));
        $relations = array_values(array_filter(
            GenealogyService::relations($user, $familyId),
            static fn (array $r): bool => ($r['status'] ?? '') === 'confirmed'
                && isset($visibleSet[(int) $r['person_a_id']], $visibleSet[(int) $r['person_b_id']])
        ));

        $focusId = !empty($persons) ? (int) $persons[0]['id'] : 0;
        $kinship = $focusId > 0 ? KinshipService::computeFromFocus($focusId, $persons, $relations) : [];

        // 按亲属代数偏移分层编排世系表（将最年长一代对齐为第 1 世）
        $minGen = 0;
        foreach ($persons as $pRow) {
            $k = $kinship[(int) $pRow['id']] ?? ['generation' => 0];
            $minGen = min($minGen, (int) $k['generation']);
        }
        $generations = [];
        foreach ($persons as &$p) {
            $pid = (int) $p['id'];
            $k = $kinship[$pid] ?? ['term' => '族人', 'generation' => 0, 'path' => ''];
            $genNum = (int) $k['generation'] - $minGen + 1;
            $p['book_generation'] = $genNum;
            $p['branch_name'] = !empty($p['linked_branch_id']) ? ($branchMap[(int) $p['linked_branch_id']] ?? '主支') : '主支';
            $p['birth_lunar'] = !empty($p['birth_date']) ? LunarCalendar::formatSolarAsLunar((string) $p['birth_date']) : null;
            $p['death_lunar'] = !empty($p['death_date']) ? LunarCalendar::formatSolarAsLunar((string) $p['death_date']) : null;
            $generations[$genNum][] = $p;
        }
        unset($p);
        ksort($generations);

        // 关系映射（父母/配偶/子女）便于在人物小传旁列明世系关系
        $personRelations = [];
        $relLabels = GenealogyService::RELATION_TYPES;
        foreach ($relations as $rel) {
            $a = (int) $rel['person_a_id'];
            $b = (int) $rel['person_b_id'];
            $type = (string) $rel['relationship_type'];
            $label = $relLabels[$type]['label'] ?? $type;
            $inv = $relLabels[$type]['inverse'] ?? $type;
            $invLabel = $relLabels[$inv]['label'] ?? $inv;
            $personRelations[$a][] = $label . '：' . (string) $rel['person_b_name'];
            $personRelations[$b][] = $invLabel . '：' . (string) $rel['person_a_name'];
        }

        // 大事年表
        $eSql = "SELECT id, title, description, event_date, location FROM family_events WHERE family_id = ? AND status = 'active'";
        $eParams = [$familyId];
        if (!$isMember) {
            $eSql .= " AND privacy = 'public'";
        } elseif (!$isEditor) {
            $eSql .= " AND (privacy IN ('public','family') OR created_by = ?)";
            $eParams[] = $userId;
        }
        $eSql .= ' ORDER BY event_date ASC, id ASC LIMIT 200';
        $events = Db::fetchAll($eSql, $eParams);

        return [
            'family' => $family,
            'branches' => $branches,
            'persons' => $persons,
            'generations' => $generations,
            'personRelations' => $personRelations,
            'relations' => $relations,
            'events' => $events,
            'printedAt' => date('Y-m-d'),
        ];
    }
}
