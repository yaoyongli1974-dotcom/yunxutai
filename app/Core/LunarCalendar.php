<?php
declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;

/**
 * 1900–2100 年中国农历历法工具（零外部依赖）。
 * 支持公历⇄农历精准互转、闰月识别、农历中文格式化及传统祭扫节气（清明/中元/寒衣/冬至）推算。
 */
final class LunarCalendar
{
    private const MIN_YEAR = 1900;
    private const MAX_YEAR = 2100;

    /**
     * 1900–2100 年农历压缩编码表：
     * - 低 4 位 (0x0000f)：闰月月份（0 表示无闰月）
     * - 位 4..15 (0x0fff0)：1–12 月大小月（1=30天，0=29天，高位为正月）
     * - 位 16 (0x10000)：闰月大小（1=30天，0=29天）
     *
     * @var list<int>
     */
    private const LUNAR_INFO = [
        0x04bd8, 0x04ae0, 0x0a570, 0x054d5, 0x0d260, 0x0d950, 0x16554, 0x056a0, 0x09ad0, 0x055d2,
        0x04ae0, 0x0a5b6, 0x0a4d0, 0x0d250, 0x1d255, 0x0b540, 0x0d6a0, 0x0ada2, 0x095b0, 0x14977,
        0x04970, 0x0a4b0, 0x0b4b5, 0x06a50, 0x06d40, 0x1ab54, 0x02b60, 0x09570, 0x052f2, 0x04970,
        0x06566, 0x0d4a0, 0x0ea50, 0x06e95, 0x05ad0, 0x02b60, 0x186e3, 0x092e0, 0x1c8d7, 0x0c950,
        0x0d4a0, 0x1d8a6, 0x0b550, 0x056a0, 0x1a5b4, 0x025d0, 0x092d0, 0x0d2b2, 0x0a950, 0x0b557,
        0x06ca0, 0x0b550, 0x15355, 0x04da0, 0x0a5b0, 0x14573, 0x052b0, 0x0a9a8, 0x0e950, 0x06aa0,
        0x0aea6, 0x0ab50, 0x04b60, 0x0aae4, 0x0a570, 0x05260, 0x0f263, 0x0d950, 0x05b57, 0x056a0,
        0x096d0, 0x04dd5, 0x04ad0, 0x0a4d0, 0x0d4d4, 0x0d250, 0x0d558, 0x0b540, 0x0b6a0, 0x195a6,
        0x095b0, 0x049b0, 0x0a974, 0x0a4b0, 0x0b27a, 0x06a50, 0x06d40, 0x0af46, 0x0ab60, 0x09570,
        0x04af5, 0x04970, 0x064b0, 0x074a3, 0x0ea50, 0x06b58, 0x055c0, 0x0ab60, 0x096d5, 0x092e0,
        0x0c960, 0x0d954, 0x0d4a0, 0x0da50, 0x07552, 0x056a0, 0x0abb7, 0x025d0, 0x092d0, 0x0cab5,
        0x0a950, 0x0b4a0, 0x0baa4, 0x0ad50, 0x055d9, 0x04ba0, 0x0a5b0, 0x15176, 0x052b0, 0x0a930,
        0x07954, 0x06aa0, 0x0ad50, 0x05b52, 0x04b60, 0x0a6e6, 0x0a4e0, 0x0d260, 0x0ea65, 0x0d530,
        0x05aa0, 0x076a3, 0x096d0, 0x04afb, 0x04ad0, 0x0a4d0, 0x1d0b6, 0x0d250, 0x0d520, 0x0dd45,
        0x0b5a0, 0x056d0, 0x055b2, 0x049b0, 0x0a577, 0x0a4b0, 0x0aa50, 0x1b255, 0x06d20, 0x0ada0,
        0x14b63, 0x09370, 0x049f8, 0x04970, 0x064b0, 0x168a6, 0x0ea50, 0x06b20, 0x1a6c4, 0x0aae0,
        0x0a2e0, 0x0d2e3, 0x0c960, 0x0d557, 0x0d4a0, 0x0da50, 0x05d55, 0x056a0, 0x0a6d0, 0x055d4,
        0x052d0, 0x0a9b8, 0x0a950, 0x0b4a0, 0x0b6a6, 0x0ad50, 0x055a0, 0x0aba4, 0x0a5b0, 0x052b0,
        0x0b273, 0x06930, 0x07337, 0x06aa0, 0x0ad50, 0x14b55, 0x04b60, 0x0a570, 0x054e4, 0x0d160,
        0x0e968, 0x0d520, 0x0daa0, 0x16aa6, 0x056d0, 0x04ae0, 0x0a9d4, 0x0a2d0, 0x0d150, 0x0f252,
        0x0d520,
    ];

    private const MONTH_NAMES = ['', '正月', '二月', '三月', '四月', '五月', '六月', '七月', '八月', '九月', '十月', '冬月', '腊月'];
    private const DAY_NAMES = [
        '', '初一', '初二', '初三', '初四', '初五', '初六', '初七', '初八', '初九', '初十',
        '十一', '十二', '十三', '十四', '十五', '十六', '十七', '十八', '十九', '二十',
        '廿一', '廿二', '廿三', '廿四', '廿五', '廿六', '廿七', '廿八', '廿九', '三十',
    ];

    public static function leapMonth(int $lunarYear): int
    {
        if ($lunarYear < self::MIN_YEAR || $lunarYear > self::MAX_YEAR) {
            return 0;
        }
        return self::LUNAR_INFO[$lunarYear - self::MIN_YEAR] & 0x0f;
    }

    public static function leapDays(int $lunarYear): int
    {
        if (self::leapMonth($lunarYear) === 0) {
            return 0;
        }
        return (self::LUNAR_INFO[$lunarYear - self::MIN_YEAR] & 0x10000) !== 0 ? 30 : 29;
    }

    public static function monthDays(int $lunarYear, int $month): int
    {
        if ($lunarYear < self::MIN_YEAR || $lunarYear > self::MAX_YEAR || $month < 1 || $month > 12) {
            return 0;
        }
        return (self::LUNAR_INFO[$lunarYear - self::MIN_YEAR] & (0x10000 >> $month)) !== 0 ? 30 : 29;
    }

    public static function yearDays(int $lunarYear): int
    {
        $sum = 348;
        $info = self::LUNAR_INFO[$lunarYear - self::MIN_YEAR];
        for ($mask = 0x8000; $mask > 0x08; $mask >>= 1) {
            if (($info & $mask) !== 0) {
                $sum += 1;
            }
        }
        return $sum + self::leapDays($lunarYear);
    }

    /**
     * 公历转农历。超出 1900–2100 范围返回 null。
     *
     * @return array{year:int,month:int,day:int,is_leap:bool,label:string}|null
     */
    public static function solarToLunar(int $year, int $month, int $day): ?array
    {
        if (!checkdate($month, $day, $year)) {
            return null;
        }
        $base = new DateTimeImmutable('1900-01-31');
        $target = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
        $offset = (int) $base->diff($target)->format('%r%a');
        if ($offset < 0) {
            return null;
        }

        $lunarYear = self::MIN_YEAR;
        while ($lunarYear <= self::MAX_YEAR) {
            $daysInYear = self::yearDays($lunarYear);
            if ($offset < $daysInYear) {
                break;
            }
            $offset -= $daysInYear;
            $lunarYear++;
        }
        if ($lunarYear > self::MAX_YEAR) {
            return null;
        }

        $leap = self::leapMonth($lunarYear);
        $isLeap = false;
        $lunarMonth = 1;
        while ($lunarMonth <= 12) {
            $daysInMonth = ($isLeap)
                ? self::leapDays($lunarYear)
                : self::monthDays($lunarYear, $lunarMonth);

            if ($offset < $daysInMonth) {
                break;
            }
            $offset -= $daysInMonth;

            if ($leap > 0 && $lunarMonth === $leap && !$isLeap) {
                $isLeap = true;
            } else {
                if ($isLeap) {
                    $isLeap = false;
                }
                $lunarMonth++;
            }
        }

        $lunarDay = $offset + 1;
        return [
            'year' => $lunarYear,
            'month' => $lunarMonth,
            'day' => $lunarDay,
            'is_leap' => $isLeap,
            'label' => self::formatLunar($lunarMonth, $lunarDay, $isLeap),
        ];
    }

    /**
     * 农历转公历（返回 YYYY-MM-DD）。若当年该月只有 29 天而输入 30，自动收敛为 29（民间习俗）；
     * 若请求闰月但当年无此闰月，回退到平月。
     */
    public static function lunarToSolar(int $lunarYear, int $lunarMonth, int $lunarDay, bool $isLeap = false): ?string
    {
        if ($lunarYear < self::MIN_YEAR || $lunarYear > self::MAX_YEAR || $lunarMonth < 1 || $lunarMonth > 12 || $lunarDay < 1 || $lunarDay > 30) {
            return null;
        }

        $offset = 0;
        for ($y = self::MIN_YEAR; $y < $lunarYear; $y++) {
            $offset += self::yearDays($y);
        }

        $leap = self::leapMonth($lunarYear);
        $useLeap = $isLeap && $leap === $lunarMonth;

        for ($m = 1; $m < $lunarMonth; $m++) {
            $offset += self::monthDays($lunarYear, $m);
            if ($leap === $m) {
                $offset += self::leapDays($lunarYear);
            }
        }
        if ($useLeap) {
            $offset += self::monthDays($lunarYear, $lunarMonth);
            $maxDay = self::leapDays($lunarYear);
        } else {
            $maxDay = self::monthDays($lunarYear, $lunarMonth);
        }

        $actualDay = min($lunarDay, $maxDay);
        $offset += ($actualDay - 1);

        $base = new DateTimeImmutable('1900-01-31');
        return $base->modify('+' . $offset . ' days')->format('Y-m-d');
    }

    /**
     * 计算从 $fromDate（YYYY-MM-DD）起最近一次出现该农历月日的公历日期。
     */
    public static function nextSolarDateForLunar(int $lunarMonth, int $lunarDay, bool $isLeap, string $fromDate): ?string
    {
        $year = (int) substr($fromDate, 0, 4);
        foreach ([$year - 1, $year, $year + 1] as $ly) {
            $candidate = self::lunarToSolar($ly, $lunarMonth, $lunarDay, $isLeap);
            if ($candidate !== null && $candidate >= $fromDate) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * 返回指定公历年的传统祭扫节气列表（清明、中元、寒衣、冬至）。
     *
     * @return list<array{key:string,name:string,date:string,note:string}>
     */
    public static function traditionalFestivalsForYear(int $year): array
    {
        $items = [];
        // 清明：2000–2099 通用寿星天文公式 int(Y*0.2422 + 4.81) - int(Y/4)
        $y2 = $year % 100;
        $cQingming = $year >= 2000 ? 4.81 : 5.59;
        $qingmingDay = (int) floor($y2 * 0.2422 + $cQingming) - (int) floor($y2 / 4);
        $items[] = [
            'key' => 'qingming',
            'name' => '清明节',
            'date' => sprintf('%04d-04-%02d', $year, max(4, min(6, $qingmingDay))),
            'note' => '慎终追远，扫墓踏青追思先人',
        ];

        $zhongyuan = self::lunarToSolar($year, 7, 15, false);
        if ($zhongyuan !== null && (int) substr($zhongyuan, 0, 4) === $year) {
            $items[] = [
                'key' => 'zhongyuan',
                'name' => '中元节（农历七月十五）',
                'date' => $zhongyuan,
                'note' => '传统中元追思日',
            ];
        }

        $hanyi = self::lunarToSolar($year, 10, 1, false);
        if ($hanyi !== null && (int) substr($hanyi, 0, 4) === $year) {
            $items[] = [
                'key' => 'hanyi',
                'name' => '寒衣节（农历十月初一）',
                'date' => $hanyi,
                'note' => '初冬添衣，寄托思念',
            ];
        }

        $cDongzhi = $year >= 2000 ? 21.94 : 22.60;
        $dongzhiDay = (int) floor($y2 * 0.2422 + $cDongzhi) - (int) floor($y2 / 4);
        $items[] = [
            'key' => 'dongzhi',
            'name' => '冬至',
            'date' => sprintf('%04d-12-%02d', $year, max(21, min(23, $dongzhiDay))),
            'note' => '冬至祭祖，感念亲恩',
        ];

        return $items;
    }

    public static function formatLunar(int $month, int $day, bool $isLeap = false): string
    {
        $m = self::MONTH_NAMES[$month] ?? ($month . '月');
        $d = self::DAY_NAMES[$day] ?? ($day . '日');
        return '农历' . ($isLeap ? '闰' : '') . $m . $d;
    }

    public static function formatSolarAsLunar(?string $solarDate): ?string
    {
        if ($solarDate === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $solarDate, $m) !== 1) {
            return null;
        }
        $res = self::solarToLunar((int) $m[1], (int) $m[2], (int) $m[3]);
        return $res !== null ? $res['label'] : null;
    }
}
