<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\LunarCalendar;
use DateTimeImmutable;

/**
 * 农历/公历诞辰、忌日与传统祭扫节气提醒服务。
 * 复用 NotificationService（type=anniversary + dedupe_key 幂等去重），同一提醒绝不重复发送。
 */
final class AnniversaryReminderService
{
    /**
     * 查询某用户未来 $daysAhead 天内的纪念日与传统祭扫节气（用于仪表盘展示）。
     *
     * @param int|null $limit 最多返回条数；null 表示不截断（供日历订阅先过滤后限量）
     * @return list<array{kind:string,calendar:string,title:string,date:string,days_left:int,subtitle:string,link:string}>
     */
    public static function upcomingForUser(int $userId, int $daysAhead = 30, ?string $today = null, ?int $limit = 12): array
    {
        $todayDate = self::normalizeDate($today);
        $todayObj = new DateTimeImmutable($todayDate);
        $endDate = $todayObj->modify('+' . max(0, $daysAhead) . ' days')->format('Y-m-d');
        $events = [];

        // 1. 用户参与的纪念馆（公历与可选农历）
        $memorials = self::fetchUserMemorialsWithLunar($userId);
        foreach ($memorials as $m) {
            $name = (string) $m['full_name'];
            $link = '/m/' . (string) $m['slug'];
            self::collectPersonDates($events, $name, $link, $m, $todayDate, $endDate, $todayObj);
        }

        // 2. 用户参与的家族人物
        try {
            $persons = self::fetchUserFamilyPersonsWithLunar($userId);
            foreach ($persons as $p) {
                $name = (string) $p['name'];
                $link = '/families/' . (int) $p['family_id'] . '/persons/' . (int) $p['id'];
                self::collectPersonDates($events, $name, $link, $p, $todayDate, $endDate, $todayObj);
            }
        } catch (\Throwable) {
            // 2.0 表尚未就绪时静默跳过
        }

        // 3. 传统祭扫节气（今年与次年）
        $year = (int) substr($todayDate, 0, 4);
        foreach ([$year, $year + 1] as $y) {
            foreach (LunarCalendar::traditionalFestivalsForYear($y) as $festival) {
                if ($festival['date'] >= $todayDate && $festival['date'] <= $endDate) {
                    $events[] = [
                        'kind' => 'festival',
                        'calendar' => '传统节气',
                        'title' => $festival['name'],
                        'date' => $festival['date'],
                        'days_left' => self::daysBetween($todayObj, $festival['date']),
                        'subtitle' => $festival['note'],
                        'link' => '/dashboard',
                    ];
                }
            }
        }

        usort($events, static fn (array $a, array $b): int => [$a['days_left'], $a['title']] <=> [$b['days_left'], $b['title']]);
        if ($limit === null) {
            return $events;
        }
        return array_slice($events, 0, max(0, $limit));
    }

    /**
     * 派发到期提醒（由 bin/anniversary-remind.php 每日定时执行）。
     *
     * @param list<int> $leadDays 提前天数（默认 [7, 0]：提前 7 天与当天）
     * @return array{date:string,matched:int,sent:int,dry_run:bool,items:list<array<string,mixed>>}
     */
    public static function dispatchDueReminders(?string $today = null, array $leadDays = [7, 0], bool $dryRun = false): array
    {
        $todayDate = self::normalizeDate($today);
        $todayObj = new DateTimeImmutable($todayDate);
        $leadSet = array_values(array_unique(array_map(static fn ($d): int => max(0, (int) $d), $leadDays)));
        $maxLead = $leadSet === [] ? 0 : max($leadSet);
        $endDate = $todayObj->modify('+' . $maxLead . ' days')->format('Y-m-d');

        $matched = [];
        $sent = 0;

        // A. 纪念馆成员提醒
        $rows = Db::fetchAll(
            "SELECT mm.user_id, m.id AS memorial_id, m.slug, m.title, d.full_name, d.birth_date, d.death_date,
                    d.birth_lunar_month, d.birth_lunar_day, d.birth_lunar_leap,
                    d.death_lunar_month, d.death_lunar_day, d.death_lunar_leap
             FROM memorial_members mm
             JOIN memorials m ON m.id = mm.memorial_id
             JOIN person_directory d ON d.deceased_id = m.deceased_id
             JOIN users u ON u.id = mm.user_id
             WHERE mm.status = 'active' AND m.status = 'active' AND u.status = 'active'"
        );
        foreach ($rows as $row) {
            $tmp = [];
            self::collectPersonDates($tmp, (string) $row['full_name'], '/m/' . (string) $row['slug'], $row, $todayDate, $endDate, $todayObj);
            foreach ($tmp as $ev) {
                if (!in_array($ev['days_left'], $leadSet, true)) {
                    continue;
                }
                $when = $ev['days_left'] === 0 ? '今天' : ('还有 ' . $ev['days_left'] . ' 天');
                $dedupeKey = sprintf('anniv:memorial:%d:user:%d:%s:%s:lead%d', (int) $row['memorial_id'], (int) $row['user_id'], $ev['kind'], $ev['date'], $ev['days_left']);
                $item = [
                    'user_id' => (int) $row['user_id'],
                    'family_id' => null,
                    'title' => $ev['title'] . '（' . $when . '）',
                    'body' => sprintf('%s（%s）将在 %s 到来。%s', $ev['title'], $ev['calendar'], $ev['date'], $ev['subtitle']),
                    'link' => $ev['link'],
                    'dedupe_key' => $dedupeKey,
                ];
                $matched[] = $item;
                if (!$dryRun) {
                    NotificationService::emit(null, $item['user_id'], 'anniversary', $item['title'], $item['body'], $item['link'], true, $dedupeKey);
                    $sent++;
                }
            }
        }

        // B. 家族人物提醒
        $personRows = Db::fetchAll(
            "SELECT fm.user_id, fm.family_id, fp.id AS person_id, fp.name, fp.birth_date, fp.death_date,
                    fp.birth_lunar_month, fp.birth_lunar_day, fp.birth_lunar_leap,
                    fp.death_lunar_month, fp.death_lunar_day, fp.death_lunar_leap
             FROM family_members fm
             JOIN families f ON f.id = fm.family_id
             JOIN family_persons fp ON fp.family_id = fm.family_id
             JOIN users u ON u.id = fm.user_id
             WHERE fm.status = 'active' AND f.status = 'active' AND fp.deleted_at IS NULL AND u.status = 'active'"
        );
        foreach ($personRows as $row) {
            $tmp = [];
            $link = '/families/' . (int) $row['family_id'] . '/persons/' . (int) $row['person_id'];
            self::collectPersonDates($tmp, (string) $row['name'], $link, $row, $todayDate, $endDate, $todayObj);
            foreach ($tmp as $ev) {
                if (!in_array($ev['days_left'], $leadSet, true)) {
                    continue;
                }
                $when = $ev['days_left'] === 0 ? '今天' : ('还有 ' . $ev['days_left'] . ' 天');
                $dedupeKey = sprintf('anniv:person:%d:user:%d:%s:%s:lead%d', (int) $row['person_id'], (int) $row['user_id'], $ev['kind'], $ev['date'], $ev['days_left']);
                $item = [
                    'user_id' => (int) $row['user_id'],
                    'family_id' => (int) $row['family_id'],
                    'title' => $ev['title'] . '（' . $when . '）',
                    'body' => sprintf('%s（%s）将在 %s 到来。%s', $ev['title'], $ev['calendar'], $ev['date'], $ev['subtitle']),
                    'link' => $ev['link'],
                    'dedupe_key' => $dedupeKey,
                ];
                $matched[] = $item;
                if (!$dryRun) {
                    NotificationService::emit($item['family_id'], $item['user_id'], 'anniversary', $item['title'], $item['body'], $item['link'], true, $dedupeKey);
                    $sent++;
                }
            }
        }

        // C. 传统祭扫节气（仅通知有活跃纪念馆或家族的用户）
        $year = (int) substr($todayDate, 0, 4);
        $festivals = array_merge(LunarCalendar::traditionalFestivalsForYear($year), LunarCalendar::traditionalFestivalsForYear($year + 1));
        $dueFestivals = [];
        foreach ($festivals as $f) {
            if ($f['date'] >= $todayDate && $f['date'] <= $endDate) {
                $daysLeft = self::daysBetween($todayObj, $f['date']);
                if (in_array($daysLeft, $leadSet, true)) {
                    $dueFestivals[] = $f + ['days_left' => $daysLeft];
                }
            }
        }
        if ($dueFestivals !== []) {
            $userIds = Db::fetchAll(
                "SELECT DISTINCT user_id FROM (
                    SELECT mm.user_id FROM memorial_members mm JOIN users u ON u.id = mm.user_id WHERE mm.status = 'active' AND u.status = 'active'
                    UNION
                    SELECT fm.user_id FROM family_members fm JOIN users u ON u.id = fm.user_id WHERE fm.status = 'active' AND u.status = 'active'
                ) t"
            );
            foreach ($dueFestivals as $f) {
                $when = $f['days_left'] === 0 ? '今天' : ('还有 ' . $f['days_left'] . ' 天');
                foreach ($userIds as $uRow) {
                    $uid = (int) $uRow['user_id'];
                    $dedupeKey = sprintf('anniv:festival:%s:%s:user:%d:lead%d', $f['key'], $f['date'], $uid, $f['days_left']);
                    $item = [
                        'user_id' => $uid,
                        'family_id' => null,
                        'title' => $f['name'] . '（' . $when . '）',
                        'body' => sprintf('%s（%s）：%s。可在思念之时回馆献花、寄语。', $f['name'], $f['date'], $f['note']),
                        'link' => '/dashboard',
                        'dedupe_key' => $dedupeKey,
                    ];
                    $matched[] = $item;
                    if (!$dryRun) {
                        NotificationService::emit(null, $uid, 'anniversary', $item['title'], $item['body'], $item['link'], true, $dedupeKey);
                        $sent++;
                    }
                }
            }
        }

        return [
            'date' => $todayDate,
            'matched' => count($matched),
            'sent' => $sent,
            'dry_run' => $dryRun,
            'items' => $matched,
        ];
    }

    /**
     * 读取某逝者的农历生卒日期（若迁移尚未执行则安全返回空数组）。
     *
     * @return array<string,int|null>
     */
    public static function deceasedLunarDates(int $deceasedId): array
    {
        try {
            $row = Db::fetch(
                'SELECT birth_lunar_month, birth_lunar_day, birth_lunar_leap,
                        death_lunar_month, death_lunar_day, death_lunar_leap
                 FROM person_directory WHERE person_id = ? LIMIT 1',
                [$deceasedId]
            );
            if ($row === null) {
                return [];
            }
            return [
                'birth_lunar_month' => $row['birth_lunar_month'] !== null ? (int) $row['birth_lunar_month'] : null,
                'birth_lunar_day' => $row['birth_lunar_day'] !== null ? (int) $row['birth_lunar_day'] : null,
                'birth_lunar_leap' => (int) ($row['birth_lunar_leap'] ?? 0),
                'death_lunar_month' => $row['death_lunar_month'] !== null ? (int) $row['death_lunar_month'] : null,
                'death_lunar_day' => $row['death_lunar_day'] !== null ? (int) $row['death_lunar_day'] : null,
                'death_lunar_leap' => (int) ($row['death_lunar_leap'] ?? 0),
            ];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 更新逝者的农历生卒日期（校验合法范围 1–12 月 / 1–30 日）。
     *
     * @param array<string,mixed> $input
     */
    public static function saveDeceasedLunarDates(int $deceasedId, array $input): void
    {
        $bm = self::nullableInt($input['birth_lunar_month'] ?? null, 1, 12);
        $bd = self::nullableInt($input['birth_lunar_day'] ?? null, 1, 30);
        $bl = ($bm !== null && $bd !== null && !empty($input['birth_lunar_leap'])) ? 1 : 0;
        if ($bm === null || $bd === null) {
            $bm = null;
            $bd = null;
            $bl = 0;
        }

        $dm = self::nullableInt($input['death_lunar_month'] ?? null, 1, 12);
        $dd = self::nullableInt($input['death_lunar_day'] ?? null, 1, 30);
        $dl = ($dm !== null && $dd !== null && !empty($input['death_lunar_leap'])) ? 1 : 0;
        if ($dm === null || $dd === null) {
            $dm = null;
            $dd = null;
            $dl = 0;
        }

        try {
            Db::update('persons', [
                'birth_lunar_month' => $bm,
                'birth_lunar_day' => $bd,
                'birth_lunar_leap' => $bl,
                'death_lunar_month' => $dm,
                'death_lunar_day' => $dd,
                'death_lunar_leap' => $dl,
            ], 'id = ?', [$deceasedId]);
        } catch (\Throwable) {
            // 迁移尚未应用时不阻断资料保存
        }
    }

    /**
     * @param list<array{kind:string,calendar:string,title:string,date:string,days_left:int,subtitle:string,link:string}> $events
     * @param array<string,mixed> $row
     */
    private static function collectPersonDates(
        array &$events,
        string $name,
        string $link,
        array $row,
        string $todayDate,
        string $endDate,
        DateTimeImmutable $todayObj
    ): void {
        // 忌日（优先按农历，如有；同时也支持公历忌日）
        $dm = isset($row['death_lunar_month']) ? (int) $row['death_lunar_month'] : null;
        $dd = isset($row['death_lunar_day']) ? (int) $row['death_lunar_day'] : null;
        $dl = !empty($row['death_lunar_leap']);
        if ($dm !== null && $dd !== null) {
            $next = LunarCalendar::nextSolarDateForLunar($dm, $dd, $dl, $todayDate);
            if ($next !== null && $next <= $endDate) {
                $events[] = [
                    'kind' => 'death_lunar',
                    'calendar' => LunarCalendar::formatLunar($dm, $dd, $dl),
                    'title' => $name . ' · 农历忌日',
                    'date' => $next,
                    'days_left' => self::daysBetween($todayObj, $next),
                    'subtitle' => '按农历推算对应公历 ' . $next,
                    'link' => $link,
                ];
            }
        }
        $deathDate = (string) ($row['death_date'] ?? '');
        if (preg_match('/^\d{4}-(\d{2})-(\d{2})$/', $deathDate, $m) === 1) {
            $next = self::nextSolarAnniversary((int) $m[1], (int) $m[2], $todayDate);
            if ($next !== null && $next <= $endDate) {
                $years = (int) substr($next, 0, 4) - (int) substr($deathDate, 0, 4);
                $events[] = [
                    'kind' => 'death_solar',
                    'calendar' => '公历 ' . $m[1] . '月' . $m[2] . '日',
                    'title' => $name . ' · ' . ($years > 0 ? "逝世 {$years} 周年" : '忌日'),
                    'date' => $next,
                    'days_left' => self::daysBetween($todayObj, $next),
                    'subtitle' => '逝世日期：' . $deathDate,
                    'link' => $link,
                ];
            }
        }

        // 诞辰（农历 + 公历）
        $bm = isset($row['birth_lunar_month']) ? (int) $row['birth_lunar_month'] : null;
        $bd = isset($row['birth_lunar_day']) ? (int) $row['birth_lunar_day'] : null;
        $bl = !empty($row['birth_lunar_leap']);
        if ($bm !== null && $bd !== null) {
            $next = LunarCalendar::nextSolarDateForLunar($bm, $bd, $bl, $todayDate);
            if ($next !== null && $next <= $endDate) {
                $events[] = [
                    'kind' => 'birth_lunar',
                    'calendar' => LunarCalendar::formatLunar($bm, $bd, $bl),
                    'title' => $name . ' · 农历诞辰',
                    'date' => $next,
                    'days_left' => self::daysBetween($todayObj, $next),
                    'subtitle' => '按农历推算对应公历 ' . $next,
                    'link' => $link,
                ];
            }
        }
        $birthDate = (string) ($row['birth_date'] ?? '');
        if (preg_match('/^\d{4}-(\d{2})-(\d{2})$/', $birthDate, $m) === 1) {
            $next = self::nextSolarAnniversary((int) $m[1], (int) $m[2], $todayDate);
            if ($next !== null && $next <= $endDate) {
                $events[] = [
                    'kind' => 'birth_solar',
                    'calendar' => '公历 ' . $m[1] . '月' . $m[2] . '日',
                    'title' => $name . ' · 诞辰纪念日',
                    'date' => $next,
                    'days_left' => self::daysBetween($todayObj, $next),
                    'subtitle' => '出生日期：' . $birthDate,
                    'link' => $link,
                ];
            }
        }
    }

    private static function nextSolarAnniversary(int $month, int $day, string $fromDate): ?string
    {
        $year = (int) substr($fromDate, 0, 4);
        foreach ([$year, $year + 1] as $y) {
            $d = $day;
            if ($month === 2 && $day === 29 && !checkdate(2, 29, $y)) {
                $d = 28;
            }
            if (!checkdate($month, $d, $y)) {
                continue;
            }
            $candidate = sprintf('%04d-%02d-%02d', $y, $month, $d);
            if ($candidate >= $fromDate) {
                return $candidate;
            }
        }
        return null;
    }

    private static function daysBetween(DateTimeImmutable $from, string $toDate): int
    {
        return max(0, (int) $from->diff(new DateTimeImmutable($toDate))->format('%r%a'));
    }

    private static function normalizeDate(?string $date): string
    {
        if ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
            return $date;
        }
        return date('Y-m-d');
    }

    private static function nullableInt(mixed $value, int $min, int $max): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = (int) $value;
        return ($n >= $min && $n <= $max) ? $n : null;
    }

    /** @return list<array<string,mixed>> */
    private static function fetchUserMemorialsWithLunar(int $userId): array
    {
        try {
            return Db::fetchAll(
                "SELECT m.id, m.slug, d.full_name, d.birth_date, d.death_date,
                        d.birth_lunar_month, d.birth_lunar_day, d.birth_lunar_leap,
                        d.death_lunar_month, d.death_lunar_day, d.death_lunar_leap
                 FROM memorial_members mm
                 JOIN memorials m ON m.id = mm.memorial_id
                 JOIN person_directory d ON d.deceased_id = m.deceased_id
                 WHERE mm.user_id = ? AND mm.status = 'active' AND m.status = 'active'
                 LIMIT 200",
                [$userId]
            );
        } catch (\Throwable) {
            return Db::fetchAll(
                "SELECT m.id, m.slug, d.full_name, d.birth_date, d.death_date
                 FROM memorial_members mm
                 JOIN memorials m ON m.id = mm.memorial_id
                 JOIN person_directory d ON d.deceased_id = m.deceased_id
                 WHERE mm.user_id = ? AND mm.status = 'active' AND m.status = 'active'
                 LIMIT 200",
                [$userId]
            );
        }
    }

    /** @return list<array<string,mixed>> */
    private static function fetchUserFamilyPersonsWithLunar(int $userId): array
    {
        try {
            return Db::fetchAll(
                "SELECT fp.id, fp.family_id, fp.name, fp.birth_date, fp.death_date,
                        fp.birth_lunar_month, fp.birth_lunar_day, fp.birth_lunar_leap,
                        fp.death_lunar_month, fp.death_lunar_day, fp.death_lunar_leap
                 FROM family_members fm
                 JOIN families f ON f.id = fm.family_id
                 JOIN family_persons fp ON fp.family_id = fm.family_id
                 WHERE fm.user_id = ? AND fm.status = 'active' AND f.status = 'active' AND fp.deleted_at IS NULL
                 LIMIT 300",
                [$userId]
            );
        } catch (\Throwable) {
            return [];
        }
    }
}
