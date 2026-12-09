<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 纪念馆与数字展馆克制视觉主题目录。
 */
final class Theme
{
    public const THEMES = [
        'ink' => [
            'label' => '墨韵（默认）',
            'desc' => '温润米宣与松墨主调，端庄静谧',
            'swatch' => '#f7f3ea',
            'accent' => '#5d6f55',
        ],
        'paper' => [
            'label' => '素宣',
            'desc' => '素雅冷白与浅灰印记，清朗明净',
            'swatch' => '#faf9f6',
            'accent' => '#4a5568',
        ],
        'pine' => [
            'label' => '松烟',
            'desc' => '深沉黛青与青苔底色，古朴沉稳',
            'swatch' => '#eef2ec',
            'accent' => '#2f4b3c',
        ],
        'celadon' => [
            'label' => '青瓷',
            'desc' => '温雅天青釉色与黛墨字阶，清润怀远',
            'swatch' => '#eff4f2',
            'accent' => '#3c6e71',
        ],
    ];

    /** @return array<string,array{label:string,desc:string,swatch:string,accent:string}> */
    public static function all(): array
    {
        return self::THEMES;
    }

    public static function normalize(?string $theme): string
    {
        $key = strtolower(trim((string) $theme));
        return isset(self::THEMES[$key]) ? $key : 'ink';
    }

    public static function bodyClass(?string $theme): string
    {
        $key = self::normalize($theme);
        return $key === 'ink' ? '' : 'theme-' . $key;
    }
}
