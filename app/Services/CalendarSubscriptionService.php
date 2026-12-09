<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * 个人与家族纪念日日历订阅（RFC 5545 .ics / WebCal）服务。
 * 令牌仅存 SHA-256 摘要，明文仅创建时返回一次。
 */
final class CalendarSubscriptionService
{
    /**
     * @return array{id:int,token:string,label:string,family_id:?int}
     */
    public static function create(int $userId, ?int $familyId = null, string $label = ''): array
    {
        if ($familyId !== null) {
            $family = FamilyService::find($familyId);
            $user = ['id' => $userId];
            if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
                throw new HttpException(404, '家族不存在');
            }
            if ($label === '') {
                $label = (string) $family['name'] . ' · 纪念日历';
            }
        }
        $label = mb_substr(trim($label) !== '' ? trim($label) : '我的家族与纪念日提醒', 0, 120);
        $token = bin2hex(random_bytes(24));
        $id = Db::insert('calendar_subscriptions', [
            'user_id' => $userId,
            'family_id' => $familyId,
            'token_hash' => hash('sha256', $token),
            'label' => $label,
            'status' => 'active',
        ]);
        Audit::log('calendar.subscription_create', 'calendar_subscription', $id, [
            'family_id' => $familyId,
        ], $userId);

        return ['id' => $id, 'token' => $token, 'label' => $label, 'family_id' => $familyId];
    }

    /** @return list<array<string,mixed>> */
    public static function listForUser(int $userId): array
    {
        return Db::fetchAll(
            'SELECT cs.id, cs.family_id, cs.label, cs.status, cs.created_at, cs.revoked_at, f.name AS family_name
             FROM calendar_subscriptions cs
             LEFT JOIN families f ON f.id = cs.family_id
             WHERE cs.user_id = ?
             ORDER BY cs.id DESC LIMIT 30',
            [$userId]
        );
    }

    public static function revoke(int $userId, int $subId): void
    {
        $updated = Db::update(
            'calendar_subscriptions',
            ['status' => 'revoked', 'revoked_at' => date('Y-m-d H:i:s')],
            'id = ? AND user_id = ? AND status = ?',
            [$subId, $userId, 'active']
        );
        if ($updated === 0) {
            throw new HttpException(404, '日历订阅不存在或已撤销');
        }
        Audit::log('calendar.subscription_revoke', 'calendar_subscription', $subId, [], $userId);
    }

    /**
     * 按订阅令牌输出 RFC 5545 VCALENDAR 字符串；无效或已撤销令牌返回 null。
     */
    public static function renderIcsByToken(string $token): ?string
    {
        $token = trim($token);
        if ($token === '' || !preg_match('/^[a-f0-9]{24,128}$/i', $token)) {
            return null;
        }
        $sub = Db::fetch(
            "SELECT cs.*, u.status AS user_status
             FROM calendar_subscriptions cs
             INNER JOIN users u ON u.id = cs.user_id
             WHERE cs.token_hash = ? AND cs.status = 'active' LIMIT 1",
            [hash('sha256', $token)]
        );
        if ($sub === null || ($sub['user_status'] ?? '') !== 'active') {
            return null;
        }

        $userId = (int) $sub['user_id'];
        $familyId = $sub['family_id'] !== null ? (int) $sub['family_id'] : null;
        $events = AnniversaryReminderService::upcomingForUser($userId, 365, null, null);
        if ($familyId !== null) {
            $prefix = '/families/' . $familyId . '/';
            $events = array_values(array_filter(
                $events,
                static fn (array $ev): bool => $ev['kind'] === 'festival' || str_starts_with((string) $ev['link'], $prefix)
            ));
        }
        // 先过滤再限量，避免其它家族事件占满固定 12 条导致家庭日历为空；同时控制响应体积。
        $events = array_slice($events, 0, 500);

        $calName = self::escapeText((string) $sub['label']);
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//YunXuTai//Memorial Calendar//ZH',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . $calName,
            'X-WR-TIMEZONE:Asia/Shanghai',
        ];

        $dtStamp = gmdate('Ymd\THis\Z');
        foreach ($events as $idx => $ev) {
            $dateDigits = str_replace('-', '', (string) $ev['date']);
            if (!preg_match('/^\d{8}$/', $dateDigits)) {
                continue;
            }
            $nextDate = date('Ymd', (int) strtotime((string) $ev['date'] . ' +1 day'));
            $uid = substr(hash('sha256', $sub['id'] . '|' . $ev['kind'] . '|' . $ev['date'] . '|' . $ev['title']), 0, 24)
                . '-' . $idx . '@yunxutai.local';
            $summary = self::escapeText((string) $ev['title'] . '（' . (string) $ev['calendar'] . '）');
            $desc = self::escapeText(trim((string) $ev['subtitle'] . ' ' . url((string) $ev['link'])));

            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . $uid;
            $lines[] = 'DTSTAMP:' . $dtStamp;
            $lines[] = 'DTSTART;VALUE=DATE:' . $dateDigits;
            $lines[] = 'DTEND;VALUE=DATE:' . $nextDate;
            $lines[] = 'SUMMARY:' . $summary;
            $lines[] = 'DESCRIPTION:' . $desc;
            $lines[] = 'BEGIN:VALARM';
            $lines[] = 'TRIGGER:-P1D';
            $lines[] = 'ACTION:DISPLAY';
            $lines[] = 'DESCRIPTION:' . $summary;
            $lines[] = 'END:VALARM';
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        $folded = array_map([self::class, 'foldLine'], $lines);
        return implode("\r\n", $folded) . "\r\n";
    }

    private static function escapeText(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\n"], '\n', $text);
        return str_replace(['\\', ';', ','], ['\\\\', '\;', '\,'], $text);
    }

    /** RFC 5545 要求每行不超过 75 八位组，续行以单个空格开头。 */
    private static function foldLine(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $chunk = '';
        $limit = 75;
        $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $ch) {
            if (strlen($chunk . $ch) > $limit) {
                $out .= ($out === '' ? '' : "\r\n ") . $chunk;
                $chunk = $ch;
                $limit = 74;
            } else {
                $chunk .= $ch;
            }
        }
        if ($chunk !== '') {
            $out .= ($out === '' ? '' : "\r\n ") . $chunk;
        }
        return $out;
    }
}
