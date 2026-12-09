<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\LunarCalendar;
use App\Core\Policy;

/**
 * 时间胶囊 / 未来寄语信服务：
 * 允许家族成员写下寄往未来的家书与嘱托，设定公历或农历开启日期；
 * 未到期前正文严格封存不可见，到期后自动解封向家族成员展示。
 */
final class TimeCapsuleService
{
    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $data
     */
    public static function create(array $user, int $familyId, array $data): int
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }
        if (Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) === null) {
            throw new HttpException(403, '仅家族成员可封存时间胶囊');
        }

        $title = trim((string) ($data['title'] ?? ''));
        $recipient = trim((string) ($data['recipient_label'] ?? ''));
        $content = trim((string) ($data['content'] ?? ''));
        $unlockDate = trim((string) ($data['unlock_date'] ?? ''));

        if ($title === '' || mb_strlen($title) > 180) {
            throw new HttpException(422, '请填写寄语标题（180 字以内）');
        }
        if ($recipient === '' || mb_strlen($recipient) > 120) {
            throw new HttpException(422, '请填写收信人称呼（如：给二十岁的孙女 / 给十年后的家人）');
        }
        if ($content === '' || mb_strlen($content) > 8000) {
            throw new HttpException(422, '请填写寄语正文（8000 字以内）');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $unlockDate) !== 1) {
            throw new HttpException(422, '请选择有效的开启日期（YYYY-MM-DD）');
        }
        $unlockTs = strtotime($unlockDate . ' 00:00:00');
        if ($unlockTs === false) {
            throw new HttpException(422, '开启日期无效');
        }

        $lunarLabel = null;
        $parts = explode('-', $unlockDate);
        $lunar = LunarCalendar::solarToLunar((int) $parts[0], (int) $parts[1], (int) $parts[2]);
        if ($lunar !== null) {
            $lunarLabel = $lunar['label'];
        }

        $isAlreadyDue = $unlockTs <= time();
        $id = Db::insert('time_capsules', [
            'family_id' => $familyId,
            'sender_user_id' => (int) $user['id'],
            'sender_name' => mb_substr((string) ($user['display_name'] ?? '家人'), 0, 80),
            'recipient_label' => $recipient,
            'title' => $title,
            'content' => $content,
            'unlock_at' => $unlockDate . ' 00:00:00',
            'unlock_lunar_label' => $lunarLabel,
            'status' => $isAlreadyDue ? 'unlocked' : 'sealed',
            'unlocked_at' => $isAlreadyDue ? date('Y-m-d H:i:s') : null,
        ]);

        Audit::log('time_capsule.create', 'time_capsule', $id, [
            'family_id' => $familyId,
            'unlock_at' => $unlockDate,
        ], (int) $user['id']);
        return $id;
    }

    /**
     * 列出家族时间胶囊：到期项自动解封，未到期项严格脱敏隐藏正文！
     * @param array<string,mixed>|null $user
     * @return list<array<string,mixed>>
     */
    public static function listForFamily(?array $user, int $familyId, ?string $nowOverride = null): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }
        if (Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) === null) {
            return [];
        }

        $now = $nowOverride ?? date('Y-m-d H:i:s');
        // 自动解封已到期的胶囊
        Db::query(
            "UPDATE time_capsules SET status = 'unlocked', unlocked_at = ?
             WHERE family_id = ? AND status = 'sealed' AND unlock_at <= ?",
            [$now, $familyId, $now]
        );

        $rows = Db::fetchAll(
            "SELECT * FROM time_capsules WHERE family_id = ? AND status IN ('sealed','unlocked')
             ORDER BY unlock_at ASC, id DESC LIMIT 100",
            [$familyId]
        );

        $nowTs = strtotime($now) ?: time();
        $out = [];
        foreach ($rows as $row) {
            $unlocked = (string) $row['status'] === 'unlocked';
            $unlockTs = strtotime((string) $row['unlock_at']) ?: $nowTs;
            $daysLeft = $unlocked ? 0 : max(1, (int) ceil(($unlockTs - $nowTs) / 86400));
            $out[] = [
                'id' => (int) $row['id'],
                'family_id' => (int) $row['family_id'],
                'sender_user_id' => (int) $row['sender_user_id'],
                'sender_name' => (string) $row['sender_name'],
                'recipient_label' => (string) $row['recipient_label'],
                'title' => (string) $row['title'],
                // 未到期前绝不向响应吐出正文
                'content' => $unlocked ? (string) $row['content'] : null,
                'unlock_at' => (string) $row['unlock_at'],
                'unlock_lunar_label' => $row['unlock_lunar_label'],
                'status' => (string) $row['status'],
                'unlocked_at' => $row['unlocked_at'],
                'days_left' => $daysLeft,
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $out;
    }

    /** 仅发信人在未开启前可撤回封存的时间胶囊。 */
    public static function revoke(array $user, int $familyId, int $capsuleId): void
    {
        $row = Db::fetch('SELECT * FROM time_capsules WHERE id = ? AND family_id = ? LIMIT 1', [$capsuleId, $familyId]);
        if ($row === null) {
            throw new HttpException(404, '时间胶囊不存在');
        }
        if ((int) $row['sender_user_id'] !== (int) ($user['id'] ?? 0)) {
            throw new HttpException(403, '只有写信本人可以撤回尚未开启的时间胶囊');
        }
        if ((string) $row['status'] !== 'sealed') {
            throw new HttpException(422, '该时间胶囊已开启或已撤回');
        }
        Db::update('time_capsules', ['status' => 'revoked'], 'id = ?', [$capsuleId]);
        Audit::log('time_capsule.revoke', 'time_capsule', $capsuleId, ['family_id' => $familyId], (int) $user['id']);
    }
}
