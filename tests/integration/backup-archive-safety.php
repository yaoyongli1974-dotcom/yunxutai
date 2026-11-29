<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 F：备份归档安全校验与隔离解压测试。
 * 全部使用测试自建 tar 字节，不触碰真实备份或用户资料。
 */

use App\Services\Backup\ArchiveSafety;

if (!function_exists('v216TarBlock')) {
    function v216TarBlock(string $name, string $content, string $type = '0', ?string $badChecksum = null): string
    {
        $header = str_repeat("\0", 512);
        $put = static function (string &$target, int $offset, string $value): void {
            $target = substr_replace($target, $value, $offset, strlen($value));
        };
        $put($header, 0, substr($name, 0, 100));
        $put($header, 100, '0000640 ');
        $put($header, 108, '0000000 ');
        $put($header, 116, '0000000 ');
        $put($header, 124, str_pad(decoct(strlen($content)), 11, '0', STR_PAD_LEFT) . ' ');
        $put($header, 136, '00000000000 ');
        $put($header, 148, '        ');
        $put($header, 156, $type);
        $put($header, 257, "ustar\0");
        $put($header, 263, '00');

        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ($i >= 148 && $i < 156) ? 32 : ord($header[$i]);
        }
        $put($header, 148, $badChecksum ?? (str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 "));

        $padding = strlen($content) % 512 === 0 ? 0 : 512 - strlen($content) % 512;
        return $header . $content . str_repeat("\0", $padding);
    }

    /** @param list<array{name:string,content:string,type?:string,bad_checksum?:string}> $entries */
    function v216TarBytes(array $entries): string
    {
        $tar = '';
        foreach ($entries as $entry) {
            $tar .= v216TarBlock(
                $entry['name'],
                $entry['content'],
                $entry['type'] ?? '0',
                $entry['bad_checksum'] ?? null
            );
        }
        return $tar . str_repeat("\0", 1024);
    }

    function v216ArchiveDir(string $tag): string
    {
        $dir = sys_get_temp_dir() . '/v216-f-' . $tag . '-' . bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        return $dir;
    }

    function v216ArchiveCleanup(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    function v216ArchiveRejects(string $tar, string $expected): bool
    {
        try {
            ArchiveSafety::validate($tar);
            return false;
        } catch (RuntimeException $e) {
            return str_contains($e->getMessage(), $expected);
        }
    }
}

test('v216-F：合法归档校验并安全解压，哈希一致', function (): void {
    $dir = v216ArchiveDir('valid');
    try {
        $tar = v216TarBytes([
            ['name' => 'manifest.json', 'content' => '{"backup_id":"v216"}'],
            ['name' => 'uploads/a.txt', 'content' => 'hello'],
        ]);
        $report = ArchiveSafety::validate($tar);
        check(count($report['entries']) === 2, '条目数正确');
        check($report['total_bytes'] === 25, '总字节数正确');
        $written = ArchiveSafety::extract($tar, $dir);
        check(count($written) === 2, '两个文件均解压');
        check(file_get_contents($dir . '/uploads/a.txt') === 'hello', '文件内容正确');
        check(hash_file('sha256', $dir . '/manifest.json') === $report['entries'][0]['sha256'], '哈希一致');
        v216ArchiveCleanup($dir . '/uploads');
    } finally {
        v216ArchiveCleanup($dir);
    }
});

test('v216-F：路径穿越、绝对路径与 Windows 盘符被拒绝', function (): void {
    check(v216ArchiveRejects(v216TarBytes([['name' => '../evil.txt', 'content' => 'x']]), 'archive_path_traversal'), '穿越拒绝');
    check(v216ArchiveRejects(v216TarBytes([['name' => '/etc/passwd', 'content' => 'x']]), 'archive_absolute_path'), '绝对路径拒绝');
    check(v216ArchiveRejects(v216TarBytes([['name' => 'C:/evil.txt', 'content' => 'x']]), 'archive_absolute_path'), '盘符拒绝');
});

test('v216-F：符号链接、硬链接、设备与扩展头条目被拒绝', function (): void {
    foreach (['1', '2', '3', '4', '6', 'L', 'x'] as $type) {
        check(v216ArchiveRejects(v216TarBytes([['name' => 'evil', 'content' => '', 'type' => $type]]), 'archive_unsafe_entry_type'), '类型 ' . $type . ' 拒绝');
    }
});

test('v216-F：重复条目、错误校验和、截断内容被拒绝', function (): void {
    check(v216ArchiveRejects(v216TarBytes([
        ['name' => 'a.txt', 'content' => 'a'],
        ['name' => 'a.txt', 'content' => 'b'],
    ]), 'archive_duplicate_entry'), '重复条目拒绝');
    check(v216ArchiveRejects(v216TarBytes([['name' => 'a.txt', 'content' => 'a', 'bad_checksum' => '000001']]), 'archive_bad_checksum'), '错误校验和拒绝');
    $truncated = substr(v216TarBytes([['name' => 'a.txt', 'content' => str_repeat('x', 1024)]]), 0, 600);
    check(v216ArchiveRejects($truncated, 'archive'), '截断归档拒绝');
});

test('v216-F：超大单文件声明无需实际数据即被拒绝', function (): void {
    $header = str_repeat("\0", 512);
    $header = substr_replace($header, 'big.bin', 0, 7);
    $header = substr_replace($header, str_pad(decoct(ArchiveSafety::MAX_ENTRY_BYTES + 1), 11, '0', STR_PAD_LEFT) . ' ', 124, 12);
    $header = substr_replace($header, '        ', 148, 8);
    $header = substr_replace($header, '0', 156, 1);
    $sum = 0;
    for ($i = 0; $i < 512; $i++) {
        $sum += ($i >= 148 && $i < 156) ? 32 : ord($header[$i]);
    }
    $header = substr_replace($header, str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ", 148, 8);
    check(v216ArchiveRejects($header . str_repeat("\0", 1024), 'archive_entry_too_large'), '超大文件拒绝');
});

test('v216-F：真实 GNU tar 归档可被校验和安全解压', function (): void {
    $dir = v216ArchiveDir('gnu');
    $restore = $dir . '/restore';
    try {
        mkdir($restore, 0700, true);
        file_put_contents($dir . '/source.txt', 'gnu tar payload');
        $tarFile = $dir . '/archive.tar';
        exec('tar -cf ' . escapeshellarg($tarFile) . ' -C ' . escapeshellarg($dir) . ' source.txt 2>/dev/null', $unused, $code);
        check($code === 0, 'GNU tar 创建成功');
        $bytes = file_get_contents($tarFile);
        check(is_string($bytes), '归档可读');
        $written = ArchiveSafety::extract($bytes, $restore);
        check(count($written) === 1 && $written[0]['name'] === 'source.txt', '解压条目正确');
        check(file_get_contents($restore . '/source.txt') === 'gnu tar payload', '内容一致');
    } finally {
        v216ArchiveCleanup($restore);
        v216ArchiveCleanup($dir);
    }
});
