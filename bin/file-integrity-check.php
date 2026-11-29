#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.2 只读文件完整性巡检：数据库文件记录 vs 实际文件（处理后 + 原始副本）。
 * 用法：php bin/file-integrity-check.php [--all]
 * 不删除、不修改任何文件；孤儿文件仅列为人工处理项（默认只显示前 20 条，--all 显示完整清单）。
 * 退出码：0 = 数据记录均完整；1 = 有缺失/篡改。
 */
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Core\Storage;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

/** @return array{issues:list<array{level:string,code:string,detail:string}>,checked:int,orphans:list<string>} */
function inspect(): array
{
    $rows = Db::fetchAll(
        'SELECT af.id, af.archive_id, af.storage_key, af.sha256, af.file_size,
                af.original_storage_key, af.original_sha256, af.original_size
         FROM archive_files af JOIN archives a ON a.id = af.archive_id
         WHERE a.status <> \'deleted\' ORDER BY af.id'
    );
    $issues = [];
    $known = [];
    $add = static function (string $level, string $code, string $detail) use (&$issues): void {
        $issues[] = ['level' => $level, 'code' => $code, 'detail' => $detail];
    };
    $verify = static function (?string $key, ?string $expectedSha, $expectedSize, string $label) use (&$known, $add): void {
        if ($key === null || $key === '') {
            return;
        }
        if (str_contains($key, '..')) {
            $add('error', 'invalid_storage_path', $label . ' 存储路径非法：' . $key);
            return;
        }
        $known[$key] = true;
        $path = Storage::uploadsPath($key);
        if (!is_file($path)) {
            $add('error', 'missing_file', $label . ' 文件缺失：' . $key);
            return;
        }
        $actualSha = (string) hash_file('sha256', $path);
        if ($expectedSha !== null && !hash_equals(strtolower((string) $expectedSha), $actualSha)) {
            $add('error', 'hash_mismatch', $label . ' 哈希不符：' . $key);
        }
        if ($expectedSize !== null && (int) $expectedSize !== (int) filesize($path)) {
            $add('error', 'size_mismatch', $label . ' 大小不符：' . $key);
        }
    };
    foreach ($rows as $row) {
        $label = 'archive_file#' . (int) $row['id'];
        $verify(isset($row['storage_key']) ? (string) $row['storage_key'] : null,
            isset($row['sha256']) ? (string) $row['sha256'] : null,
            $row['file_size'] ?? null, $label . '/processed');
        $verify(isset($row['original_storage_key']) ? (string) $row['original_storage_key'] : null,
            isset($row['original_sha256']) ? (string) $row['original_sha256'] : null,
            $row['original_size'] ?? null, $label . '/original');
    }
    $orphans = [];
    $root = Storage::uploadsPath('archives');
    $base = rtrim(Storage::uploadsPath(''), '/') . '/';
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $relative = substr($item->getPathname(), strlen($base));
            if (!isset($known[$relative])) {
                $orphans[] = $relative;
            }
        }
    }
    return ['issues' => $issues, 'checked' => count($rows), 'orphans' => $orphans];
}

try {
    $result = inspect();
    $errors = 0;
    foreach ($result['issues'] as $issue) {
        if ($issue['level'] === 'error') {
            $errors++;
        }
    }
    $showAll = in_array('--all', $argv ?? [], true);
    $orphansForReport = $showAll ? $result['orphans'] : array_slice($result['orphans'], 0, 20);
    $report = [
        'checked_at' => date(DATE_ATOM),
        'app_version' => APP_VERSION,
        'checked_files' => $result['checked'],
        'errors' => $errors,
        'orphan_count' => count($result['orphans']),
        'orphans_truncated' => !$showAll && count($result['orphans']) > count($orphansForReport),
        'note' => '孤儿文件仅列入人工处理清单，不会自动删除；使用 --all 输出完整清单',
        'issues' => $result['issues'],
        'orphans_pending_manual_review' => $orphansForReport,
    ];
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit($errors > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '巡检失败：' . $e->getMessage() . "\n");
    exit(1);
}
