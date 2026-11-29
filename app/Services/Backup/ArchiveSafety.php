<?php
declare(strict_types=1);

namespace App\Services\Backup;

use App\Core\FilePathPolicy;
use RuntimeException;

/**
 * 备份归档安全策略（专项 F）。
 *
 * 备份包在恢复前必须先经过本策略的纯内存校验，只有全部条目通过后才允许解压到隔离目录。
 * 校验覆盖路径穿越、绝对路径、符号链接/硬链接、设备条目、重复条目、数量与体积上限、
 * tar 头部校验和以及尾部填充，避免「先解压再发现恶意条目」造成越界写入。
 */
final class ArchiveSafety
{
    public const MAX_ENTRIES = 200000;
    public const MAX_ENTRY_BYTES = 536870912; // 512 MiB
    public const MAX_TOTAL_BYTES = 8589934592; // 8 GiB

    /** @return array{entries: list<array{name: string, size: int, type: string, sha256: string}>, total_bytes: int} */
    public static function validate(string $tarBytes): array
    {
        $length = strlen($tarBytes);
        if ($length < 1024 || $length % 512 !== 0) {
            throw new RuntimeException('archive_invalid_size: 归档长度必须是 512 字节块的整数倍且至少包含结束块');
        }

        $offset = 0;
        $seen = [];
        $entries = [];
        $total = 0;
        $ended = false;

        while ($offset + 512 <= $length) {
            $header = substr($tarBytes, $offset, 512);
            if (self::isZeroBlock($header)) {
                $ended = true;
                // 结束块之后只允许零填充。
                for ($i = $offset; $i < $length; $i += 512) {
                    if (!self::isZeroBlock(substr($tarBytes, $i, 512))) {
                        throw new RuntimeException('archive_trailing_data: 结束块之后存在额外数据');
                    }
                }
                break;
            }
            if (!self::validChecksum($header)) {
                throw new RuntimeException('archive_bad_checksum: tar 头部校验和错误');
            }

            $name = self::headerString($header, 0, 100);
            $prefix = self::headerString($header, 345, 155);
            if ($prefix !== '') {
                $name = $prefix . '/' . $name;
            }
            $type = $header[156];
            $linkName = self::headerString($header, 157, 100);
            $size = self::parseOctal(self::headerString($header, 124, 12));
            $normalized = self::safeName($name);

            if ($type !== '0' && $type !== '5' && $type !== "\0") {
                throw new RuntimeException('archive_unsafe_entry_type: 归档包含链接、设备或扩展元数据条目');
            }
            if ($linkName !== '') {
                throw new RuntimeException('archive_unsafe_link: 归档条目包含链接目标');
            }
            if ($type !== '5' && $size > self::MAX_ENTRY_BYTES) {
                throw new RuntimeException('archive_entry_too_large: 单文件超过安全上限');
            }
            if ($total + $size > self::MAX_TOTAL_BYTES) {
                throw new RuntimeException('archive_too_large: 归档解压总大小超过安全上限');
            }
            if (count($entries) >= self::MAX_ENTRIES) {
                throw new RuntimeException('archive_too_many_entries: 归档条目数量超过安全上限');
            }
            if (isset($seen[$normalized])) {
                throw new RuntimeException('archive_duplicate_entry: 归档存在重复条目');
            }
            $seen[$normalized] = true;

            $dataOffset = $offset + 512;
            $padded = self::pad512($size);
            if ($dataOffset + $padded > $length) {
                throw new RuntimeException('archive_truncated: 归档内容被截断');
            }
            $content = $size === 0 ? '' : substr($tarBytes, $dataOffset, $size);
            $entries[] = [
                'name' => $normalized,
                'size' => $size,
                'type' => $type === '5' ? 'dir' : 'file',
                'sha256' => hash('sha256', $content),
            ];
            $total += $size;
            $offset = $dataOffset + $padded;
        }

        if (!$ended) {
            throw new RuntimeException('archive_missing_end: 归档缺少结束块');
        }

        return ['entries' => $entries, 'total_bytes' => $total];
    }

    /**
     * 校验通过后解压到隔离目录：只创建普通文件和目录，不处理任何链接或特殊文件。
     *
     * @return list<array{name: string, size: int, sha256: string}>
     */
    public static function extract(string $tarBytes, string $targetDir): array
    {
        $report = self::validate($tarBytes);
        $realRoot = realpath($targetDir);
        if ($realRoot === false || !is_dir($realRoot)) {
            throw new RuntimeException('archive_target_invalid: 解压目标目录不存在');
        }

        $offset = 0;
        $written = [];
        foreach ($report['entries'] as $entry) {
            $header = substr($tarBytes, $offset, 512);
            $size = self::parseOctal(self::headerString($header, 124, 12));
            $dataOffset = $offset + 512;
            $name = $entry['name'];

            if ($entry['type'] === 'dir') {
                self::ensureDirectory($realRoot, $name);
            } else {
                $parent = self::parentName($name);
                if ($parent !== '') {
                    self::ensureDirectory($realRoot, $parent);
                }
                $path = FilePathPolicy::resolveTarget($realRoot, $name);
                $handle = @fopen($path, 'xb');
                if ($handle === false) {
                    throw new RuntimeException('archive_extract_failed: 无法安全创建归档文件');
                }
                try {
                    $remaining = $size;
                    $cursor = $dataOffset;
                    while ($remaining > 0) {
                        $chunk = substr($tarBytes, $cursor, min(1048576, $remaining));
                        $writtenBytes = fwrite($handle, $chunk);
                        if ($writtenBytes === false || $writtenBytes !== strlen($chunk)) {
                            throw new RuntimeException('archive_extract_failed: 写入归档文件失败');
                        }
                        $cursor += $writtenBytes;
                        $remaining -= $writtenBytes;
                    }
                } finally {
                    fclose($handle);
                }
                @chmod($path, 0640);
                if (filesize($path) !== $size || hash_file('sha256', $path) !== $entry['sha256']) {
                    throw new RuntimeException('archive_extract_verify_failed: 解压后校验失败');
                }
                $written[] = ['name' => $name, 'size' => $size, 'sha256' => $entry['sha256']];
            }

            $offset = $dataOffset + self::pad512($size);
        }

        return $written;
    }

    private static function ensureDirectory(string $root, string $relative): void
    {
        $parts = explode('/', $relative);
        $current = $root;
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new RuntimeException('archive_unsafe_path: 非法归档路径');
            }
            $next = $current . '/' . $part;
            if (is_link($next)) {
                throw new RuntimeException('archive_symlink: 归档解压路径存在符号链接');
            }
            if (!is_dir($next)) {
                if (file_exists($next) || !@mkdir($next, 0750)) {
                    throw new RuntimeException('archive_extract_failed: 无法创建安全目录');
                }
            }
            $real = realpath($next);
            if ($real === false || !str_starts_with($real, $root . '/')) {
                throw new RuntimeException('archive_escape: 归档路径跳出隔离目录');
            }
            $current = $real;
        }
    }

    private static function parentName(string $name): string
    {
        $position = strrpos($name, '/');
        return $position === false ? '' : substr($name, 0, $position);
    }

    private static function safeName(string $name): string
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\')) {
            throw new RuntimeException('archive_unsafe_path: 归档包含非法路径字符');
        }
        if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
            throw new RuntimeException('archive_absolute_path: 归档包含绝对路径');
        }
        $normalized = str_starts_with($name, './') ? substr($name, 2) : $name;
        $normalized = rtrim($normalized, '/');
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException('archive_path_traversal: 归档包含路径穿越');
            }
        }
        return $normalized;
    }

    private static function headerString(string $header, int $offset, int $length): string
    {
        return rtrim(substr($header, $offset, $length), "\0 ");
    }

    private static function parseOctal(string $value): int
    {
        if ($value === '') {
            return 0;
        }
        if (preg_match('/^[0-7]+$/', $value) !== 1) {
            throw new RuntimeException('archive_bad_header: 归档头部数值非法');
        }
        $result = 0;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $result = $result * 8 + (ord($value[$i]) - 48);
        }
        return $result;
    }

    private static function isZeroBlock(string $block): bool
    {
        return strspn($block, "\0") === 512;
    }

    private static function validChecksum(string $header): bool
    {
        $expected = self::parseOctal(self::headerString($header, 148, 8));
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ($i >= 148 && $i < 156) ? 32 : ord($header[$i]);
        }
        return $sum === $expected;
    }

    private static function pad512(int $size): int
    {
        $remainder = $size % 512;
        return $remainder === 0 ? $size : $size + 512 - $remainder;
    }
}
