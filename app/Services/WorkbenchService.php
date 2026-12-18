<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\Policy;
use App\Models\Memorial;

/**
 * v3.2.0 个人数字记忆中心 / 统一工作台聚合编排。
 *
 * 仅负责跨业务域只读聚合，不复制业务规则、不重复存储业务实体；
 * 所有列表与统计均按当前用户在各家族/纪念馆的真实角色与 Policy 过滤。
 */
final class WorkbenchService
{
    /**
     * 个人概览 + 工作台首屏聚合数据。
     *
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function overview(array $user): array
    {
        $userId = (int) ($user['id'] ?? 0);
        $families = self::myFamilies($user);
        $memorials = self::myMemorials($user);
        $stats = [
            'families' => count($families),
            'memorials' => count($memorials),
            'persons' => 0,
            'archives' => 0,
            'events' => 0,
            'heirlooms' => 0,
            'oral_sessions' => 0,
            'exhibitions' => 0,
            'ai_tasks' => 0,
            'todos' => 0,
            'unread_notifications' => 0,
            'memories' => 0,
        ];
        foreach ($families as $family) {
            $counts = $family['counts'] ?? [];
            foreach (['persons', 'archives', 'events', 'heirlooms', 'oral_sessions', 'exhibitions', 'ai_tasks'] as $key) {
                $stats[$key] += (int) ($counts[$key] ?? 0);
            }
        }
        $todos = self::todos($user);
        $stats['todos'] = (int) ($todos['counts']['total'] ?? 0);
        try {
            $stats['unread_notifications'] = NotificationService::unreadCount($userId);
        } catch (\Throwable) {
            $stats['unread_notifications'] = 0;
        }
        $stats['memories'] = $stats['persons'] + $stats['archives'] + $stats['events']
            + $stats['heirlooms'] + $stats['oral_sessions'] + $stats['exhibitions'];

        return [
            'stats' => $stats,
            'families' => $families,
            'memorials' => $memorials,
            'memory_items' => self::myMemory($user, 12),
            'archives' => self::myArchives($user, 10),
            'ai_tasks' => self::myAiWork($user, 10),
            'todos' => $todos,
            'notifications' => NotificationService::forUser($userId, true, 5),
        ];
    }

    /**
     * 我加入的家族（带可见资源统计）。
     * @param array<string,mixed> $user
     * @return list<array<string,mixed>>
     */
    public static function myFamilies(array $user): array
    {
        $out = [];
        foreach (FamilyService::forUser($user) as $family) {
            $familyId = (int) $family['id'];
            $role = (string) ($family['member_role'] ?? '');
            $family['counts'] = self::familyVisibleCounts($familyId, $role);
            $out[] = $family;
        }
        return $out;
    }

    /**
     * @return array<string,int>
     */
    private static function familyVisibleCounts(int $familyId, string $role): array
    {
        $roleParam = $role !== '' ? $role : null;
        $persons = (int) Db::value(
            'SELECT COUNT(*) FROM family_persons WHERE family_id = ? AND deleted_at IS NULL AND (' . Policy::personVisibilitySql($roleParam) . ')',
            [$familyId]
        );
        $archives = (int) Db::value(
            'SELECT COUNT(*) FROM archives WHERE family_id = ? AND deleted_at IS NULL AND (' . Policy::archiveVisibilitySql($roleParam) . ')',
            [$familyId]
        );
        $events = (int) Db::value(
            'SELECT COUNT(*) FROM family_events WHERE family_id = ? AND (' . Policy::eventVisibilitySql($roleParam) . ')',
            [$familyId]
        );
        $heirlooms = (int) Db::value(
            'SELECT COUNT(*) FROM family_heirlooms WHERE family_id = ? AND (' . Policy::heirloomVisibilitySql($roleParam) . ')',
            [$familyId]
        );
        // 口述历史、AI 任务属于家族内部工作数据，仅对家族成员统计；
        // 展馆仅统计当前角色可见范围（非 owner/admin 仅公开且已发布）。
        $oral = $role === '' ? 0 : (int) Db::value(
            "SELECT COUNT(*) FROM oral_history_sessions WHERE family_id = ? AND consent_status = 'granted'",
            [$familyId]
        );
        if (in_array($role, ['owner', 'admin'], true)) {
            $exhibitions = (int) Db::value('SELECT COUNT(*) FROM exhibitions WHERE family_id = ?', [$familyId]);
            $aiTasks = (int) Db::value('SELECT COUNT(*) FROM ai_workflows WHERE family_id = ?', [$familyId]);
        } else {
            $exhibitions = (int) Db::value(
                "SELECT COUNT(*) FROM exhibitions WHERE family_id = ? AND privacy = 'public' AND status = 'published'",
                [$familyId]
            );
            $aiTasks = 0;
        }
        return [
            'persons' => $persons,
            'archives' => $archives,
            'events' => $events,
            'heirlooms' => $heirlooms,
            'oral_sessions' => $oral,
            'exhibitions' => $exhibitions,
            'ai_tasks' => $aiTasks,
        ];
    }

    /** @param array<string,mixed> $user @return list<array<string,mixed>> */
    public static function myMemorials(array $user): array
    {
        return Memorial::forUser((int) ($user['id'] ?? 0));
    }

    /** @param array<string,mixed> $user @return list<array<string,mixed>> */
    public static function myArchives(array $user, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $out = [];
        foreach (FamilyService::forUser($user) as $family) {
            $familyId = (int) $family['id'];
            $result = ArchiveService::listArchives($user, $familyId, [
                'page' => 1,
                'per_page' => $limit,
            ]);
            foreach ($result['rows'] as $row) {
                $row['family_name'] = (string) $family['name'];
                $row['is_mine'] = (int) ($row['created_by'] ?? 0) === (int) ($user['id'] ?? 0);
                $out[] = $row;
            }
        }
        usort($out, static fn (array $a, array $b): int => (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));
        return array_slice($out, 0, $limit);
    }

    /**
     * 我创建/上传/参与整理的记忆条目（跨可访问家族）。
     * @param array<string,mixed> $user
     * @return list<array<string,mixed>>
     */
    public static function myMemory(array $user, int $limit = 50): array
    {
        $userId = (int) ($user['id'] ?? 0);
        $limit = max(1, min(100, $limit));
        if ($userId <= 0) {
            return [];
        }
        $items = [];
        foreach (FamilyService::forUser($user) as $family) {
            $familyId = (int) $family['id'];
            $familyName = (string) $family['name'];
            $role = (string) ($family['member_role'] ?? '');
            $roleParam = $role !== '' ? $role : null;

            $pRows = Db::fetchAll(
                'SELECT id, name, biography, created_at FROM family_persons
                 WHERE family_id = ? AND created_by = ? AND deleted_at IS NULL AND (' . Policy::personVisibilitySql($roleParam) . ')
                 ORDER BY id DESC LIMIT 20',
                [$familyId, $userId]
            );
            foreach ($pRows as $row) {
                $items[] = [
                    'type' => 'person',
                    'title' => (string) $row['name'],
                    'excerpt' => mb_substr((string) ($row['biography'] ?? ''), 0, 120),
                    'family_id' => $familyId,
                    'family_name' => $familyName,
                    'date' => (string) ($row['created_at'] ?? ''),
                    'url' => '/families/' . $familyId . '/persons/' . (int) $row['id'],
                ];
            }
            $aRows = Db::fetchAll(
                'SELECT id, title, description, event_date, created_at FROM archives
                 WHERE family_id = ? AND created_by = ? AND deleted_at IS NULL AND (' . Policy::archiveVisibilitySql($roleParam) . ')
                 ORDER BY id DESC LIMIT 20',
                [$familyId, $userId]
            );
            foreach ($aRows as $row) {
                $items[] = [
                    'type' => 'archive',
                    'title' => (string) $row['title'],
                    'excerpt' => mb_substr((string) ($row['description'] ?? ''), 0, 120),
                    'family_id' => $familyId,
                    'family_name' => $familyName,
                    'date' => (string) (($row['event_date'] ?? '') ?: ($row['created_at'] ?? '')),
                    'url' => '/archives/' . (int) $row['id'],
                ];
            }
            $eRows = Db::fetchAll(
                'SELECT id, title, description, event_date FROM family_events
                 WHERE family_id = ? AND created_by = ? AND (' . Policy::eventVisibilitySql($roleParam) . ')
                 ORDER BY event_date DESC, id DESC LIMIT 20',
                [$familyId, $userId]
            );
            foreach ($eRows as $row) {
                $items[] = [
                    'type' => 'event',
                    'title' => (string) $row['title'],
                    'excerpt' => mb_substr((string) ($row['description'] ?? ''), 0, 120),
                    'family_id' => $familyId,
                    'family_name' => $familyName,
                    'date' => (string) ($row['event_date'] ?? ''),
                    'url' => '/families/' . $familyId . '/timeline',
                ];
            }
            $hRows = Db::fetchAll(
                'SELECT id, name, story, era_label FROM family_heirlooms
                 WHERE family_id = ? AND created_by = ? AND (' . Policy::heirloomVisibilitySql($roleParam) . ')
                 ORDER BY id DESC LIMIT 20',
                [$familyId, $userId]
            );
            foreach ($hRows as $row) {
                $items[] = [
                    'type' => 'heirloom',
                    'title' => (string) $row['name'],
                    'excerpt' => mb_substr((string) ($row['story'] ?? ''), 0, 120),
                    'family_id' => $familyId,
                    'family_name' => $familyName,
                    'date' => (string) ($row['era_label'] ?? ''),
                    'url' => '/families/' . $familyId . '/heirlooms',
                ];
            }
            $xRows = Db::fetchAll(
                'SELECT id, title, description, created_at FROM exhibitions WHERE family_id = ? AND created_by = ? ORDER BY id DESC LIMIT 20',
                [$familyId, $userId]
            );
            foreach ($xRows as $row) {
                $items[] = [
                    'type' => 'exhibition',
                    'title' => (string) $row['title'],
                    'excerpt' => mb_substr((string) ($row['description'] ?? ''), 0, 120),
                    'family_id' => $familyId,
                    'family_name' => $familyName,
                    'date' => (string) ($row['created_at'] ?? ''),
                    'url' => '/exhibitions/' . (int) $row['id'],
                ];
            }
            $oRows = Db::fetchAll(
                "SELECT id, title, consent_status, created_at FROM oral_history_sessions
                 WHERE family_id = ? AND created_by = ? AND consent_status = 'granted' ORDER BY id DESC LIMIT 20",
                [$familyId, $userId]
            );
            foreach ($oRows as $row) {
                $items[] = [
                    'type' => 'oral',
                    'title' => (string) $row['title'],
                    'excerpt' => '口述历史（已授权）',
                    'family_id' => $familyId,
                    'family_name' => $familyName,
                    'date' => (string) ($row['created_at'] ?? ''),
                    'url' => '/families/' . $familyId . '/ai',
                ];
            }
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $b['date'], (string) $a['date']));
        return array_slice($items, 0, $limit);
    }

    /** @param array<string,mixed> $user @return list<array<string,mixed>> */
    public static function myAiWork(array $user, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $out = [];
        foreach (FamilyService::forUser($user) as $family) {
            $familyId = (int) $family['id'];
            foreach (AiWorkflowService::forFamily($familyId, $limit) as $row) {
                $row['family_id'] = $familyId;
                $row['family_name'] = (string) $family['name'];
                $out[] = $row;
            }
        }
        usort($out, static fn (array $a, array $b): int => (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));
        return array_slice($out, 0, $limit);
    }

    /**
     * 统一待办聚合（只读真实业务状态，保持原 /me/todos 字段兼容并扩展）。
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function todos(array $user): array
    {
        $userId = (int) ($user['id'] ?? 0);

        $managedFamilies = [];
        foreach (FamilyService::forUser($user) as $family) {
            $role = (string) ($family['member_role'] ?? '');
            if (in_array($role, ['owner', 'admin'], true)) {
                $managedFamilies[(int) $family['id']] = (string) $family['name'];
            }
        }

        $pendingRelationships = [];
        $pendingSubmissions = [];
        $pendingFacts = [];
        $pendingArchiveDeletions = [];
        $mergeCandidates = [];
        if ($managedFamilies !== []) {
            $familyIds = array_keys($managedFamilies);
            $placeholders = implode(',', array_fill(0, count($familyIds), '?'));
            $relRows = Db::fetchAll(
                "SELECT r.id, r.family_id, r.relationship_type, r.status, a.name AS person_a_name, b.name AS person_b_name
                 FROM person_relationships r
                 LEFT JOIN family_persons a ON a.id = r.person_a_id
                 LEFT JOIN family_persons b ON b.id = r.person_b_id
                 WHERE r.family_id IN ($placeholders) AND r.status = 'pending'
                 ORDER BY r.id DESC LIMIT 50",
                $familyIds
            );
            foreach ($relRows as $row) {
                $pendingRelationships[] = [
                    'id' => (int) $row['id'],
                    'family_id' => (int) $row['family_id'],
                    'family_name' => $managedFamilies[(int) $row['family_id']] ?? '',
                    'relationship_type' => (string) $row['relationship_type'],
                    'person_a_name' => (string) ($row['person_a_name'] ?? ''),
                    'person_b_name' => (string) ($row['person_b_name'] ?? ''),
                ];
            }

            $memorialRows = Db::fetchAll(
                "SELECT m.id, m.title, m.family_id FROM memorials m
                 WHERE m.family_id IN ($placeholders) AND m.status = 'active' ORDER BY m.id DESC LIMIT 50",
                $familyIds
            );
            foreach ($memorialRows as $memorial) {
                foreach (MemoryCollectionService::submissionsForMemorial((int) $memorial['id'], 'pending') as $sub) {
                    $pendingSubmissions[] = [
                        'id' => (int) $sub['id'],
                        'memorial_id' => (int) $memorial['id'],
                        'memorial_title' => (string) $memorial['title'],
                        'family_name' => $managedFamilies[(int) $memorial['family_id']] ?? '',
                        'title' => (string) ($sub['title'] ?? ''),
                        'contributor_name' => (string) ($sub['contributor_name'] ?? ''),
                    ];
                }
            }

            $factRows = Db::fetchAll(
                "SELECT id, family_id, fact_type, fact_content, person_id, created_at FROM memory_facts
                 WHERE family_id IN ($placeholders) AND verification_status = 'pending'
                 ORDER BY id DESC LIMIT 50",
                $familyIds
            );
            foreach ($factRows as $row) {
                $pendingFacts[] = [
                    'id' => (int) $row['id'],
                    'family_id' => (int) $row['family_id'],
                    'family_name' => $managedFamilies[(int) $row['family_id']] ?? '',
                    'fact_type' => (string) $row['fact_type'],
                    'fact_content' => mb_substr((string) $row['fact_content'], 0, 100),
                    'person_id' => (int) ($row['person_id'] ?? 0),
                    'created_at' => (string) $row['created_at'],
                ];
            }

            $deletionRows = Db::fetchAll(
                "SELECT id, family_id, title, created_at FROM archives
                 WHERE family_id IN ($placeholders) AND status = 'delete_requested'
                 ORDER BY id DESC LIMIT 50",
                $familyIds
            );
            foreach ($deletionRows as $row) {
                $pendingArchiveDeletions[] = [
                    'id' => (int) $row['id'],
                    'family_id' => (int) $row['family_id'],
                    'family_name' => $managedFamilies[(int) $row['family_id']] ?? '',
                    'title' => (string) $row['title'],
                    'created_at' => (string) $row['created_at'],
                ];
            }

            $candidateRows = Db::fetchAll(
                "SELECT c.id, c.family_id, c.person_id, c.candidate_person_id, c.reason,
                        p.full_name AS person_name, cp.full_name AS candidate_name
                 FROM person_merge_candidates c
                 JOIN persons p ON p.id = c.person_id
                 JOIN persons cp ON cp.id = c.candidate_person_id
                 WHERE c.family_id IN ($placeholders) AND c.status = 'pending'
                 ORDER BY c.id DESC LIMIT 50",
                $familyIds
            );
            foreach ($candidateRows as $row) {
                $mergeCandidates[] = [
                    'id' => (int) $row['id'],
                    'family_id' => (int) $row['family_id'],
                    'family_name' => $managedFamilies[(int) $row['family_id']] ?? '',
                    'person_name' => (string) $row['person_name'],
                    'candidate_name' => (string) $row['candidate_name'],
                    'reason' => (string) $row['reason'],
                ];
            }
        }

        $email = strtolower(trim((string) ($user['email'] ?? '')));
        $invites = $email === '' ? [] : Db::fetchAll(
            "SELECT i.id, i.family_id, i.role, f.name AS family_name
             FROM family_invitations i JOIN families f ON f.id = i.family_id
             WHERE i.status = 'pending' AND i.email <> '' AND LOWER(i.email) = ?
             ORDER BY i.id DESC LIMIT 50",
            [$email]
        );
        $pendingInvitations = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'family_id' => (int) $row['family_id'],
            'family_name' => (string) $row['family_name'],
            'role' => (string) $row['role'],
        ], $invites);

        $draftMemorials = [];
        foreach (Memorial::forUser($userId) as $memorial) {
            if ((string) ($memorial['status'] ?? '') === 'draft') {
                $draftMemorials[] = [
                    'id' => (int) $memorial['id'],
                    'slug' => (string) ($memorial['slug'] ?? ''),
                    'title' => (string) ($memorial['title'] ?? ''),
                ];
            }
        }

        $counts = [
            'pending_relationships' => count($pendingRelationships),
            'pending_submissions' => count($pendingSubmissions),
            'pending_invitations' => count($pendingInvitations),
            'draft_memorials' => count($draftMemorials),
            'pending_facts' => count($pendingFacts),
            'pending_archive_deletions' => count($pendingArchiveDeletions),
            'merge_candidates' => count($mergeCandidates),
        ];
        $counts['total'] = array_sum($counts);

        return [
            'pending_relationships' => $pendingRelationships,
            'pending_submissions' => $pendingSubmissions,
            'pending_invitations' => $pendingInvitations,
            'draft_memorials' => $draftMemorials,
            'pending_facts' => $pendingFacts,
            'pending_archive_deletions' => $pendingArchiveDeletions,
            'merge_candidates' => $mergeCandidates,
            'counts' => $counts,
        ];
    }
}
