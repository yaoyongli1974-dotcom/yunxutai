#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 历史文件归属回填（存储池）。
 *
 * 用途：把存储池上线前写入的文件（storage_driver=s3 但 storage_backend_id 为空）
 * 归属到指定后端，只更新元数据，不移动、不删除任何对象。
 *
 * 用法：
 *   php bin/storage-backends-backfill.php --list
 *   php bin/storage-backends-backfill.php --backend=1                 # dry-run
 *   php bin/storage-backends-backfill.php --backend=1 --apply         # 写库
 *   php bin/storage-backends-backfill.php --backend=1 --apply --limit=500
 *   php bin/storage-backends-backfill.php --backend=1 --type=archive  # 仅档案
 *
 * 退出码：0 成功；1 参数/后端错误；2 需要 --apply 但未提供（dry-run 不视为错误，返回 0）。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Audit;
use App\Core\Db;
use App\Services\StorageBackendService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['backend::', 'apply', 'limit::', 'type::', 'list', 'allow-over-capacity', 'help']);

if (isset($options['help'])) {
    fwrite(STDOUT, <<<TXT
用法:
  php bin/storage-backends-backfill.php --list
  php bin/storage-backends-backfill.php --backend=ID [--apply] [--limit=500] [--type=all|archive|media] [--allow-over-capacity]

说明:
  只回填 storage_backend_id，不移动对象；默认 dry-run。
  回填后总用量超出后端容量时拒绝写入，需显式 --allow-over-capacity 才继续。
TXT . "\n");
    exit(0);
}

if (isset($options['list'])) {
    $rows = StorageBackendService::listSafe();
    if ($rows === []) {
        fwrite(STDOUT, "尚无存储后端。\n");
        exit(0);
    }
    fwrite(STDOUT, "ID\t优先级\t状态\t已用/容量\t名称\tEndpoint\n");
    foreach ($rows as $row) {
        $capacity = $row['capacity_bytes'] === null ? '不限' : (string) $row['capacity_bytes'];
        fwrite(STDOUT, sprintf(
            "%d\t%d\t%s\t%d/%s\t%s\t%s\n",
            (int) $row['id'],
            (int) $row['priority'],
            (string) $row['status'],
            (int) $row['used_bytes'],
            $capacity,
            (string) $row['name'],
            (string) $row['endpoint']
        ));
    }
    exit(0);
}

$backendId = (int) ($options['backend'] ?? 0);
if ($backendId <= 0) {
    fwrite(STDERR, "缺少 --backend=ID（可先用 --list 查看）。\n");
    exit(1);
}
$backend = StorageBackendService::find($backendId);
if ($backend === null) {
    fwrite(STDERR, "后端不存在：{$backendId}\n");
    exit(1);
}

$apply = isset($options['apply']);
$limit = max(1, min(5000, (int) ($options['limit'] ?? 500)));
$type = strtolower(trim((string) ($options['type'] ?? 'all')));
if (!in_array($type, ['all', 'archive', 'media'], true)) {
    fwrite(STDERR, "--type 仅支持 all|archive|media\n");
    exit(1);
}

$archiveSelect = "SELECT id, file_size, original_storage_key, original_size
                  FROM archive_files
                  WHERE storage_backend_id IS NULL AND storage_driver = 's3' AND deletion_status = 'active'
                  ORDER BY id ASC";
$mediaSelect = "SELECT id, size_bytes AS file_size, NULL AS original_storage_key, 0 AS original_size
                FROM media
                WHERE storage_backend_id IS NULL AND storage_driver = 's3' AND status <> 'hidden'
                ORDER BY id ASC";

$plan = [];
foreach (['archive' => $archiveSelect, 'media' => $mediaSelect] as $kind => $sql) {
    if ($type !== 'all' && $type !== $kind) {
        continue;
    }
    $rows = Db::fetchAll($sql);
    $bytes = 0;
    foreach ($rows as $row) {
        $bytes += (int) $row['file_size'];
        if (!empty($row['original_storage_key'])) {
            $bytes += (int) $row['original_size'];
        }
    }
    $plan[$kind] = ['rows' => $rows, 'count' => count($rows), 'bytes' => $bytes];
}

$totalCount = 0;
$totalBytes = 0;
foreach ($plan as $part) {
    $totalCount += $part['count'];
    $totalBytes += $part['bytes'];
}

$used = StorageBackendService::usedBytes($backendId);
$capacity = $backend['capacity_bytes'] === null ? null : (int) $backend['capacity_bytes'];
$remaining = $capacity === null ? null : max(0, $capacity - $used);
$wouldExceed = $capacity !== null && ($used + $totalBytes) > $capacity;

fwrite(STDOUT, json_encode([
    'mode' => $apply ? 'apply' : 'dry-run',
    'backend_id' => $backendId,
    'backend_name' => (string) $backend['name'],
    'backend_capacity_bytes' => $capacity,
    'backend_used_bytes' => $used,
    'backend_remaining_bytes' => $remaining,
    'unassigned_files' => $totalCount,
    'unassigned_bytes' => $totalBytes,
    'would_exceed_capacity' => $wouldExceed,
    'by_type' => array_map(static fn (array $p): array => ['files' => $p['count'], 'bytes' => $p['bytes']], $plan),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");

if ($totalCount === 0) {
    fwrite(STDOUT, "没有需要回填的文件。\n");
    exit(0);
}

if (!$apply) {
    fwrite(STDOUT, "dry-run：未写库。确认后加 --apply。\n");
    exit(0);
}
if ($wouldExceed && !isset($options['allow-over-capacity'])) {
    fwrite(STDERR, "容量不足：回填 {$totalBytes} 字节会超出后端容量，已拒绝写入；确认后加 --allow-over-capacity。\n");
    exit(2);
}

$updated = ['archive' => 0, 'media' => 0];
$remainingLimit = $limit;
foreach ($plan as $kind => $part) {
    foreach ($part['rows'] as $row) {
        if ($remainingLimit <= 0) {
            break 2;
        }
        $table = $kind === 'archive' ? 'archive_files' : 'media';
        $affected = Db::update(
            $table,
            ['storage_backend_id' => $backendId],
            'id = ? AND storage_backend_id IS NULL',
            [(int) $row['id']]
        );
        if ($affected > 0) {
            $updated[$kind]++;
            $remainingLimit--;
        }
    }
}

$totalUpdated = $updated['archive'] + $updated['media'];
Audit::log('storage.backends.backfilled', 'storage_backend', $backendId, [
    'archive_files' => $updated['archive'],
    'media' => $updated['media'],
    'unassigned_before' => $totalCount,
    'unassigned_bytes' => $totalBytes,
    'would_exceed_capacity' => $wouldExceed,
    'limit' => $limit,
], 0);

fwrite(STDOUT, json_encode([
    'updated_archive_files' => $updated['archive'],
    'updated_media' => $updated['media'],
    'updated_total' => $totalUpdated,
    'limit' => $limit,
    'done' => $totalUpdated >= $totalCount,
], JSON_UNESCAPED_UNICODE) . "\n");

exit(0);
