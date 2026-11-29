<?php
declare(strict_types=1);

/**
 * v2.1.5 文件资产只读审计测试。
 * 验证工具严格只读、分类完整、哈希为 SHA-256、不修改任何被审计文件。
 */

$report = sys_get_temp_dir() . '/yxt-v215-file-audit-' . bin2hex(random_bytes(6)) . '.json';
$root = dirname(__DIR__, 2);
$uploads = $root . '/storage/uploads/archives';

$snapshot = static function (string $dir): array {
    $result = [];
    if (!is_dir($dir)) {
        return $result;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $item) {
        if ($item->isFile() && !$item->isLink() && $item->getFilename() !== '.gitkeep') {
            $result[substr($item->getPathname(), strlen($dir))] = (string) @hash_file('sha256', $item->getPathname());
        }
    }
    return $result;
};

$before = $snapshot($uploads);

test('v215：文件资产审计强制要求 --scan --readonly', static function () use ($root, $report): void {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/file-asset-audit.php') . ' --scan';
    $out = [];
    $code = 0;
    exec($cmd . ' 2>&1', $out, $code);
    check($code === 2, '缺少 --readonly 时必须拒绝执行（实际 ' . $code . '）');
    @unlink($report);
});

test('v215：只读扫描生成报告且分类完整', static function () use ($root, $report): void {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/file-asset-audit.php')
        . ' --scan --readonly --report=' . escapeshellarg($report);
    $out = [];
    $code = 0;
    exec($cmd . ' > /dev/null 2>&1', $out, $code);
    check($code === 0, '只读扫描应成功退出');
    check(is_file($report), '应生成审计报告');
    if (!is_file($report)) {
        return;
    }
    $data = json_decode((string) file_get_contents($report), true);
    check(is_array($data), '报告应为合法 JSON');
    check(($data['mode'] ?? '') === 'readonly', '报告必须声明只读模式');
    foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'] as $category) {
        check(isset($data['category_counts'][$category]), '缺少分类 ' . $category);
    }
    check(is_int($data['orphan_count'] ?? null), '孤儿数量应为整数');
    check(is_int($data['total_bytes'] ?? null), '总容量应为整数');
    check(is_string($data['started_at'] ?? null) && is_string($data['finished_at'] ?? null), '应记录扫描起止时间');
});

test('v215：审计过程不修改任何被审计文件', static function () use ($root, $report, $uploads, $before, $snapshot): void {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/file-asset-audit.php')
        . ' --scan --readonly --all --report=' . escapeshellarg($report);
    exec($cmd . ' > /dev/null 2>&1', $out, $code);
    $after = $snapshot($uploads);
    check($before === $after, '审计前后文件哈希集合必须完全一致');
    $data = is_file($report) ? json_decode((string) file_get_contents($report), true) : [];
    foreach (($data['files'] ?? []) as $file) {
        if (($file['exists'] ?? false) && isset($file['file_hash'])) {
            check(preg_match('/^[a-f0-9]{64}$/', (string) $file['file_hash']) === 1, '文件哈希必须为 SHA-256');
            break;
        }
    }
    @unlink($report);
});
