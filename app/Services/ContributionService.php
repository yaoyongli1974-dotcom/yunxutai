<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\Policy;

/**
 * v3.2.0 阶段 4：家族建设贡献记录。
 *
 * 与安全审计 audit_logs 分离：贡献记录用于让成员查看自己合法参与建设的记忆资产，
 * 不记录私密资源标题，不提供公开排行榜；查询时逐条按当前权限过滤资源可见性。
 */
final class ContributionService
{
    public const TYPE_LABELS = [
        'person.create' => '创建人物',
        'person.update' => '完善人物资料',
        'relationship.submit' => '提交亲属关系',
        'relationship.review' => '审核亲属关系',
        'person.merge' => '合并重复人物',
        'archive.create' => '创建档案',
        'archive.link' => '关联档案资料',
        'archive.update' => '完善档案资料',
        'event.create' => '记录历史事件',
        'ai.workflow' => '发起 AI 整理',
        'ai.fact.review' => '审核 AI 事实',
        'ai.fact.dispute' => '提出事实异议',
        'ai.fact.promote' => '事实写入时间轴',
        'oral.create' => '创建口述历史',
        'oral.segment' => '补充口述片段',
        'oral.review' => '审核口述片段',
        'exhibition.create' => '创建数字展馆',
    ];

    /**
     * @param array<string,mixed>|null $user
     */
    public static function record(
        ?array $user,
        int $familyId,
        string $type,
        string $resourceType,
        ?int $resourceId = null,
        string $status = 'confirmed',
        ?string $note = null
    ): void {
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0 || $familyId <= 0) {
            return;
        }
        if (!in_array($status, ['pending', 'confirmed', 'rejected'], true)) {
            $status = 'confirmed';
        }
        Db::insert('family_contributions', [
            'family_id' => $familyId,
            'user_id' => $userId,
            'contribution_type' => mb_substr($type, 0, 40),
            'resource_type' => mb_substr($resourceType, 0, 40),
            'resource_id' => $resourceId,
            'review_status' => $status,
            'result_note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null,
        ]);
    }

    /**
     * 当前用户自己的贡献记录（仅当前仍为成员且资源当前仍可见的记录）。
     *
     * @param array<string,mixed> $user
     * @return list<array<string,mixed>>
     */
    public static function forUser(array $user, int $limit = 50): array
    {
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $rows = Db::fetchAll(
            'SELECT c.*, f.name AS family_name
             FROM family_contributions c
             JOIN families f ON f.id = c.family_id AND f.status = ?
             WHERE c.user_id = ?
             ORDER BY c.id DESC LIMIT ' . $limit,
            ['active', $userId]
        );
        $out = [];
        foreach ($rows as $row) {
            $familyId = (int) $row['family_id'];
            if (Policy::familyRole($familyId, $userId) === null) {
                continue;
            }
            $resolved = self::resolveResource($user, $familyId, (string) $row['resource_type'], (int) ($row['resource_id'] ?? 0));
            if ($resolved === null) {
                continue;
            }
            $out[] = [
                'id' => (int) $row['id'],
                'family_id' => $familyId,
                'family_name' => (string) $row['family_name'],
                'contribution_type' => (string) $row['contribution_type'],
                'type_label' => self::TYPE_LABELS[(string) $row['contribution_type']] ?? (string) $row['contribution_type'],
                'resource_type' => (string) $row['resource_type'],
                'resource_id' => (int) ($row['resource_id'] ?? 0),
                'resource_title' => $resolved['title'],
                'resource_url' => $resolved['url'],
                'review_status' => (string) $row['review_status'],
                'result_note' => $row['result_note'],
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $user
     * @return array{title:string,url:string}|null
     */
    private static function resolveResource(array $user, int $familyId, string $type, int $id): ?array
    {
        $userId = (int) ($user['id'] ?? 0);
        switch ($type) {
            case 'person':
                $p = FamilyPersonService::getVisible($user, $id);
                return $p !== null && (int) $p['family_id'] === $familyId
                    ? ['title' => (string) $p['name'], 'url' => '/families/' . $familyId . '/persons/' . $id]
                    : null;
            case 'archive':
                $a = ArchiveService::getVisible($user, $id);
                return $a !== null && (int) $a['family_id'] === $familyId
                    ? ['title' => (string) $a['title'], 'url' => '/archives/' . $id]
                    : null;
            case 'event':
                $e = Db::fetch('SELECT * FROM family_events WHERE id = ? AND family_id = ? LIMIT 1', [$id, $familyId]);
                if ($e === null || FamilyTimelineService::event($user, $id) === null) {
                    return null;
                }
                return ['title' => (string) $e['title'], 'url' => '/families/' . $familyId . '/timeline'];
            case 'exhibition':
                $x = ExhibitionService::visible($user, $id);
                return $x !== null && (int) $x['family_id'] === $familyId
                    ? ['title' => (string) $x['title'], 'url' => '/exhibitions/' . $id]
                    : null;
            case 'oral_session':
                $s = Db::fetch('SELECT * FROM oral_history_sessions WHERE id = ? AND family_id = ? LIMIT 1', [$id, $familyId]);
                if ($s === null || Policy::familyRole($familyId, $userId) === null) {
                    return null;
                }
                return ['title' => (string) $s['title'], 'url' => '/families/' . $familyId . '/ai'];
            case 'memory_fact':
                $f = Db::fetch('SELECT fact_content FROM memory_facts WHERE id = ? AND family_id = ? LIMIT 1', [$id, $familyId]);
                if ($f === null || Policy::familyRole($familyId, $userId) === null) {
                    return null;
                }
                return ['title' => mb_substr((string) $f['fact_content'], 0, 60), 'url' => '/families/' . $familyId . '/ai'];
            case 'relationship':
                return Policy::familyRole($familyId, $userId) !== null
                    ? ['title' => '亲属关系记录', 'url' => '/families/' . $familyId . '/genealogy']
                    : null;
            default:
                return Policy::familyRole($familyId, $userId) !== null
                    ? ['title' => '家族资料', 'url' => '/families/' . $familyId]
                    : null;
        }
    }
}
