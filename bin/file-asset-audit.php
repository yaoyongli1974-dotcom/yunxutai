#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.5 文件资产只读审计。
 *
 * 用法：php bin/file-asset-audit.php --scan --readonly [--all] [--report=<path>]
 *
 * 严格只读：不删除、不移动、不修改任何文件或数据库业务记录；仅写审计报告文件。
 * 分类 A–H 为人工核查建议，reference_count=0 不等同于可以删除。
 * 永久删除不在本工具能力范围内。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Core\Storage;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(2);
}

$args = $argv ?? [];
if (!in_array('--scan', $args, true) || !in_array('--readonly', $args, true)) {
    fwrite(STDERR, "必须显式指定 --scan --readonly（本工具不支持写操作）\n");
    exit(2);
}
$showAll = in_array('--all', $args, true);
$reportPath = BASE_PATH . '/storage/logs/v215/file-asset-audit.json';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--report=')) {
        $reportPath = substr($arg, strlen('--report='));
    }
}

$startedAt = microtime(true);
$startedAtLabel = date(DATE_ATOM);

/** 收集数据库引用。缺失表按"无引用"处理并记录说明，不视为业务数据异常。 */
$references = [];
$referenceNotes = [];
$collect = static function (string $sql, string $keyColumn, string $label, array $extra = []) use (&$references, &$referenceNotes): void {
    try {
        $rows = Db::fetchAll($sql);
    } catch (Throwable $e) {
        $referenceNotes[] = $label . ' 引用表不可读，已按无引用处理';
        return;
    }
    foreach ($rows as $row) {
        $key = (string) ($row[$keyColumn] ?? '');
        if ($key === '' || str_contains($key, '..')) {
            continue;
        }
        $references[$key] ??= [
            'count' => 0, 'owners' => [], 'families' => [], 'memorials' => [],
            'sha256' => null, 'size' => null, 'soft_deleted' => false,
        ];
        $references[$key]['count']++;
        foreach (['owner_id' => 'owners', 'family_id' => 'families', 'memorial_id' => 'memorials'] as $column => $bucket) {
            if (isset($row[$column])) {
                $references[$key][$bucket][] = (int) $row[$column];
            }
        }
        if (isset($row['sha256'])) {
            $references[$key]['sha256'] = (string) $row['sha256'];
        }
        if (isset($row['file_size']) || isset($row['document_size'])) {
            $references[$key]['size'] = (int) ($row['file_size'] ?? $row['document_size'] ?? 0);
        }
        if (!empty($row['soft_deleted'])) {
            $references[$key]['soft_deleted'] = true;
        }
    }
};

$collect(
    "SELECT af.storage_key AS file_key, af.sha256, af.file_size, a.family_id,
            CASE WHEN a.status = 'deleted' OR a.deleted_at IS NOT NULL THEN 1 ELSE 0 END AS soft_deleted,
            a.id AS memorial_id, NULL AS owner_id
     FROM archive_files af JOIN archives a ON a.id = af.archive_id",
    'file_key', 'archive_files'
);
$collect(
    "SELECT af.original_storage_key AS file_key, af.original_sha256 AS sha256, af.original_size AS file_size,
            a.family_id,
            CASE WHEN a.status = 'deleted' OR a.deleted_at IS NOT NULL THEN 1 ELSE 0 END AS soft_deleted,
            a.id AS memorial_id, NULL AS owner_id
     FROM archive_files af JOIN archives a ON a.id = af.archive_id
     WHERE af.original_storage_key IS NOT NULL AND af.original_storage_key <> ''",
    'file_key', 'archive_files.original'
);
$collect(
    "SELECT disk_path AS file_key, NULL AS sha256, NULL AS file_size, NULL AS family_id,
            CASE WHEN status = 'hidden' THEN 1 ELSE 0 END AS soft_deleted,
            memorial_id, uploader_id AS owner_id
     FROM media",
    'file_key', 'media'
);
$collect(
    "SELECT document_path AS file_key, NULL AS sha256, document_size AS file_size, NULL AS family_id,
            CASE WHEN status = 'rejected' THEN 1 ELSE 0 END AS soft_deleted,
            memorial_id, submitted_by AS owner_id
     FROM memorial_verifications WHERE document_path IS NOT NULL AND document_path <> ''",
    'file_key', 'memorial_verifications'
);

$uploadsRoot = rtrim(Storage::uploadsPath(''), '/') . '/';
$scanDirs = [
    'uploads' => rtrim(Storage::uploadsPath(''), '/'),
    'verifications' => BASE_PATH . '/storage/verifications',
    'backups' => BASE_PATH . '/storage/backups',
];

// OK 为正常已引用文件，不属于 A–H 异常分类。
$categoryCounts = array_fill_keys(['OK', 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'], 0);
$files = [];
$totalBytes = 0;
$scannedFiles = 0;
$missingCount = 0;
$hashAnomalyCount = 0;
$unreadableCount = 0;

/** 流式计算 SHA-256；hash_file 不会把整个文件读入 PHP 内存。 */
$hashOf = static function (string $path): string|false {
    return @hash_file('sha256', $path);
};

// 数据库有引用但文件缺失：B 类。
foreach ($references as $key => $ref) {
    $path = str_starts_with($key, 'verifications/') || str_starts_with($key, 'backups/')
        ? BASE_PATH . '/storage/' . $key
        : $uploadsRoot . ltrim($key, '/');
    if (is_file($path)) {
        continue;
    }
    $categoryCounts['B']++;
    $missingCount++;
    $files[] = [
        'storage_path' => $key, 'category' => 'B', 'exists' => false,
        'reference_count' => $ref['count'], 'file_hash' => null, 'file_size' => null,
        'owner_ids' => $ref['owners'], 'family_ids' => $ref['families'], 'memorial_ids' => $ref['memorials'],
        'reason' => '数据库有引用但文件不存在',
    ];
}

foreach ($scanDirs as $scope => $root) {
    if (!is_dir($root)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $item) {
        if (!$item->isFile() || $item->isLink() || $item->getFilename() === '.gitkeep') {
            continue;
        }
        $scannedFiles++;
        $path = $item->getPathname();
        if ($scope === 'uploads') {
            $key = substr($path, strlen($uploadsRoot));
        } else {
            $key = $scope . '/' . substr($path, strlen(rtrim($root, '/') . '/'));
        }
        $size = (int) (@filesize($path) ?: 0);
        $totalBytes += $size;
        $ref = $references[$key] ?? null;
        $hash = $hashOf($path);
        $hashExpected = $ref['sha256'] ?? null;
        $hashMismatch = $hash === false
            || ($hashExpected !== null && $hashExpected !== '' && !hash_equals(strtolower($hashExpected), strtolower((string) $hash)));
        $sizeMismatch = $ref !== null && $ref['size'] !== null && $ref['size'] > 0 && $ref['size'] !== $size;
        $permsRaw = @fileperms($path);
        $perms = ($permsRaw === false ? 0 : $permsRaw) & 0777;
        $unreadable = !is_readable($path);

        $category = $ref !== null ? 'OK' : 'H';
        $reason = $ref !== null ? '数据库引用有效且文件完整' : '无法判断归属，需人工核查';
        if ($unreadable || $hash === false) {
            $category = 'G';
            $reason = '文件不可读取或哈希计算失败';
            $unreadableCount++;
        } elseif ($hashMismatch || $sizeMismatch) {
            $category = 'E';
            $reason = '文件哈希或大小与数据库记录不一致';
            $hashAnomalyCount++;
        } elseif (($perms & 0007) !== 0 || ($perms & 0022) !== 0) {
            $category = 'F';
            $reason = '文件权限或访问路径异常';
        } elseif ($scope !== 'uploads') {
            $category = 'D';
            $reason = '备份/核验目录，可能属于历史版本或备份';
        } elseif ($ref !== null && $ref['soft_deleted']) {
            $category = 'C';
            $reason = '数据库记录已软删除但文件仍存在';
        } elseif ($ref === null && str_starts_with($key, 'archives/original/')) {
            $category = 'D';
            $reason = '原始副本目录，可能为历史版本残留';
        } elseif ($ref === null && str_starts_with($key, 'archives/')) {
            $category = 'A';
            $reason = '数据库未引用但文件存在（不等于可删除）';
        } elseif ($ref === null && str_starts_with($key, 'ai/')) {
            $category = 'D';
            $reason = '服务端生成产物，不由数据库引用关系管理';
        }
        $categoryCounts[$category]++;
        $files[] = [
            'storage_path' => $key, 'category' => $category, 'exists' => true,
            'reference_count' => $ref['count'] ?? 0,
            'file_hash' => $hash === false ? null : (string) $hash,
            'file_size' => $size,
            'mime_type' => (string) (mime_content_type($path) ?: ''),
            'owner_ids' => $ref['owners'] ?? [], 'family_ids' => $ref['families'] ?? [],
            'memorial_ids' => $ref['memorials'] ?? [], 'deleted_at_present' => $ref['soft_deleted'] ?? false,
            'permission_octal' => decoct($perms), 'reason' => $reason,
        ];
    }
}

// 孤儿口径：数据库未引用且不属于备份/服务端生成产物的文件。
// D 类（备份、原始副本、AI 生成产物）单列统计，不计入"孤儿文件数"，避免夸大有价值的资料。
$orphanCount = $categoryCounts['A'] + $categoryCounts['C'] + $categoryCounts['H'];
$report = [
    'tool' => 'v2.1.5 file-asset-audit',
    'mode' => 'readonly',
    'started_at' => $startedAtLabel,
    'finished_at' => date(DATE_ATOM),
    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
    'scan_dirs' => array_values($scanDirs),
    'scanned_files' => $scannedFiles,
    'db_references' => count($references),
    'orphan_count' => $orphanCount,
    'missing_count' => $missingCount,
    'hash_anomaly_count' => $hashAnomalyCount,
    'unreadable_count' => $unreadableCount,
    'category_counts' => $categoryCounts,
    'total_bytes' => $totalBytes,
    'reference_notes' => $referenceNotes,
    'policy' => '严格只读；未审批不允许隔离或删除；永久删除不在本工具范围内',
    'report_file' => $reportPath,
];
if ($showAll) {
    $report['files'] = $files;
} else {
    $report['files_truncated'] = count($files) > 20;
    $report['files'] = array_slice($files, 0, 20);
}

$dir = dirname($reportPath);
if (!is_dir($dir)) {
    @mkdir($dir, 0775, true);
}
@file_put_contents($reportPath, (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
exit(0);
