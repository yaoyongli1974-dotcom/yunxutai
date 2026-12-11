#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 本地 -> 对象存储镜像迁移 / 一致性校验 / 孤儿扫描（YXT-278）。
 *
 * 用法：
 *   php bin/storage-migrate.php                     # dry-run，默认，只统计不写库不上传
 *   php bin/storage-migrate.php --apply --limit=50  # 分批执行
 *   php bin/storage-migrate.php --retry             # 重试当前批次失败任务
 *   php bin/storage-migrate.php --orphans           # 只读扫描孤儿文件/缺失文件，不删除
 *
 * 约束：
 * - 不自动删除任何未确认的孤儿文件；
 * - 每个资源以 (migration_id, resource_id) 唯一约束保证幂等；
 * - 上传后以 HEAD 校验远端大小，失败进入 failed 并按 retry_count 重试。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Core\ObjectStorage;
use App\Core\Storage;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['apply', 'limit::', 'retry', 'orphans', 'migration-id::', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "用法: php bin/storage-migrate.php [--apply] [--limit=50] [--retry] [--orphans]\n");
    exit(0);
}

$apply = isset($options['apply']);
$limit = max(1, min(500, (int) ($options['limit'] ?? 50)));
$migrationId = trim((string) ($options['migration-id'] ?? '')) ?: ('mirror-' . gmdate('YmdHis'));
$base = rtrim(Storage::uploadsPath(), '/') . '/archives';

if (isset($options['orphans'])) {
    $rows = Db::fetchAll("SELECT storage_key, original_storage_key FROM archive_files WHERE deletion_status <> 'deleted'");
    $known = [];
    foreach ($rows as $row) {
        foreach (['storage_key', 'original_storage_key'] as $column) {
            if (!empty($row[$column])) {
                $known[(string) $row[$column]] = true;
            }
        }
    }
    $orphans = [];
    if (is_dir($base)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $relative = 'archives/' . ltrim(substr($file->getPathname(), strlen($base)), '/');
            if (!isset($known[$relative])) {
                $orphans[] = $relative;
            }
        }
    }
    $missing = Db::fetchAll(
        "SELECT id, storage_key FROM archive_files WHERE deletion_status = 'active' ORDER BY id"
    );
    $missingCount = 0;
    foreach ($missing as $row) {
        if (Storage::absolute((string) $row['storage_key']) === null) {
            $missingCount++;
            fwrite(STDOUT, "MISSING db_id={$row['id']} key={$row['storage_key']}\n");
        }
    }
    fwrite(STDOUT, json_encode([
        'mode' => 'orphans',
        'orphan_files' => count($orphans),
        'missing_db_files' => $missingCount,
        'auto_delete' => false,
    ], JSON_UNESCAPED_UNICODE) . "\n");
    foreach (array_slice($orphans, 0, 200) as $path) {
        fwrite(STDOUT, "ORPHAN {$path}\n");
    }
    exit(0);
}

if (!ObjectStorage::isEnabled()) {
    fwrite(STDERR, "对象存储未启用：仅支持 local 模式，无可迁移目标。\n");
    exit(2);
}

$where = $apply && isset($options['retry'])
    ? "remote_sync_status IN ('pending','failed')"
    : "remote_sync_status IN ('local_only','pending','failed')";
$rows = Db::fetchAll(
    "SELECT * FROM archive_files
     WHERE deletion_status = 'active' AND {$where}
     ORDER BY id ASC LIMIT {$limit}"
);

$stats = ['mode' => $apply ? 'apply' : 'dry-run', 'migration_id' => $migrationId, 'candidates' => count($rows), 'migrated' => 0, 'skipped' => 0, 'failed' => 0];
foreach ($rows as $row) {
    $fileId = (int) $row['id'];
    $diskPath = (string) $row['storage_key'];
    $local = Storage::absolute($diskPath);
    if ($local === null || !is_file($local)) {
        $stats['failed']++;
        if ($apply) {
            recordTask($migrationId, $fileId, $diskPath, 'failed', 'E_SOURCE_MISSING', (int) $row['file_size'], (string) $row['sha256']);
        }
        continue;
    }
    if ($apply) {
        $existing = Db::fetch(
            'SELECT * FROM storage_migration_tasks WHERE migration_id = ? AND resource_id = ? LIMIT 1',
            [$migrationId, $fileId]
        );
        if ($existing !== null && (string) $existing['status'] === 'completed') {
            $stats['skipped']++;
            continue;
        }
        if ($existing !== null) {
            Db::update('storage_migration_tasks', [
                'status' => 'running',
                'error_code' => null,
                'started_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [(int) $existing['id']]);
        } else {
            Db::insert('storage_migration_tasks', [
                'migration_id' => $migrationId,
                'resource_id' => $fileId,
                'source_driver' => 'local',
                'target_driver' => 's3',
                'source_key' => $diskPath,
                'target_key' => ObjectStorage::objectKey($diskPath),
                'expected_size' => (int) $row['file_size'],
                'expected_checksum' => (string) $row['sha256'],
                'status' => 'running',
                'started_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }
    if (!$apply) {
        continue;
    }
    try {
        $actual = (string) hash_file('sha256', $local);
        if (!hash_equals((string) $row['sha256'], $actual)) {
            throw new RuntimeException('E_CHECKSUM_MISMATCH');
        }
        $head = ObjectStorage::verifyObject($diskPath);
        if ($head['status'] === 'verified' && (int) $head['size'] === (int) $row['file_size']
            && (string) $head['sha256'] === (string) $row['sha256']) {
            // 目标已存在且内容摘要一致：幂等完成，不重复上传。
        } else {
            ObjectStorage::putObject($diskPath, $local, (string) $row['mime_type']);
            // 目标完整性必须实际读回内容计算 SHA-256，不能仅凭 HEAD 大小或 ETag 判定。
            $verify = ObjectStorage::verifyObject($diskPath);
            if ($verify['status'] !== 'verified'
                || (int) $verify['size'] !== (int) $row['file_size']
                || (string) $verify['sha256'] !== (string) $row['sha256']) {
                throw new RuntimeException('E_TARGET_VERIFY_FAILED');
            }
        }
        $affected = Db::update('archive_files', [
            'storage_driver' => 's3',
            'remote_sync_status' => 'synced',
            'object_key' => ObjectStorage::objectKey($diskPath),
        ], "id = ? AND storage_driver = 'local'", [$fileId]);
        if ($affected !== 1) {
            throw new RuntimeException('E_DB_UPDATE_NOT_APPLIED');
        }
        Db::update('storage_migration_tasks', [
            'status' => 'completed',
            'actual_checksum' => $actual,
            'completed_at' => date('Y-m-d H:i:s'),
            'error_code' => null,
        ], 'migration_id = ? AND resource_id = ?', [$migrationId, $fileId]);
        $stats['migrated']++;
    } catch (Throwable $e) {
        $stats['failed']++;
        Db::update('storage_migration_tasks', [
            'status' => 'failed',
            'retry_count' => Db::value('SELECT retry_count FROM storage_migration_tasks WHERE migration_id = ? AND resource_id = ?', [$migrationId, $fileId]) + 1,
            'error_code' => mb_substr($e->getMessage(), 0, 120),
        ], 'migration_id = ? AND resource_id = ?', [$migrationId, $fileId]);
    }
}

fwrite(STDOUT, json_encode($stats, JSON_UNESCAPED_UNICODE) . "\n");
exit($stats['failed'] > 0 ? 1 : 0);

function recordTask(string $migrationId, int $fileId, string $diskPath, string $status, string $error, int $size, string $sha): void
{
    if (!Db::fetch('SELECT id FROM storage_migration_tasks WHERE migration_id = ? AND resource_id = ?', [$migrationId, $fileId])) {
        Db::insert('storage_migration_tasks', [
            'migration_id' => $migrationId,
            'resource_id' => $fileId,
            'source_driver' => 'local',
            'target_driver' => 's3',
            'source_key' => $diskPath,
            'target_key' => ObjectStorage::objectKey($diskPath),
            'expected_size' => $size,
            'expected_checksum' => $sha,
            'status' => $status,
            'error_code' => $error,
            'started_at' => date('Y-m-d H:i:s'),
            'completed_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
