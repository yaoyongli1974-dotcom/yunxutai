<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * 家族谱系服务（阶段 C）。所有写操作统一经 Policy，Web 与 API 共用。
 * 关系方向以 person_a_id 的视角定义，反向关系由 RELATION_TYPES 统一映射，不由前端猜测。
 */
final class GenealogyService
{
    public const RELATION_TYPES = [
        'parent' => ['label' => '父母', 'inverse' => 'child', 'lineage' => true, 'bidirectional' => false],
        'child' => ['label' => '子女', 'inverse' => 'parent', 'lineage' => true, 'bidirectional' => false],
        'spouse' => ['label' => '配偶', 'inverse' => 'spouse', 'lineage' => false, 'bidirectional' => true],
        'sibling' => ['label' => '兄弟姐妹', 'inverse' => 'sibling', 'lineage' => false, 'bidirectional' => true],
        'adoptive_parent' => ['label' => '养父母', 'inverse' => 'adoptive_child', 'lineage' => true, 'bidirectional' => false],
        'adoptive_child' => ['label' => '养子女', 'inverse' => 'adoptive_parent', 'lineage' => true, 'bidirectional' => false],
        'step_parent' => ['label' => '继父母', 'inverse' => 'step_child', 'lineage' => true, 'bidirectional' => false],
        'step_child' => ['label' => '继子女', 'inverse' => 'step_parent', 'lineage' => true, 'bidirectional' => false],
        'other' => ['label' => '其他亲属', 'inverse' => 'other', 'lineage' => false, 'bidirectional' => true],
    ];

    public const ACTIVE_STATUSES = ['pending', 'confirmed', 'disputed'];

    /** @param array<string,mixed> $user */
    private static function family(array $user, int $familyId, string $capability): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require($capability, ['family_id' => $familyId, 'family' => $family], $user);
        return $family;
    }

    private static function person(int $familyId, int $personId): array
    {
        $person = Db::fetch(
            'SELECT * FROM family_persons WHERE id = ? AND family_id = ? AND deleted_at IS NULL LIMIT 1',
            [$personId, $familyId]
        );
        if ($person === null) {
            throw new HttpException(404, '人物不存在');
        }
        return $person;
    }

    /**
     * 提交关系候选：永不直接成为正式关系，必须经审核。
     * @param array<string,mixed> $user
     */
    public static function submit(array $user, int $familyId, int $a, int $b, string $type, ?string $note = null): int
    {
        self::family($user, $familyId, 'relationship.submit');
        if (!isset(self::RELATION_TYPES[$type])) {
            throw new HttpException(422, '关系类型不合法');
        }
        if ($a <= 0 || $b <= 0 || $a === $b) {
            throw new HttpException(422, '关系不能指向同一个人');
        }
        self::person($familyId, $a);
        self::person($familyId, $b);

        $exists = (int) Db::value(
            'SELECT COUNT(*) FROM person_relationships WHERE family_id = ? AND person_a_id = ? AND person_b_id = ?
             AND relationship_type = ? AND status IN (\'pending\',\'confirmed\',\'disputed\')',
            [$familyId, $a, $b, $type]
        );
        if ($exists > 0) {
            throw new HttpException(409, '该关系已存在或正在审核');
        }
        if (self::RELATION_TYPES[$type]['lineage'] && self::wouldCycle($familyId, $a, $b, $type, 0)) {
            throw new HttpException(422, '该关系会形成血缘循环');
        }

        $id = Db::insert('person_relationships', [
            'family_id' => $familyId,
            'person_a_id' => $a,
            'person_b_id' => $b,
            'relationship_type' => $type,
            'direction' => self::RELATION_TYPES[$type]['bidirectional'] ? 'bidirectional' : 'a_to_b',
            'status' => 'pending',
            'source_type' => 'user_input',
            'note' => $note !== null ? mb_substr(trim($note), 0, 255) : null,
            'submitted_by' => (int) $user['id'],
        ]);
        Audit::log('relationship.submit', 'family', $familyId, [
            'relationship_id' => $id, 'person_a_id' => $a, 'person_b_id' => $b, 'type' => $type,
        ], (int) $user['id']);
        ContributionService::record($user, $familyId, 'relationship.submit', 'relationship', $id, 'pending');
        return $id;
    }

    /** 审核关系：只有 owner/admin 可确认；确认前再次检查血缘循环。 */
    public static function review(array $user, int $familyId, int $relationId, string $status): void
    {
        self::family($user, $familyId, 'relationship.review');
        if (!in_array($status, ['confirmed', 'disputed', 'rejected'], true)) {
            throw new HttpException(422, '审核结果不合法');
        }
        $relation = self::relation($familyId, $relationId);
        if (!in_array((string) $relation['status'], ['pending', 'disputed'], true)) {
            throw new HttpException(409, '该关系已处理');
        }
        if ($status === 'confirmed' && self::RELATION_TYPES[(string) $relation['relationship_type']]['lineage']
            && self::wouldCycle(
                $familyId,
                (int) $relation['person_a_id'],
                (int) $relation['person_b_id'],
                (string) $relation['relationship_type'],
                $relationId
            )) {
            throw new HttpException(422, '该关系会形成血缘循环');
        }
        Db::update('person_relationships', [
            'status' => $status,
            'reviewed_by' => (int) $user['id'],
            'reviewed_at' => date('Y-m-d H:i:s'),
        ], 'id = ? AND family_id = ?', [$relationId, $familyId]);
        Audit::log('relationship.review', 'family', $familyId, [
            'relationship_id' => $relationId, 'status' => $status,
        ], (int) $user['id']);
        ContributionService::record($user, $familyId, 'relationship.review', 'relationship', $relationId);
    }

    /** 撤销关系：审核者或提交者可撤销，撤销后不再出现在谱系中。 */
    public static function revoke(array $user, int $familyId, int $relationId): void
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        $relation = self::relation($familyId, $relationId);
        $isSubmitter = (int) $relation['submitted_by'] === (int) ($user['id'] ?? 0);
        if (!in_array($role, ['owner', 'admin'], true) && !$isSubmitter) {
            throw new HttpException(404, '关系不存在或无权操作');
        }
        Db::update('person_relationships', ['status' => 'revoked'], 'id = ? AND family_id = ?', [$relationId, $familyId]);
        Audit::log('relationship.revoke', 'family', $familyId, ['relationship_id' => $relationId], (int) $user['id']);
    }

    /** 争议说明：只允许家族管理员标记争议，记录进入审计。 */
    public static function dispute(array $user, int $familyId, int $relationId, string $reason): void
    {
        self::review($user, $familyId, $relationId, 'disputed');
        Audit::log('relationship.dispute', 'family', $familyId, [
            'relationship_id' => $relationId, 'reason' => mb_substr(trim($reason), 0, 255),
        ], (int) $user['id']);
    }

    /**
     * @param array<string,mixed> $user
     * @return list<array<string,mixed>>
     */
    public static function relations(array $user, int $familyId): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }
        $rows = Db::fetchAll(
            'SELECT r.*, pa.name AS person_a_name, pb.name AS person_b_name
             FROM person_relationships r
             JOIN family_persons pa ON pa.id = r.person_a_id
             JOIN family_persons pb ON pb.id = r.person_b_id
             WHERE r.family_id = ? AND pa.deleted_at IS NULL AND pb.deleted_at IS NULL
             ORDER BY r.id LIMIT 500',
            [$familyId]
        );
        $role = Policy::familyRole($familyId, isset($user['id']) ? (int) $user['id'] : null);
        $privileged = in_array($role, ['owner', 'admin'], true);
        return array_values(array_filter($rows, static function (array $row) use ($privileged, $user): bool {
            if (in_array((string) $row['status'], ['rejected', 'revoked'], true) && !$privileged) {
                return false;
            }
            $userId = isset($user['id']) ? (int) $user['id'] : null;
            return Policy::canViewResource('person', (int) $row['person_a_id'], $userId)
                && Policy::canViewResource('person', (int) $row['person_b_id'], $userId);
        }));
    }

    /**
     * 谱系按需加载：只返回当前用户可见的人物与已确认关系，限制单次节点数。
     * @param array<string,mixed> $user
     * @return array{persons:list<array<string,mixed>>,relations:list<array<string,mixed>>,truncated:bool}
     */
    public static function tree(array $user, int $familyId, int $centerId = 0, int $depth = 2): array
    {
        $relations = self::relations($user, $familyId);
        $confirmed = array_values(array_filter($relations, static fn (array $r): bool => $r['status'] === 'confirmed'));
        $persons = Db::fetchAll(
            'SELECT id, name, gender, birth_date, death_date, privacy, verification_status
             FROM family_persons WHERE family_id = ? AND deleted_at IS NULL ORDER BY id LIMIT 500',
            [$familyId]
        );
        $visible = [];
        foreach ($persons as $person) {
            if (Policy::canViewResource('person', (int) $person['id'], isset($user['id']) ? (int) $user['id'] : null)) {
                $visible[$person['id']] = $person;
            }
        }
        $confirmed = array_values(array_filter($confirmed, static fn (array $r): bool =>
            isset($visible[(int) $r['person_a_id']], $visible[(int) $r['person_b_id']])));

        $depth = max(1, min(4, $depth));
        if ($centerId > 0 && isset($visible[$centerId])) {
            $adjacent = [];
            foreach ($confirmed as $r) {
                $adjacent[$r['person_a_id']][] = $r['person_b_id'];
                $adjacent[$r['person_b_id']][] = $r['person_a_id'];
            }
            $seen = [$centerId => 0];
            $queue = [$centerId];
            while ($queue !== []) {
                $current = array_shift($queue);
                if ($seen[$current] >= $depth) {
                    continue;
                }
                foreach ($adjacent[$current] ?? [] as $next) {
                    if (!isset($seen[$next])) {
                        $seen[$next] = $seen[$current] + 1;
                        $queue[] = $next;
                    }
                }
            }
            $visible = array_intersect_key($visible, $seen);
            $confirmed = array_values(array_filter($confirmed, static fn (array $r): bool =>
                isset($visible[(int) $r['person_a_id']], $visible[(int) $r['person_b_id']])));
        }

        $truncated = count($visible) >= 500;
        if ($truncated) {
            $visible = array_slice($visible, 0, 200, true);
            $ids = array_keys($visible);
            $confirmed = array_values(array_filter($confirmed, static fn (array $r): bool =>
                in_array((int) $r['person_a_id'], $ids, true) && in_array((int) $r['person_b_id'], $ids, true)));
        }
        return ['persons' => array_values($visible), 'relations' => $confirmed, 'truncated' => $truncated];
    }

    /** @param array<string,mixed> $user */
    public static function createBranch(array $user, int $familyId, string $name, ?int $parentId): int
    {
        self::family($user, $familyId, 'person.edit');
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 190) {
            throw new HttpException(422, '支系名称不合法');
        }
        if ($parentId !== null && (int) Db::value(
            'SELECT COUNT(*) FROM family_branches WHERE id = ? AND family_id = ?', [$parentId, $familyId]
        ) === 0) {
            throw new HttpException(404, '上级支系不存在');
        }
        $id = Db::insert('family_branches', [
            'family_id' => $familyId, 'parent_branch_id' => $parentId, 'name' => $name,
        ]);
        Audit::log('branch.create', 'family', $familyId, ['branch_id' => $id], (int) $user['id']);
        return $id;
    }

    /** @return list<array<string,mixed>> */
    public static function branches(array $user, int $familyId): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }
        return Db::fetchAll('SELECT * FROM family_branches WHERE family_id = ? ORDER BY id', [$familyId]);
    }

    /** @param array<string,mixed> $user */
    public static function updateBranch(array $user, int $familyId, int $branchId, string $name, ?int $parentId): void
    {
        self::family($user, $familyId, 'person.edit');
        $branch = Db::fetch(
            'SELECT * FROM family_branches WHERE id = ? AND family_id = ? LIMIT 1',
            [$branchId, $familyId]
        );
        if ($branch === null) {
            throw new HttpException(404, '支系不存在');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 190) {
            throw new HttpException(422, '支系名称不合法');
        }
        if ($parentId === $branchId) {
            throw new HttpException(422, '上级支系不能是自身');
        }
        if ($parentId !== null && (int) Db::value(
            'SELECT COUNT(*) FROM family_branches WHERE id = ? AND family_id = ?', [$parentId, $familyId]
        ) === 0) {
            throw new HttpException(404, '上级支系不存在');
        }
        Db::update('family_branches', ['name' => $name, 'parent_branch_id' => $parentId], 'id = ? AND family_id = ?', [$branchId, $familyId]);
        Audit::log('branch.update', 'family', $familyId, ['branch_id' => $branchId], (int) $user['id']);
    }

    /**
     * 删除支系：先解除成员与子支系的引用（子支系 parent 置空），再删除支系本身。
     * 人物档案不删除，仅脱离支系归属。
     * @param array<string,mixed> $user
     */
    public static function deleteBranch(array $user, int $familyId, int $branchId): void
    {
        self::family($user, $familyId, 'person.edit');
        $branch = Db::fetch(
            'SELECT id FROM family_branches WHERE id = ? AND family_id = ? LIMIT 1',
            [$branchId, $familyId]
        );
        if ($branch === null) {
            throw new HttpException(404, '支系不存在');
        }
        Db::transaction(static function () use ($familyId, $branchId): void {
            Db::query('UPDATE family_branches SET parent_branch_id = NULL WHERE parent_branch_id = ? AND family_id = ?', [$branchId, $familyId]);
            Db::query('DELETE FROM person_branch_members WHERE branch_id = ? AND family_id = ?', [$branchId, $familyId]);
            Db::query('DELETE FROM family_branches WHERE id = ? AND family_id = ?', [$branchId, $familyId]);
        });
        Audit::log('branch.delete', 'family', $familyId, ['branch_id' => $branchId], (int) $user['id']);
    }

    /** @param array<string,mixed> $user */
    public static function assignBranch(array $user, int $familyId, int $personId, int $branchId): void
    {
        self::family($user, $familyId, 'person.edit');
        self::person($familyId, $personId);
        if ((int) Db::value('SELECT COUNT(*) FROM family_branches WHERE id = ? AND family_id = ?', [$branchId, $familyId]) === 0) {
            throw new HttpException(404, '支系不存在');
        }
        Db::query(
            'INSERT IGNORE INTO person_branch_members (family_id, person_id, branch_id, created_by) VALUES (?,?,?,?)',
            [$familyId, $personId, $branchId, (int) $user['id']]
        );
        Audit::log('branch.assign', 'person', $personId, ['family_id' => $familyId, 'branch_id' => $branchId], (int) $user['id']);
    }

    /**
     * 人物合并：保留主人物与原记录，迁移关联并写入合并日志；被合并人物软删除，不丢档案/馆关联。
     * @param array<string,mixed> $user
     */
    public static function mergePersons(array $user, int $familyId, int $primaryId, int $duplicateId): void
    {
        self::family($user, $familyId, 'person.merge');
        if ($primaryId === $duplicateId) {
            throw new HttpException(422, '请选择两个不同的人物');
        }
        $primary = self::person($familyId, $primaryId);
        $duplicate = self::person($familyId, $duplicateId);
        if ((int) Db::value('SELECT COUNT(*) FROM person_merge_log WHERE duplicate_id = ?', [$duplicateId]) > 0) {
            throw new HttpException(409, '该人物已合并');
        }
        $personIds = array_values(array_filter([(int) ($primary['person_id'] ?? 0), (int) ($duplicate['person_id'] ?? 0)]));
        foreach ($personIds as $sharedPersonId) {
            $otherFamily = (int) Db::value(
                'SELECT COUNT(*) FROM family_persons WHERE person_id = ? AND family_id <> ? AND deleted_at IS NULL',
                [$sharedPersonId, $familyId]
            );
            if ($otherFamily > 0) {
                throw new HttpException(409, '该人物身份被其他家族共享，合并前请先处理跨家族引用');
            }
        }
        $pre = self::captureMergeState($familyId, $primaryId, $duplicateId);
        $mergeLogId = 0;
        Db::transaction(static function () use ($familyId, $primaryId, $duplicateId, $user, $personIds, $pre, &$mergeLogId): void {
            // 行锁防止并发合并/撤销同一对人物
            Db::fetch('SELECT id FROM family_persons WHERE id IN (?, ?) AND family_id = ? ORDER BY id FOR UPDATE', [$primaryId, $duplicateId, $familyId]);
            if ((int) Db::value('SELECT COUNT(*) FROM person_merge_log WHERE duplicate_id = ? FOR UPDATE', [$duplicateId]) > 0) {
                throw new HttpException(409, '该人物已合并');
            }
            Db::query(
                'UPDATE IGNORE person_memorial_links SET person_id = ? WHERE person_id = ? AND family_id = ?',
                [$primaryId, $duplicateId, $familyId]
            );
            Db::query('DELETE FROM person_memorial_links WHERE person_id = ? AND family_id = ?', [$duplicateId, $familyId]);
            Db::query(
                'UPDATE IGNORE person_branch_members SET person_id = ? WHERE person_id = ? AND family_id = ?',
                [$primaryId, $duplicateId, $familyId]
            );
            Db::query('DELETE FROM person_branch_members WHERE person_id = ? AND family_id = ?', [$duplicateId, $familyId]);
            // 档案人物关联（archive_person_links 无 family_id，经 archives 限定本家族）
            Db::query(
                'UPDATE IGNORE archive_person_links apl
                 INNER JOIN archives a ON a.id = apl.archive_id
                 SET apl.person_id = ?
                 WHERE apl.person_id = ? AND a.family_id = ?',
                [$primaryId, $duplicateId, $familyId]
            );
            Db::query(
                'DELETE apl FROM archive_person_links apl
                 INNER JOIN archives a ON a.id = apl.archive_id
                 WHERE apl.person_id = ? AND a.family_id = ?',
                [$duplicateId, $familyId]
            );
            // 照片标注与记忆事实、口述采访人物：直接改指主人物
            Db::query(
                'UPDATE archive_photo_tags SET person_id = ? WHERE person_id = ? AND family_id = ?',
                [$primaryId, $duplicateId, $familyId]
            );
            Db::query(
                'UPDATE memory_facts SET person_id = ? WHERE person_id = ? AND family_id = ?',
                [$primaryId, $duplicateId, $familyId]
            );
            Db::query(
                'UPDATE oral_history_sessions SET interviewee_person_id = ? WHERE interviewee_person_id = ? AND family_id = ?',
                [$primaryId, $duplicateId, $familyId]
            );
            // v3.2 阶段 3：口述会话多人物关联（唯一键 session_id+person_id）
            $oralMultiExists = (int) Db::value(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                ['oral_history_session_persons']
            ) > 0;
            if ($oralMultiExists) {
                Db::query(
                    'UPDATE IGNORE oral_history_session_persons SET person_id = ? WHERE person_id = ? AND family_id = ?',
                    [$primaryId, $duplicateId, $familyId]
                );
                Db::query('DELETE FROM oral_history_session_persons WHERE person_id = ? AND family_id = ?', [$duplicateId, $familyId]);
            }
            // memory_facts 的 subject 指向（subject_type='person' 时）一并迁移
            Db::query(
                "UPDATE memory_facts SET subject_id = ? WHERE subject_type = 'person' AND subject_id = ? AND family_id = ?",
                [$primaryId, $duplicateId, $familyId]
            );
            // 家族事件人物（唯一键 event_id + person_id，无 family_id，经 family_events 限定）
            Db::query(
                'UPDATE IGNORE family_event_persons fep
                 INNER JOIN family_events e ON e.id = fep.event_id
                 SET fep.person_id = ?
                 WHERE fep.person_id = ? AND e.family_id = ?',
                [$primaryId, $duplicateId, $familyId]
            );
            Db::query(
                'DELETE fep FROM family_event_persons fep
                 INNER JOIN family_events e ON e.id = fep.event_id
                 WHERE fep.person_id = ? AND e.family_id = ?',
                [$duplicateId, $familyId]
            );
            Db::query(
                'UPDATE person_relationships SET person_a_id = ? WHERE person_a_id = ? AND family_id = ?',
                [$primaryId, $duplicateId, $familyId]
            );
            Db::query(
                'UPDATE person_relationships SET person_b_id = ? WHERE person_b_id = ? AND family_id = ?',
                [$primaryId, $duplicateId, $familyId]
            );
            Db::query('DELETE FROM person_relationships WHERE person_a_id = person_b_id');
            Db::query(
                'DELETE r1 FROM person_relationships r1 JOIN person_relationships r2
                 ON r2.id < r1.id AND r2.family_id = r1.family_id AND r2.person_a_id = r1.person_a_id
                 AND r2.person_b_id = r1.person_b_id AND r2.relationship_type = r1.relationship_type
                 WHERE r1.family_id = ? AND (r1.person_a_id = ? OR r1.person_b_id = ?)',
                [$familyId, $primaryId, $primaryId]
            );
            if (count($personIds) === 2 && $personIds[0] !== $personIds[1]) {
                $a = $personIds[0];
                $b = $personIds[1];
                Db::query(
                    "UPDATE person_merge_candidates SET status = 'merged', reviewed_at = ?, reviewed_by = ?
                     WHERE family_id = ? AND status = 'pending'
                       AND ((person_id = ? AND candidate_person_id = ?) OR (person_id = ? AND candidate_person_id = ?))",
                    [date('Y-m-d H:i:s'), (int) $user['id'], $familyId, $a, $b, $b, $a]
                );
            }
            Db::update(
                'family_persons',
                ['deleted_at' => date('Y-m-d H:i:s'), 'privacy' => 'private', 'verification_status' => 'none'],
                'id = ? AND family_id = ?',
                [$duplicateId, $familyId]
            );
            $post = self::captureMergeState($familyId, $primaryId, $duplicateId);
            $mergeLogId = Db::insert('person_merge_log', [
                'family_id' => $familyId, 'primary_id' => $primaryId, 'duplicate_id' => $duplicateId,
                'created_by' => (int) $user['id'],
                'snapshot_json' => json_encode(['pre' => $pre, 'post' => $post], JSON_UNESCAPED_UNICODE),
                'status' => 'merged',
            ]);
        });
        // 姓名属于个人信息：只保留摘要哈希，审计仍可关联到具体人物 ID。
        Audit::log('person.merge', 'person', $primaryId, [
            'family_id' => $familyId, 'duplicate_id' => $duplicateId,
            'duplicate_name_hash' => hash('sha256', (string) $duplicate['name']),
            'primary_name_hash' => hash('sha256', (string) $primary['name']),
        ], (int) $user['id']);
        ContributionService::record($user, $familyId, 'person.merge', 'person', $primaryId);
        Policy::clearCache();
    }

    /**
     * 合并操作前的完整现场快照：人物行、受影响的关联表行、候选状态。
     * 合并事务内再采集一次 post 状态，供撤销前做冲突检测。
     *
     * @return array<string,mixed>
     */
    private static function captureMergeState(int $familyId, int $primaryId, int $duplicateId): array
    {
        $familyPersons = Db::fetchAll(
            'SELECT * FROM family_persons WHERE family_id = ? AND id IN (?, ?) ORDER BY id',
            [$familyId, $primaryId, $duplicateId]
        );
        $tables = [
            'person_memorial_links' => Db::fetchAll(
                'SELECT * FROM person_memorial_links WHERE family_id = ? AND person_id IN (?, ?) ORDER BY id',
                [$familyId, $primaryId, $duplicateId]
            ),
            'person_branch_members' => Db::fetchAll(
                'SELECT * FROM person_branch_members WHERE family_id = ? AND person_id IN (?, ?) ORDER BY id',
                [$familyId, $primaryId, $duplicateId]
            ),
            'archive_person_links' => Db::fetchAll(
                'SELECT apl.* FROM archive_person_links apl
                 INNER JOIN archives a ON a.id = apl.archive_id
                 WHERE a.family_id = ? AND apl.person_id IN (?, ?)
                 ORDER BY apl.archive_id, apl.person_id',
                [$familyId, $primaryId, $duplicateId]
            ),
            'archive_photo_tags' => Db::fetchAll(
                'SELECT * FROM archive_photo_tags WHERE family_id = ? AND person_id IN (?, ?) ORDER BY id',
                [$familyId, $primaryId, $duplicateId]
            ),
            'memory_facts' => Db::fetchAll(
                'SELECT * FROM memory_facts WHERE family_id = ? AND person_id IN (?, ?) ORDER BY id',
                [$familyId, $primaryId, $duplicateId]
            ),
            'oral_history_sessions' => Db::fetchAll(
                'SELECT * FROM oral_history_sessions WHERE family_id = ? AND interviewee_person_id IN (?, ?) ORDER BY id',
                [$familyId, $primaryId, $duplicateId]
            ),
            'family_event_persons' => Db::fetchAll(
                'SELECT fep.* FROM family_event_persons fep
                 INNER JOIN family_events e ON e.id = fep.event_id
                 WHERE e.family_id = ? AND fep.person_id IN (?, ?)
                 ORDER BY fep.id',
                [$familyId, $primaryId, $duplicateId]
            ),
            'person_relationships' => Db::fetchAll(
                'SELECT * FROM person_relationships
                 WHERE family_id = ? AND (person_a_id IN (?, ?) OR person_b_id IN (?, ?))
                 ORDER BY id',
                [$familyId, $primaryId, $duplicateId, $primaryId, $duplicateId]
            ),
        ];
        $oralMulti = (int) Db::value(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['oral_history_session_persons']
        ) > 0;
        if ($oralMulti) {
            $tables['oral_history_session_persons'] = Db::fetchAll(
                'SELECT * FROM oral_history_session_persons WHERE family_id = ? AND person_id IN (?, ?) ORDER BY id',
                [$familyId, $primaryId, $duplicateId]
            );
        }
        $personIds = [];
        foreach ($familyPersons as $row) {
            if (!empty($row['person_id'])) {
                $personIds[] = (int) $row['person_id'];
            }
        }
        $personIds = array_values(array_unique($personIds));
        $candidates = [];
        if ($personIds !== []) {
            $placeholders = implode(',', array_fill(0, count($personIds), '?'));
            $candidates = Db::fetchAll(
                "SELECT * FROM person_merge_candidates
                 WHERE family_id = ? AND (person_id IN ($placeholders) OR candidate_person_id IN ($placeholders))
                 ORDER BY id",
                array_merge([$familyId], $personIds, $personIds)
            );
        }
        return ['family_persons' => $familyPersons, 'tables' => $tables, 'candidates' => $candidates];
    }

    /**
     * 撤销人物合并：仅 owner/admin，且当前数据必须与合并后快照完全一致，否则拒绝自动处理。
     * @param array<string,mixed> $user
     */
    public static function restoreMerge(array $user, int $familyId, int $mergeLogId): void
    {
        $family = self::family($user, $familyId, 'person.merge');
        $log = Db::fetch(
            'SELECT * FROM person_merge_log WHERE id = ? AND family_id = ? LIMIT 1',
            [$mergeLogId, $familyId]
        );
        if ($log === null) {
            throw new HttpException(404, '合并记录不存在');
        }
        if ((string) ($log['status'] ?? 'merged') !== 'merged') {
            throw new HttpException(409, '该合并记录已撤销');
        }
        $primaryId = (int) $log['primary_id'];
        $duplicateId = (int) $log['duplicate_id'];
        $snapshot = json_decode((string) ($log['snapshot_json'] ?? ''), true);
        if (!is_array($snapshot) || !isset($snapshot['pre']['family_persons'], $snapshot['post']['family_persons'])) {
            throw new HttpException(409, '合并记录缺少可验证快照，无法自动撤销');
        }
        Db::transaction(static function () use ($mergeLogId, $familyId, $primaryId, $duplicateId): void {
            Db::fetch('SELECT id FROM family_persons WHERE id IN (?, ?) AND family_id = ? ORDER BY id FOR UPDATE', [$primaryId, $duplicateId, $familyId]);
            Db::fetch('SELECT id FROM person_merge_log WHERE id = ? AND family_id = ? FOR UPDATE', [$mergeLogId, $familyId]);
        });
        $current = self::captureMergeState($familyId, $primaryId, $duplicateId);
        if (json_encode($current, JSON_UNESCAPED_UNICODE) !== json_encode($snapshot['post'], JSON_UNESCAPED_UNICODE)) {
            throw new HttpException(409, '合并后人物或关联数据已发生变化，无法自动撤销，请人工核对处理');
        }
        $pre = $snapshot['pre'];
        $currentById = [];
        foreach ($current['tables'] as $table => $rows) {
            $currentById[$table] = [];
            foreach ($rows as $row) {
                if (isset($row['id'])) {
                    $currentById[$table][(int) $row['id']] = $row;
                }
            }
        }
        Db::transaction(static function () use ($familyId, $mergeLogId, $primaryId, $duplicateId, $pre, $currentById, $user): void {
            // 1. 恢复两个家族人物行（包括被合并人物的软删除/隐私/核验状态）。
            foreach ($pre['family_persons'] as $row) {
                $id = (int) $row['id'];
                $fields = $row;
                unset($fields['id']);
                $existing = Db::value('SELECT id FROM family_persons WHERE id = ? AND family_id = ? LIMIT 1', [$id, $familyId]);
                if ($existing === null) {
                    Db::insert('family_persons', $row);
                } else {
                    Db::update('family_persons', $fields, 'id = ? AND family_id = ?', [$id, $familyId]);
                }
            }
            // 2. 恢复带自增主键的关联表：按原始 id 更新/补回，保留原始关联记录。
            $restoreTables = ['person_memorial_links', 'person_branch_members', 'archive_photo_tags', 'memory_facts', 'family_event_persons', 'person_relationships'];
            if (isset($pre['tables']['oral_history_session_persons'])) {
                $restoreTables[] = 'oral_history_session_persons';
            }
            foreach ($restoreTables as $table) {
                foreach (($pre['tables'][$table] ?? []) as $row) {
                    $id = (int) $row['id'];
                    $fields = $row;
                    unset($fields['id']);
                    if (isset($currentById[$table][$id])) {
                        Db::update($table, $fields, 'id = ?', [$id]);
                    } else {
                        Db::insert($table, $row);
                    }
                }
            }
            // 3. archive_person_links 是联合主键，整体按本家族范围重建。
            Db::query(
                'DELETE apl FROM archive_person_links apl
                 INNER JOIN archives a ON a.id = apl.archive_id
                 WHERE a.family_id = ? AND apl.person_id IN (?, ?)',
                [$familyId, $primaryId, $duplicateId]
            );
            foreach (($pre['tables']['archive_person_links'] ?? []) as $row) {
                Db::insert('archive_person_links', $row);
            }
            // 4. 口述会话只恢复采访对象字段，避免误删会话/分段数据。
            foreach (($pre['tables']['oral_history_sessions'] ?? []) as $row) {
                Db::update(
                    'oral_history_sessions',
                    ['interviewee_person_id' => $row['interviewee_person_id']],
                    'id = ? AND family_id = ?',
                    [(int) $row['id'], $familyId]
                );
            }
            // 5. 恢复合并候选的原始审核状态。
            foreach (($pre['candidates'] ?? []) as $row) {
                Db::update(
                    'person_merge_candidates',
                    [
                        'status' => $row['status'],
                        'reviewed_at' => $row['reviewed_at'],
                        'reviewed_by' => $row['reviewed_by'],
                    ],
                    'id = ? AND family_id = ?',
                    [(int) $row['id'], $familyId]
                );
            }
            $reverted = Db::update(
                'person_merge_log',
                [
                    'status' => 'reverted',
                    'reverted_at' => date('Y-m-d H:i:s'),
                    'reverted_by' => (int) $user['id'],
                ],
                "id = ? AND family_id = ? AND status = 'merged'",
                [$mergeLogId, $familyId]
            );
            if ($reverted !== 1) {
                throw new HttpException(409, '合并记录已被其他请求撤销');
            }
            Audit::log('person.merge.undo', 'person', $primaryId, [
                'family_id' => $familyId,
                'merge_log_id' => $mergeLogId,
                'duplicate_id' => $duplicateId,
            ], (int) $user['id']);
        });
        Policy::clearCache();
    }

    /** @return list<array<string,mixed>> 本家族合并历史（含已撤销）。 */
    public static function mergeLogs(array $user, int $familyId): array
    {
        self::family($user, $familyId, 'person.merge');
        return Db::fetchAll(
            'SELECT l.id, l.family_id, l.primary_id, l.duplicate_id, l.created_by, l.created_at,
                    l.status, l.reverted_at, l.reverted_by,
                    p.name AS primary_name, d.name AS duplicate_name
             FROM person_merge_log l
             LEFT JOIN family_persons p ON p.id = l.primary_id
             LEFT JOIN family_persons d ON d.id = l.duplicate_id
             WHERE l.family_id = ?
             ORDER BY l.id DESC LIMIT 50',
            [$familyId]
        );
    }

    /** @return list<array<string,mixed>> 待审核重复人物候选。 */
    public static function mergeCandidates(array $user, int $familyId): array
    {
        self::family($user, $familyId, 'person.merge');
        return Db::fetchAll(
            "SELECT c.id, c.family_id, c.person_id, c.candidate_person_id, c.reason, c.status, c.created_at,
                    p.full_name AS person_name, cp.full_name AS candidate_name
             FROM person_merge_candidates c
             JOIN persons p ON p.id = c.person_id
             JOIN persons cp ON cp.id = c.candidate_person_id
             WHERE c.family_id = ? AND c.status = 'pending'
             ORDER BY c.id DESC LIMIT 100",
            [$familyId]
        );
    }

    /** @param array<string,mixed> $user */
    public static function reviewMergeCandidate(array $user, int $familyId, int $candidateId, string $decision): void
    {
        self::family($user, $familyId, 'person.merge');
        if (!in_array($decision, ['merge', 'reject'], true)) {
            throw new HttpException(422, '候选审核操作不合法');
        }
        $candidate = Db::fetch(
            'SELECT * FROM person_merge_candidates WHERE id = ? AND family_id = ? LIMIT 1',
            [$candidateId, $familyId]
        );
        if ($candidate === null) {
            throw new HttpException(404, '候选记录不存在');
        }
        if ((string) $candidate['status'] !== 'pending') {
            throw new HttpException(409, '候选记录已处理');
        }
        if ($decision === 'reject') {
            Db::update(
                'person_merge_candidates',
                ['status' => 'rejected', 'reviewed_at' => date('Y-m-d H:i:s'), 'reviewed_by' => (int) $user['id']],
                'id = ? AND family_id = ?',
                [$candidateId, $familyId]
            );
            Audit::log('person.merge_candidate.review', 'family', $familyId, [
                'candidate_id' => $candidateId, 'decision' => 'reject',
            ], (int) $user['id']);
            return;
        }
        $primary = Db::fetch(
            'SELECT id FROM family_persons WHERE family_id = ? AND person_id = ? AND deleted_at IS NULL LIMIT 1',
            [$familyId, (int) $candidate['person_id']]
        );
        $duplicate = Db::fetch(
            'SELECT id FROM family_persons WHERE family_id = ? AND person_id = ? AND deleted_at IS NULL LIMIT 1',
            [$familyId, (int) $candidate['candidate_person_id']]
        );
        if ($primary === null || $duplicate === null) {
            throw new HttpException(409, '候选人物未同时关联到本家族的活跃人物档案，请先核对');
        }
        if ((int) $primary['id'] === (int) $duplicate['id']) {
            throw new HttpException(409, '候选双方已指向同一人物');
        }
        self::mergePersons($user, $familyId, (int) $primary['id'], (int) $duplicate['id']);
        Db::update(
            'person_merge_candidates',
            ['status' => 'merged', 'reviewed_at' => date('Y-m-d H:i:s'), 'reviewed_by' => (int) $user['id']],
            'id = ? AND family_id = ? AND status = ?',
            [$candidateId, $familyId, 'pending']
        );
        Audit::log('person.merge_candidate.review', 'family', $familyId, [
            'candidate_id' => $candidateId, 'decision' => 'merge',
            'primary_id' => (int) $primary['id'], 'duplicate_id' => (int) $duplicate['id'],
        ], (int) $user['id']);
    }

    /** 同名候选（供人工确认，不是自动合并）。 */
    public static function duplicates(int $familyId): array
    {
        return Db::fetchAll(
            'SELECT name, COUNT(*) AS total, GROUP_CONCAT(id ORDER BY id) AS ids
             FROM family_persons WHERE family_id = ? AND deleted_at IS NULL
             GROUP BY name HAVING total > 1 ORDER BY total DESC, name',
            [$familyId]
        );
    }

    private static function relation(int $familyId, int $relationId): array
    {
        $relation = Db::fetch('SELECT * FROM person_relationships WHERE id = ? AND family_id = ? LIMIT 1', [$relationId, $familyId]);
        if ($relation === null) {
            throw new HttpException(404, '关系不存在');
        }
        return $relation;
    }

    /** 沿已确认的血缘边（父/母 → 子/女）检查新增关系是否闭环。 */
    private static function wouldCycle(int $familyId, int $a, int $b, string $type, int $ignoreId): bool
    {
        $typeDef = self::RELATION_TYPES[$type];
        [$parent, $child] = in_array($type, ['parent', 'adoptive_parent', 'step_parent'], true)
            ? [$a, $b] : [$b, $a];
        if (!$typeDef['lineage']) {
            return false;
        }
        $edges = Db::fetchAll(
            'SELECT person_a_id, person_b_id, relationship_type FROM person_relationships
             WHERE family_id = ? AND status = ? AND id <> ?',
            [$familyId, 'confirmed', $ignoreId]
        );
        $adjacent = [];
        foreach ($edges as $edge) {
            $edgeType = (string) $edge['relationship_type'];
            if (!self::RELATION_TYPES[$edgeType]['lineage']) {
                continue;
            }
            $edgeParent = in_array($edgeType, ['parent', 'adoptive_parent', 'step_parent'], true)
                ? (int) $edge['person_a_id'] : (int) $edge['person_b_id'];
            $edgeChild = $edgeParent === (int) $edge['person_a_id']
                ? (int) $edge['person_b_id'] : (int) $edge['person_a_id'];
            $adjacent[$edgeParent][] = $edgeChild;
        }
        $seen = [];
        $queue = [$child];
        while ($queue !== []) {
            $current = (int) array_shift($queue);
            if ($current === $parent) {
                return true;
            }
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            foreach ($adjacent[$current] ?? [] as $next) {
                $queue[] = (int) $next;
            }
        }
        return false;
    }
}
