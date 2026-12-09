<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Notify;
use App\Core\Policy;

/**
 * 纪念馆长期托付服务：接任保管人预设与馆主所有权主动移交。
 * - 移交令牌仅保存 SHA-256 摘要，7 天有效，一次性消费；
 * - 受让人必须为当前纪念馆有效成员且亲自登录确认；
 * - 移交完成后原馆主降为协作者（editor），受让人升为馆主（owner），单事务原子生效。
 */
final class StewardshipService
{
    public const TRANSFER_TTL_DAYS = 7;

    /** @return array<string,mixed>|null */
    public static function getSteward(int $memorialId): ?array
    {
        try {
            return Db::fetch('SELECT * FROM memorial_stewards WHERE memorial_id = ? LIMIT 1', [$memorialId]);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string,mixed> $memorial
     * @param array<string,mixed> $input
     */
    public static function saveSteward(array $memorial, int $actorId, array $input): void
    {
        $name = trim((string) ($input['steward_name'] ?? ''));
        $email = mb_strtolower(trim((string) ($input['steward_email'] ?? '')));
        $relation = trim((string) ($input['relation'] ?? ''));
        $note = trim((string) ($input['note'] ?? ''));
        $inactivityDays = max(90, min(1825, (int) ($input['inactivity_days'] ?? 365)));

        if ($name === '' || mb_strlen($name) > 80) {
            throw new HttpException(422, '请填写接任保管人姓名（80 字以内）');
        }
        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, '请填写有效的接任保管人邮箱');
        }
        if (mb_strlen($relation) > 80) {
            throw new HttpException(422, '关系说明不能超过 80 字');
        }
        if (mb_strlen($note) > 500) {
            throw new HttpException(422, '托付说明不能超过 500 字');
        }

        $memorialId = (int) $memorial['id'];
        Db::query(
            'INSERT INTO memorial_stewards (memorial_id, steward_name, steward_email, relation, inactivity_days, note, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               steward_name = VALUES(steward_name),
               steward_email = VALUES(steward_email),
               relation = VALUES(relation),
               inactivity_days = VALUES(inactivity_days),
               note = VALUES(note),
               updated_by = VALUES(updated_by)',
            [
                $memorialId,
                $name,
                $email,
                $relation !== '' ? $relation : null,
                $inactivityDays,
                $note !== '' ? $note : null,
                $actorId,
            ]
        );

        Audit::log('memorial.steward_saved', 'memorial', $memorialId, [
            'steward_email' => $email,
            'inactivity_days' => $inactivityDays,
        ], $actorId);
    }

    /** @return list<array<string,mixed>> */
    public static function pendingTransfersForMemorial(int $memorialId): array
    {
        try {
            return Db::fetchAll(
                "SELECT t.*, u.display_name AS to_name, u.email AS to_email
                 FROM memorial_ownership_transfers t
                 JOIN users u ON u.id = t.to_user_id
                 WHERE t.memorial_id = ? AND t.status = 'pending' AND t.expires_at > NOW()
                 ORDER BY t.id DESC",
                [$memorialId]
            );
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 馆主发起移交（仅当前 owner 本人可发起）。
     *
     * @param array<string,mixed> $memorial
     * @return array{id:int,token:string,expires_at:string,to_email:string,to_name:string}
     */
    public static function initiateTransfer(array $memorial, int $fromUserId, int $toUserId): array
    {
        $memorialId = (int) $memorial['id'];
        if (Policy::memberRole($memorialId, $fromUserId) !== 'owner') {
            throw new HttpException(403, '仅当前馆主本人可以发起馆主移交');
        }
        if ($toUserId <= 0 || $toUserId === $fromUserId) {
            throw new HttpException(422, '请选择其他已加入本馆的家庭成员作为新馆主');
        }

        $targetMember = Db::fetch(
            "SELECT mm.id, mm.user_id, mm.role, u.display_name, u.email, u.status AS user_status
             FROM memorial_members mm
             JOIN users u ON u.id = mm.user_id
             WHERE mm.memorial_id = ? AND mm.user_id = ? AND mm.status = 'active'
             LIMIT 1",
            [$memorialId, $toUserId]
        );
        if ($targetMember === null || (string) $targetMember['user_status'] !== 'active') {
            throw new HttpException(422, '受让人必须是本馆当前有效成员');
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + self::TRANSFER_TTL_DAYS * 86400);

        $transferId = Db::transaction(static function () use ($memorialId, $fromUserId, $toUserId, $token, $expiresAt): int {
            Db::update(
                'memorial_ownership_transfers',
                ['status' => 'cancelled'],
                'memorial_id = ? AND status = ?',
                [$memorialId, 'pending']
            );
            return Db::insert('memorial_ownership_transfers', [
                'memorial_id' => $memorialId,
                'from_user_id' => $fromUserId,
                'to_user_id' => $toUserId,
                'token_hash' => hash('sha256', $token),
                'status' => 'pending',
                'expires_at' => $expiresAt,
            ]);
        });

        Audit::log('memorial.transfer_initiated', 'memorial', $memorialId, [
            'transfer_id' => $transferId,
            'to_user_id' => $toUserId,
            'expires_at' => $expiresAt,
        ], $fromUserId);

        $acceptUrl = url('/stewardship/transfer/' . $token);
        try {
            NotificationService::emit(
                null,
                $toUserId,
                'ownership_transfer',
                '邀请您接任「' . (string) $memorial['title'] . '」馆主',
                sprintf('当前馆主希望将纪念馆「%s」的馆主身份移交给您。请在 7 天内打开链接确认接任。', (string) $memorial['title']),
                '/stewardship/transfer/' . $token,
                false,
                'ownership_transfer:' . $transferId
            );
        } catch (\Throwable) {
            // 通知旁路失败不影响主流程
        }

        Notify::send(
            (string) $targetMember['email'],
            '云叙台 · 纪念馆馆主移交确认',
            "您好，" . (string) $targetMember['display_name'] . "：\n\n"
            . '当前馆主希望将纪念馆「' . (string) $memorial['title'] . "」的馆主身份移交给您。\n"
            . "请在 7 天内使用您的账号登录并打开以下链接确认接任：\n"
            . $acceptUrl . "\n\n"
            . "确认后您将成为馆主，原馆主将转为协作者。\n——云叙台"
        );

        return [
            'id' => $transferId,
            'token' => $token,
            'expires_at' => $expiresAt,
            'to_email' => (string) $targetMember['email'],
            'to_name' => (string) $targetMember['display_name'],
        ];
    }

    public static function cancelTransfer(int $memorialId, int $transferId, int $actorId): void
    {
        if (Policy::memberRole($memorialId, $actorId) !== 'owner') {
            throw new HttpException(403, '仅当前馆主可撤销移交请求');
        }
        $affected = Db::update(
            'memorial_ownership_transfers',
            ['status' => 'cancelled'],
            'id = ? AND memorial_id = ? AND status = ?',
            [$transferId, $memorialId, 'pending']
        );
        if ($affected === 0) {
            throw new HttpException(404, '移交请求不存在或已处理');
        }
        Audit::log('memorial.transfer_cancelled', 'memorial', $memorialId, ['transfer_id' => $transferId], $actorId);
    }

    /** @return array<string,mixed>|null */
    public static function findValidTransfer(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $token) !== 1) {
            return null;
        }
        $now = date('Y-m-d H:i:s');
        return Db::fetch(
            "SELECT t.*, m.title AS memorial_title, m.slug AS memorial_slug,
                    uf.display_name AS from_name, ut.display_name AS to_name
             FROM memorial_ownership_transfers t
             JOIN memorials m ON m.id = t.memorial_id
             JOIN users uf ON uf.id = t.from_user_id
             JOIN users ut ON ut.id = t.to_user_id
             WHERE t.token_hash = ? AND t.status = 'pending' AND t.expires_at > ?
             LIMIT 1",
            [hash('sha256', strtolower($token)), $now]
        );
    }

    /**
     * 受让人确认接任馆主：单事务原子互换 owner / editor。
     *
     * @param array<string,mixed> $user
     * @return array{memorial_id:int,memorial_title:string}
     */
    public static function acceptTransfer(string $token, array $user): array
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $token) !== 1) {
            throw new HttpException(410, '移交链接无效或已过期');
        }
        $userId = (int) ($user['id'] ?? 0);
        $tokenHash = hash('sha256', strtolower($token));
        $now = date('Y-m-d H:i:s');

        $result = Db::transaction(static function () use ($tokenHash, $userId, $now): array {
            $row = Db::fetch(
                "SELECT t.*, m.title AS memorial_title
                 FROM memorial_ownership_transfers t
                 JOIN memorials m ON m.id = t.memorial_id
                 WHERE t.token_hash = ? AND t.status = 'pending' AND t.expires_at > ?
                 LIMIT 1
                 FOR UPDATE",
                [$tokenHash, $now]
            );
            if ($row === null) {
                throw new HttpException(410, '移交链接无效、已过期或已被处理');
            }
            if ((int) $row['to_user_id'] !== $userId) {
                throw new HttpException(403, '该移交链接仅限指定受让人账号本人确认');
            }

            $memorialId = (int) $row['memorial_id'];
            $fromUserId = (int) $row['from_user_id'];

            // 确认受让人仍是本馆有效成员
            $target = Db::fetch(
                "SELECT id FROM memorial_members WHERE memorial_id = ? AND user_id = ? AND status = 'active' LIMIT 1 FOR UPDATE",
                [$memorialId, $userId]
            );
            if ($target === null) {
                throw new HttpException(409, '您已不是该纪念馆成员，无法接任');
            }

            // 原馆主降为协作者，受让人升为馆主
            Db::update(
                'memorial_members',
                ['role' => 'editor'],
                'memorial_id = ? AND user_id = ? AND status = ?',
                [$memorialId, $fromUserId, 'active']
            );
            Db::update(
                'memorial_members',
                ['role' => 'owner'],
                'memorial_id = ? AND user_id = ? AND status = ?',
                [$memorialId, $userId, 'active']
            );
            Db::update(
                'memorial_ownership_transfers',
                ['status' => 'accepted', 'accepted_at' => $now],
                'id = ?',
                [(int) $row['id']]
            );

            // 机构代管纪念馆：受让人确认后结束“移交中”，机构后台不再重复发起。
            $handover = Db::fetch(
                "SELECT id, institution_id FROM institution_memorials
                 WHERE memorial_id = ? AND handover_status = 'transfer_pending'
                 LIMIT 1 FOR UPDATE",
                [$memorialId]
            );
            $institutionId = null;
            if ($handover !== null) {
                Db::update(
                    'institution_memorials',
                    ['handover_status' => 'handed_over'],
                    'id = ? AND handover_status = ?',
                    [(int) $handover['id'], 'transfer_pending']
                );
                $institutionId = (int) $handover['institution_id'];
            }

            // memorials.created_by 保留历史创建人语义；当前负责人始终以 memorial_members.owner 为准。

            return [
                'memorial_id' => $memorialId,
                'memorial_title' => (string) $row['memorial_title'],
                'from_user_id' => $fromUserId,
                'transfer_id' => (int) $row['id'],
                'institution_id' => $institutionId,
            ];
        });

        Policy::clearCache();

        Audit::log('memorial.transfer_accepted', 'memorial', (int) $result['memorial_id'], [
            'transfer_id' => $result['transfer_id'],
            'from_user_id' => $result['from_user_id'],
            'new_owner_id' => $userId,
            'institution_id' => $result['institution_id'],
        ], $userId);

        try {
            NotificationService::emit(
                null,
                $userId,
                'ownership_transfer',
                '您已接任「' . $result['memorial_title'] . '」馆主',
                '馆主移交已确认完成，您现在可以管理纪念馆成员、内容与设置。',
                '/manage/memorials/' . (int) $result['memorial_id'],
                true,
                'ownership_transfer_new:' . (int) $result['transfer_id']
            );
            $institutionId = (int) ($result['institution_id'] ?? 0);
            if ($institutionId > 0) {
                $institutionAdmins = Db::fetchAll(
                    "SELECT user_id FROM institution_members
                     WHERE institution_id = ? AND status = 'active' AND role IN ('owner','admin')",
                    [$institutionId]
                );
                foreach ($institutionAdmins as $admin) {
                    NotificationService::emit(
                        null,
                        (int) $admin['user_id'],
                        'ownership_transfer',
                        '机构代管纪念馆已完成家属接任',
                        '「' . $result['memorial_title'] . '」已由家属确认接任馆主，机构后台移交状态已更新为已完成。',
                        '/institution/' . $institutionId,
                        false,
                        'ownership_transfer_institution:' . $institutionId . ':' . (int) $result['transfer_id']
                    );
                }
            }
        } catch (\Throwable) {
            // 通知旁路失败不影响主流程
        }

        try {
            NotificationService::emit(
                null,
                (int) $result['from_user_id'],
                'ownership_transfer',
                '「' . $result['memorial_title'] . '」馆主移交已完成',
                '受让人已确认接任馆主，您当前的角色已调整为协作者。',
                '/manage/memorials/' . (int) $result['memorial_id'],
                true,
                'ownership_transfer_done:' . (int) $result['transfer_id']
            );
        } catch (\Throwable) {
            // 通知旁路失败不影响主流程
        }

        return [
            'memorial_id' => (int) $result['memorial_id'],
            'memorial_title' => $result['memorial_title'],
        ];
    }
}
