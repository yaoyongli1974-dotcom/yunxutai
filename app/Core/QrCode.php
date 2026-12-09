<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * 纯 PHP 原生 QR Code 编码器（ISO/IEC 18004，Byte Mode，纠错等级 M，Version 1–10）。
 * 零外部依赖，输出标准矢量 SVG，避免把私密/未收录链接泄露给第三方二维码服务。
 */
final class QrCode
{
    /**
     * Version 1–10（EC Level M）配置：
     * [总数据码字数, 每块EC码字数, 组1块数, 组1每块数据数, 组2块数, 组2每块数据数, 对齐图形中心坐标列表]
     *
     * @var array<int,array{0:int,1:int,2:int,3:int,4:int,5:int,6:list<int>}>
     */
    private const VERSION_M = [
        1  => [16,  10, 1, 16, 0, 0,  []],
        2  => [28,  16, 1, 28, 0, 0,  [6, 18]],
        3  => [44,  26, 1, 44, 0, 0,  [6, 22]],
        4  => [64,  18, 2, 32, 0, 0,  [6, 26]],
        5  => [86,  24, 2, 43, 0, 0,  [6, 30]],
        6  => [108, 16, 4, 27, 0, 0,  [6, 34]],
        7  => [124, 18, 4, 31, 0, 0,  [6, 22, 38]],
        8  => [154, 22, 2, 38, 2, 39, [6, 24, 42]],
        9  => [182, 22, 3, 36, 2, 37, [6, 26, 46]],
        10 => [216, 26, 4, 43, 1, 44, [6, 28, 50]],
    ];

    /** EC Level M (00) + Mask 0..7 对应的 15-bit 格式信息（已 XOR 0x5412） */
    private const FORMAT_INFO_M = [
        0 => 0x5412,
        1 => 0x5125,
        2 => 0x5e7c,
        3 => 0x5b4b,
        4 => 0x45f9,
        5 => 0x40ce,
        6 => 0x4f97,
        7 => 0x4aa0,
    ];

    /** Version 7..10 的 18-bit 版本信息 */
    private const VERSION_INFO = [
        7  => 0x07c94,
        8  => 0x085bc,
        9  => 0x09a99,
        10 => 0x0a4d3,
    ];

    /** @return array<int,array<int,int>> */
    public static function matrix(string $text): array
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        $len = count($bytes);
        $version = self::pickVersion($len);
        $spec = self::VERSION_M[$version];
        $size = 17 + $version * 4;

        $codewords = self::encodeData($bytes, $version, $spec[0]);
        $finalStream = self::buildFinalStream($codewords, $spec);

        $modules = array_fill(0, $size, array_fill(0, $size, 0));
        $isFunction = array_fill(0, $size, array_fill(0, $size, false));

        self::drawFunctionPatterns($modules, $isFunction, $version, $size, $spec[6]);
        self::drawCodewords($modules, $isFunction, $finalStream, $size);

        $bestPenalty = PHP_INT_MAX;
        $bestModules = $modules;

        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = self::applyMask($modules, $isFunction, $size, $mask);
            self::drawFormatBits($candidate, $size, self::FORMAT_INFO_M[$mask]);
            if (isset(self::VERSION_INFO[$version])) {
                self::drawVersionBits($candidate, $size, self::VERSION_INFO[$version]);
            }
            $penalty = self::penaltyScore($candidate, $size);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $bestModules = $candidate;
            }
        }

        return $bestModules;
    }

    public static function svg(string $text, int $quietZone = 4, string $dark = '#272119', string $light = '#fbf8f1'): string
    {
        $grid = self::matrix($text);
        $size = count($grid);
        $total = $size + $quietZone * 2;

        $paths = [];
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($grid[$y][$x] === 1) {
                    $px = $x + $quietZone;
                    $py = $y + $quietZone;
                    $paths[] = "M{$px},{$py}h1v1h-1z";
                }
            }
        }

        $d = implode('', $paths);
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" shape-rendering="crispEdges" role="img" aria-label="纪念馆二维码">'
            . '<rect width="' . $total . '" height="' . $total . '" fill="' . htmlspecialchars($light, ENT_QUOTES, 'UTF-8') . '"/>'
            . '<path d="' . $d . '" fill="' . htmlspecialchars($dark, ENT_QUOTES, 'UTF-8') . '"/>'
            . '</svg>';
    }

    private static function pickVersion(int $byteLen): int
    {
        foreach (self::VERSION_M as $ver => $spec) {
            $headerBits = 4 + ($ver <= 9 ? 8 : 16);
            $capacityBytes = intdiv($spec[0] * 8 - $headerBits, 8);
            if ($byteLen <= $capacityBytes) {
                return $ver;
            }
        }
        throw new RuntimeException('二维码内容超过最大容量（213 字节）');
    }

    /**
     * @param list<int> $bytes
     * @return list<int>
     */
    private static function encodeData(array $bytes, int $version, int $dataCapacity): array
    {
        $bits = [];
        // Byte mode = 0100
        self::pushBits($bits, 0b0100, 4);
        self::pushBits($bits, count($bytes), $version <= 9 ? 8 : 16);
        foreach ($bytes as $b) {
            self::pushBits($bits, $b, 8);
        }

        $totalBits = $dataCapacity * 8;
        $terminator = min(4, $totalBits - count($bits));
        self::pushBits($bits, 0, $terminator);

        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }

        $codewords = [];
        $bitCount = count($bits);
        for ($i = 0; $i < $bitCount; $i += 8) {
            $val = 0;
            for ($j = 0; $j < 8; $j++) {
                $val = ($val << 1) | $bits[$i + $j];
            }
            $codewords[] = $val;
        }

        $pad = [0xec, 0x11];
        $padIdx = 0;
        while (count($codewords) < $dataCapacity) {
            $codewords[] = $pad[$padIdx % 2];
            $padIdx++;
        }
        return $codewords;
    }

    /**
     * @param list<int> $codewords
     * @param array{0:int,1:int,2:int,3:int,4:int,5:int,6:list<int>} $spec
     * @return list<int>
     */
    private static function buildFinalStream(array $codewords, array $spec): array
    {
        $ecPerBlock = $spec[1];
        $g1Blocks = $spec[2];
        $g1Len = $spec[3];
        $g2Blocks = $spec[4];
        $g2Len = $spec[5];

        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        for ($i = 0; $i < $g1Blocks; $i++) {
            $block = array_slice($codewords, $offset, $g1Len);
            $offset += $g1Len;
            $dataBlocks[] = $block;
            $ecBlocks[] = self::reedSolomon($block, $ecPerBlock);
        }
        for ($i = 0; $i < $g2Blocks; $i++) {
            $block = array_slice($codewords, $offset, $g2Len);
            $offset += $g2Len;
            $dataBlocks[] = $block;
            $ecBlocks[] = self::reedSolomon($block, $ecPerBlock);
        }

        $result = [];
        $maxDataLen = max($g1Len, $g2Len);
        for ($i = 0; $i < $maxDataLen; $i++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$i])) {
                    $result[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $ecPerBlock; $i++) {
            foreach ($ecBlocks as $ec) {
                $result[] = $ec[$i];
            }
        }
        return $result;
    }

    /**
     * @param list<int> $data
     * @return list<int>
     */
    private static function reedSolomon(array $data, int $degree): array
    {
        $gen = [1];
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $coeff) {
                $next[$j] ^= $coeff;
                $next[$j + 1] ^= self::gfMul($coeff, $root);
            }
            $gen = $next;
            $root = self::gfMul($root, 2);
        }

        $rem = array_fill(0, $degree, 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($rem);
            $rem[] = 0;
            for ($i = 0; $i < $degree; $i++) {
                $rem[$i] ^= self::gfMul($gen[$i + 1], $factor);
            }
        }
        return $rem;
    }

    private static function gfMul(int $a, int $b): int
    {
        $p = 0;
        for ($i = 0; $i < 8; $i++) {
            if (($b & 1) !== 0) {
                $p ^= $a;
            }
            $hi = ($a & 0x80) !== 0;
            $a = ($a << 1) & 0xff;
            if ($hi) {
                $a ^= 0x1d; // 0x11d & 0xff
            }
            $b >>= 1;
        }
        return $p;
    }

    /**
     * @param list<int> $bits
     */
    private static function pushBits(array &$bits, int $val, int $len): void
    {
        for ($i = $len - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    }

    /**
     * @param array<int,array<int,int>> $m
     * @param array<int,array<int,bool>> $fn
     * @param list<int> $alignCenters
     */
    private static function drawFunctionPatterns(array &$m, array &$fn, int $version, int $size, array $alignCenters): void
    {
        // Timing patterns
        for ($i = 0; $i < $size; $i++) {
            self::setFn($m, $fn, 6, $i, ($i % 2 === 0) ? 1 : 0);
            self::setFn($m, $fn, $i, 6, ($i % 2 === 0) ? 1 : 0);
        }

        // Finder patterns + separators
        self::drawFinder($m, $fn, $size, 3, 3);
        self::drawFinder($m, $fn, $size, $size - 4, 3);
        self::drawFinder($m, $fn, $size, 3, $size - 4);

        // Alignment patterns
        $n = count($alignCenters);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue;
                }
                self::drawAlignment($m, $fn, $alignCenters[$i], $alignCenters[$j]);
            }
        }

        // Format information reserved cells + dark module
        for ($i = 0; $i <= 8; $i++) {
            if ($i !== 6) {
                self::setFn($m, $fn, 8, $i, 0);
                self::setFn($m, $fn, $i, 8, 0);
            }
        }
        for ($i = $size - 8; $i < $size; $i++) {
            self::setFn($m, $fn, 8, $i, 0);
            self::setFn($m, $fn, $i, 8, 0);
        }
        self::setFn($m, $fn, 8, $size - 8, 1);

        // Version info reserved cells (Version >= 7)
        if ($version >= 7) {
            for ($i = 0; $i < 6; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    self::setFn($m, $fn, $size - 11 + $j, $i, 0);
                    self::setFn($m, $fn, $i, $size - 11 + $j, 0);
                }
            }
        }
    }

    /**
     * @param array<int,array<int,int>> $m
     * @param array<int,array<int,bool>> $fn
     */
    private static function setFn(array &$m, array &$fn, int $x, int $y, int $val): void
    {
        $m[$y][$x] = $val;
        $fn[$y][$x] = true;
    }

    /**
     * @param array<int,array<int,int>> $m
     * @param array<int,array<int,bool>> $fn
     */
    private static function drawFinder(array &$m, array &$fn, int $size, int $cx, int $cy): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx;
                $y = $cy + $dy;
                if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) {
                    continue;
                }
                $dist = max(abs($dx), abs($dy));
                $val = ($dist !== 2 && $dist !== 4) ? 1 : 0;
                self::setFn($m, $fn, $x, $y, $val);
            }
        }
    }

    /**
     * @param array<int,array<int,int>> $m
     * @param array<int,array<int,bool>> $fn
     */
    private static function drawAlignment(array &$m, array &$fn, int $cx, int $cy): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $dist = max(abs($dx), abs($dy));
                self::setFn($m, $fn, $cx + $dx, $cy + $dy, ($dist !== 1) ? 1 : 0);
            }
        }
    }

    /**
     * @param array<int,array<int,int>> $m
     * @param array<int,array<int,bool>> $fn
     * @param list<int> $stream
     */
    private static function drawCodewords(array &$m, array $fn, array $stream, int $size): void
    {
        $bitIdx = 0;
        $totalBits = count($stream) * 8;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = ((($right + 1) & 2) === 0);
                    $y = $upward ? ($size - 1 - $vert) : $vert;
                    if (!$fn[$y][$x]) {
                        $bit = 0;
                        if ($bitIdx < $totalBits) {
                            $bit = ($stream[$bitIdx >> 3] >> (7 - ($bitIdx & 7))) & 1;
                            $bitIdx++;
                        }
                        $m[$y][$x] = $bit;
                    }
                }
            }
        }
    }

    /**
     * @param array<int,array<int,int>> $m
     * @param array<int,array<int,bool>> $fn
     * @return array<int,array<int,int>>
     */
    private static function applyMask(array $m, array $fn, int $size, int $mask): array
    {
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($fn[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => (($x * $y) % 2) + (($x * $y) % 3) === 0,
                    6 => ((($x * $y) % 2) + (($x * $y) % 3)) % 2 === 0,
                    default => ((($x + $y) % 2) + (($x * $y) % 3)) % 2 === 0,
                };
                if ($invert) {
                    $m[$y][$x] ^= 1;
                }
            }
        }
        return $m;
    }

    /** @param array<int,array<int,int>> $m */
    private static function drawFormatBits(array &$m, int $size, int $bits): void
    {
        // 第一份：左上角周围
        for ($i = 0; $i <= 5; $i++) {
            $m[$i][8] = ($bits >> $i) & 1;
        }
        $m[7][8] = ($bits >> 6) & 1;
        $m[8][8] = ($bits >> 7) & 1;
        $m[8][7] = ($bits >> 8) & 1;
        for ($i = 9; $i < 15; $i++) {
            $m[8][14 - $i] = ($bits >> $i) & 1;
        }

        // 第二份：右上 + 左下
        for ($i = 0; $i < 8; $i++) {
            $m[8][$size - 1 - $i] = ($bits >> $i) & 1;
        }
        for ($i = 8; $i < 15; $i++) {
            $m[$size - 15 + $i][8] = ($bits >> $i) & 1;
        }
        $m[$size - 8][8] = 1;
    }

    /** @param array<int,array<int,int>> $m */
    private static function drawVersionBits(array &$m, int $size, int $bits): void
    {
        for ($i = 0; $i < 18; $i++) {
            $bit = ($bits >> $i) & 1;
            $a = $size - 11 + ($i % 3);
            $b = intdiv($i, 3);
            $m[$b][$a] = $bit;
            $m[$a][$b] = $bit;
        }
    }

    /** @param array<int,array<int,int>> $m */
    private static function penaltyScore(array $m, int $size): int
    {
        $score = 0;
        // 规则 1：同行/同列连续 5 个及以上同色
        for ($y = 0; $y < $size; $y++) {
            $run = 1;
            for ($x = 1; $x < $size; $x++) {
                if ($m[$y][$x] === $m[$y][$x - 1]) {
                    $run++;
                    if ($run === 5) {
                        $score += 3;
                    } elseif ($run > 5) {
                        $score += 1;
                    }
                } else {
                    $run = 1;
                }
            }
        }
        for ($x = 0; $x < $size; $x++) {
            $run = 1;
            for ($y = 1; $y < $size; $y++) {
                if ($m[$y][$x] === $m[$y - 1][$x]) {
                    $run++;
                    if ($run === 5) {
                        $score += 3;
                    } elseif ($run > 5) {
                        $score += 1;
                    }
                } else {
                    $run = 1;
                }
            }
        }
        // 规则 2：2x2 同色块
        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                $c = $m[$y][$x];
                if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        return $score;
    }
}
