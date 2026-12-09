<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * 家族高敏操作“双人共审”护栏服务：
 * 防止单一账号误操作或家庭纠纷导致高敏感变更单方生效；
 * 核心约束：审批人绝不能与发起人为同一用户（approver_id !== requested_by）。
 */
final class DualApprovalService
{
    public const ACTIONS = [
        'family.privacy_change' => '变更家族可见范围（公开/私密）',
        'archive.archive' => '归档隐藏重要数字档案',
        'member.promote_owner' => '授予家族成员负责人权限',
    ];

    /** 仅家族 owner 可开启或关闭双人共审护栏。 */
    public static function setEnabled(array $user, int $familyId, bool $enabled): void
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        if (Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) !== 'owner') {
            throw new HttpException(403, '仅家族负责人可调整双人共审开关');
        }
        Db::update('families', ['dual_approval_enabled' => $enabled ? 1 : 0], 'id = ?', [$familyId]);
        Audit::log('family.dual_approval_toggle', 'family', $familyId, ['enabled' => $enabled], (int) $user['id']);
    }

    /** 家族是否已开启双人共审，且该动作受护栏保护。 */
    public static function requiresApproval(int $familyId, string $actionType): bool
    {
        if (!isset(self::ACTIONS[$actionType])) {
            return false;
        }
        $family = FamilyService::find($familyId);
        return $family !== null && !empty($family['dual_approval_enabled']);
    }

    /**
     * 写路径统一入口：开启共审时创建提案并返回提案 ID，未开启返回 null。
     * 调用方应在未开启时继续执行原写入逻辑。
     *
     * @param array<string,mixed> $user
     * @param array<string,mixed> $payload
     */
    public static function submitIfRequired(
        array $user,
        int $familyId,
        string $actionType,
        string $targetType,
        int $targetId,
        array $payload,
        string $reason
    ): ?int {
        if (!self::requiresApproval($familyId, $actionType)) {
            return null;
        }
        return self::propose($user, $familyId, $actionType, $targetType, $targetId, $payload, $reason);
    }

    /**
     * 发起一条需要第二位管理员复核的高敏操作提案（7 天有效）。
     * @param array<string,mixed> $user
     * @param array<string,mixed> $payload
     */
    public static function propose(
        array $user,
        int $familyId,
        string $actionType,
        string $targetType,
        int $targetId,
        array $payload,
        string $reason
    ): int {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require('family.manage', ['family_id' => $familyId, 'family' => $family], $user);
        if (!isset(self::ACTIONS[$actionType])) {
            throw new HttpException(422, '不支持的高敏操作类型');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 300) {
            throw new HttpException(422, '请填写清晰的操作说明（300 字以内）');
        }

        $id = Db::insert('family_dual_approvals', [
            'family_id' => $familyId,
            'action_type' => $actionType,
            'target_type' => mb_substr($targetType, 0, 60),
            'target_id' => max(0, $targetId),
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'requested_by' => (int) $user['id'],
            'status' => 'pending',
            'reason' => $reason,
            'expires_at' => date('Y-m-d H:i:s', time() + 7 * 86400),
        ]);

        Audit::log('family.dual_approval.propose', 'family_dual_approval', $id, [
            'family_id' => $familyId,
            'action_type' => $actionType,
        ], (int) $user['id']);
        return $id;
    }

    /**
     * 第二位管理员复核提案：同意即在事务内原子执行目标变更，拒绝则终止。
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function review(array $user, int $familyId, int $approvalId, bool $approve, string $note = ''): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require('family.manage', ['family_id' => $familyId, 'family' => $family], $user);

        $actorId = (int) $user['id'];
        $note = mb_substr(trim($note), 0, 300);

        $result = Db::transaction(static function () use ($familyId, $approvalId, $approve, $actorId, $note): array {
            $row = Db::fetch(
                'SELECT * FROM family_dual_approvals WHERE id = ? AND family_id = ? LIMIT 1 FOR UPDATE',
                [$approvalId, $familyId]
            );
            if ($row === null) {
                throw new HttpException(404, '共审提案不存在');
            }
            if ((string) $row['status'] !== 'pending') {
                throw new HttpException(409, '该共审提案已处理完毕');
            }
            if (strtotime((string) $row['expires_at']) < time()) {
                Db::update('family_dual_approvals', ['status' => 'expired'], 'id = ?', [$approvalId]);
                throw new HttpException(410, '该共审提案已过期');
            }
            if ((int) $row['requested_by'] === $actorId) {
                throw new HttpException(403, '发起人不能审批自己的高敏操作申请，必须由另一位家族管理员复核');
            }

            if (!$approve) {
                Db::update('family_dual_approvals', [
                    'status' => 'rejected',
                    'approved_by' => $actorId,
                    'review_note' => $note !== '' ? $note : null,
                ], 'id = ?', [$approvalId]);
                return ['status' => 'rejected', 'action_type' => (string) $row['action_type']];
            }

            $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
            if (!is_array($payload)) {
                $payload = [];
            }
            self::executeAction($familyId, (string) $row['action_type'], (int) $row['target_id'], $payload);

            Db::update('family_dual_approvals', [
                'status' => 'executed',
                'approved_by' => $actorId,
                'review_note' => $note !== '' ? $note : null,
                'executed_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$approvalId]);

            return ['status' => 'executed', 'action_type' => (string) $row['action_type']];
        });

        Audit::log('family.dual_approval.' . $result['status'], 'family_dual_approval', $approvalId, [
            'family_id' => $familyId,
            'action_type' => $result['action_type'],
        ], $actorId);
        Policy::clearCache();
        return $result;
    }

    /** @return list<array<string,mixed>> */
    public static function listForFamily(array $user, int $familyId): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require('family.manage', ['family_id' => $familyId, 'family' => $family], $user);
        return Db::fetchAll(
            'SELECT a.*, u1.display_name AS requester_name, u2.display_name AS approver_name
             FROM family_dual_approvals a
             JOIN users u1 ON u1.id = a.requested_by
             LEFT JOIN users u2 ON u2.id = a.approved_by
             WHERE a.family_id = ? ORDER BY a.id DESC LIMIT 50',
            [$familyId]
        );
    }

    /** @param array<string,mixed> $payload */
    private static function executeAction(int $familyId, string $actionType, int $targetId, array $payload): void
    {
        if ($actionType === 'family.privacy_change') {
            $privacy = (string) ($payload['privacy'] ?? 'private');
            if (!in_array($privacy, ['private', 'unlisted', 'public'], true)) {
                throw new HttpException(422, '目标隐私值不合法');
            }
            Db::update('families', ['privacy' => $privacy], 'id = ?', [$familyId]);
            return;
        }
        if ($actionType === 'archive.archive') {
            if ($targetId <= 0) {
                throw new HttpException(422, '缺少目标档案 ID');
            }
            $updated = Db::update('archives', ['status' => 'archived'], 'id = ? AND family_id = ?', [$targetId, $familyId]);
            if ($updated === 0) {
                throw new HttpException(404, '目标档案不存在');
            }
            return;
        }
        if ($actionType === 'member.promote_owner') {
            if ($targetId <= 0) {
                throw new HttpException(422, '缺少目标成员 ID');
            }
            $family = Db::fetch('SELECT id, owner_user_id FROM families WHERE id = ? FOR UPDATE', [$familyId]);
            if ($family === null) {
                throw new HttpException(404, '家族不存在');
            }
            $target = Db::fetch(
                "SELECT id, user_id, role FROM family_members
                 WHERE family_id = ? AND user_id = ? AND status = 'active' LIMIT 1 FOR UPDATE",
                [$familyId, $targetId]
            );
            if ($target === null) {
                throw new HttpException(404, '目标家族成员不存在');
            }
            if ((string) $target['role'] === 'owner') {
                throw new HttpException(409, '目标成员已是家族负责人');
            }

            $currentOwnerId = (int) ($family['owner_user_id'] ?? 0);
            if ($currentOwnerId <= 0 || $currentOwnerId === $targetId) {
                $currentOwnerId = (int) Db::value(
                    "SELECT user_id FROM family_members
                     WHERE family_id = ? AND role = 'owner' AND status = 'active'
                     ORDER BY id LIMIT 1",
                    [$familyId]
                );
            }
            if ($currentOwnerId > 0 && $currentOwnerId !== $targetId) {
                Db::update(
                    'family_members',
                    ['role' => 'admin'],
                    "family_id = ? AND user_id = ? AND status = 'active' AND role = 'owner'",
                    [$familyId, $currentOwnerId]
                );
            }
            // 兜底：清理历史遗留的多 owner，保证家族最终只有一个 active owner。
            Db::update(
                'family_members',
                ['role' => 'admin'],
                "family_id = ? AND status = 'active' AND role = 'owner' AND user_id <> ?",
                [$familyId, $targetId]
            );
            Db::update(
                'family_members',
                ['role' => 'owner'],
                "family_id = ? AND user_id = ? AND status = 'active'",
                [$familyId, $targetId]
            );
            Db::update('families', ['owner_user_id' => $targetId], 'id = ?', [$familyId]);
            $ownerCount = (int) Db::value(
                "SELECT COUNT(*) FROM family_members WHERE family_id = ? AND role = 'owner' AND status = 'active'",
                [$familyId]
            );
            if ($ownerCount !== 1) {
                throw new HttpException(409, '负责人状态异常，已回滚本次变更');
            }
            Audit::log('family.owner.promoted', 'family', $familyId, [
                'from_user_id' => $currentOwnerId,
                'to_user_id' => $targetId,
            ]);
        }
    }
}
