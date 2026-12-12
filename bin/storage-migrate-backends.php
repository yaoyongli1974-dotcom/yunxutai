#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 跨后端迁移 / 重平衡（存储池）v2.8。
 *
 * 核心保证：
 * - 目标对象必须实际读回并与源 SHA-256 一致，才允许更新数据库归属；
 * - 主档案与原始副本是独立任务，任一失败都不提交归属；
 * - 数据库归属使用行锁 + 条件更新 + 影响行数校验；
 * - 默认保留源对象；删除源对象需要 --delete-source 且额外 --confirm-source-delete；
 * - 所有阶段持久化在 storage_object_migrations，可 resume / retry / verify-only。
 *
 * 用法：
 *   php bin/storage-migrate-backends.php --status
 *   php bin/storage-migrate-backends.php --from=1 --to=2                       # dry-run
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --apply --limit=50
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --apply --type=media
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --resume --apply
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --retry --apply
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --verify-only
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --failed-only --apply
 *   php bin/storage-migrate-backends.php --task=123 --apply
 *   php bin/storage-migrate-backends.php --id=456 --from=1 --to=2 --apply
 *   php bin/storage-migrate-backends.php --from=1 --to=2 --apply --delete-source --confirm-source-delete
 *
 * 退出码：0 成功/无待处理；1 存在失败项；2 参数错误或安全门未通过。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Audit;
use App\Core\Db;
use App\Services\StorageBackendService;
use App\Services\StorageMigrationService;
use App\Services\StorageRouter;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', [
    'from::', 'to::', 'type::', 'limit::', 'id::', 'task::', 'batch::',
    'apply', 'dry-run', 'resume', 'retry', 'verify-only', 'status', 'failed-only', 'cancel',
    'resolve-manual-review::', 'confirm-manual-review',
    'delete-source', 'confirm-source-delete', 'allow-over-capacity', 'help', 'json',
]);

if (isset($options['help'])) {
    fwrite(STDOUT, <<<TXT
云叙台 · 存储后端迁移

  --status                         查看迁移任务汇总与待清理项（只读）
  --from=ID --to=ID                指定源/目标后端
  --apply                          真实执行；缺省为 dry-run
  --limit=N                        本批最多处理资源数（默认 50，上限 500）
  --type=all|archive|media         资源类型（默认 all）
  --id=ID                          只处理指定资源
  --task=ID                        只恢复指定迁移任务
  --batch=ID                       指定批次号（默认自动生成）
  --resume                         继续推进已存在的迁移任务
  --retry                          先把 retryable_failed 重置为 pending 再推进
  --failed-only                    只处理 retryable_failed 任务
  --cancel                         安全终止未提交归属的任务（需 --task 或 --batch）
  --resolve-manual-review=requeue|skip
                                   人工核验后处置 manual_review_required 任务（需 --task）
  --confirm-manual-review          人工处置的第二道确认（必须与 --apply 同时使用）
  --verify-only                    只做源/目标内容校验，不上传、不改归属；不受容量门禁限制（只读）
  --delete-source                  迁移完成后清理源对象（默认保留）
  --confirm-source-delete          删除源对象的第二道确认
  --allow-over-capacity            容量不足时仍继续（不建议）
  --json                           仅输出结构化 JSON
TXT . "\n");
    exit(0);
}

$json = isset($options['json']);
$log = static function (string $line) use ($json): void {
    if (!$json) {
        fwrite(STDOUT, $line . "\n");
    }
};

// ---------------------------------------------------------------- status
if (isset($options['status'])) {
    $fromId = (int) ($options['from'] ?? 0);
    $toId = (int) ($options['to'] ?? 0);
    $batch = isset($options['batch']) ? (string) $options['batch'] : null;
    $summary = StorageMigrationService::summary($fromId > 0 ? $fromId : null, $toId > 0 ? $toId : null, $batch);
    $backends = array_map(static fn (array $b): array => [
        'id' => (int) $b['id'],
        'name' => (string) $b['name'],
        'status' => (string) $b['status'],
        'health' => (string) ($b['last_health_status'] ?? 'unknown'),
        'used_bytes' => StorageBackendService::usedBytes((int) $b['id']),
        'capacity_bytes' => $b['capacity_bytes'] === null ? null : (int) $b['capacity_bytes'],
        'remaining_bytes' => StorageRouter::remaining($b),
    ], StorageBackendService::listSafe());
    $failures = Db::fetchAll(
        "SELECT id, task_key, resource_type, resource_id, component, status, error_code, detail, attempts, cleanup_attempts, updated_at
         FROM storage_object_migrations
         WHERE status IN ('retryable_failed','manual_review_required','source_cleanup_pending')
         ORDER BY updated_at DESC LIMIT 20"
    );
    $cleanupResidue = Db::fetchAll(
        "SELECT backend_id, COUNT(*) AS total FROM storage_probe_objects
         WHERE status IN ('written','verified','delete_failed','abandoned') GROUP BY backend_id"
    );
    $payload = [
        'summary' => $summary,
        'backends' => $backends,
        'recent_problems' => $failures,
        'probe_residue' => $cleanupResidue,
    ];
    fwrite(STDOUT, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    exit(0);
}

// ---------------------------------------------------------------- args
$fromId = (int) ($options['from'] ?? 0);
$toId = (int) ($options['to'] ?? 0);
$taskId = (int) ($options['task'] ?? 0);
$singleId = (int) ($options['id'] ?? 0);

// ---------------------------------------------------------------- cancel
if (isset($options['cancel'])) {
    $batchFilter = trim((string) ($options['batch'] ?? ''));
    if ($taskId <= 0 && $batchFilter === '') {
        fwrite(STDERR, "安全门：--cancel 必须指定 --task=ID 或 --batch=ID，禁止无范围终止。
");
        exit(2);
    }
    $cancelFilter = [
        'id' => $taskId > 0 ? $taskId : 0,
        'batch' => $batchFilter,
        'from' => (int) ($options['from'] ?? 0),
        'to' => (int) ($options['to'] ?? 0),
        'type' => strtolower(trim((string) ($options['type'] ?? ''))),
        'limit' => max(1, min(500, (int) ($options['limit'] ?? 200))),
    ];
    $applyCancel = isset($options['apply']);
    $cancelResult = StorageMigrationService::cancelTasks($cancelFilter, $applyCancel);
    $output = ['mode' => $applyCancel ? 'cancel' : 'cancel-dry-run'] + $cancelResult;
    fwrite(STDOUT, json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "
");
    if (!$applyCancel) {
        fwrite(STDERR, "dry-run：未修改任务状态；确认后加 --apply。
");
    }
    exit(0);
}

// ---------------------------------------------------------------- manual review resolution
if (isset($options['resolve-manual-review'])) {
    $resolution = strtolower(trim((string) $options['resolve-manual-review']));
    if (!in_array($resolution, ['requeue', 'skip'], true)) {
        fwrite(STDERR, "--resolve-manual-review 仅支持 requeue|skip。\n");
        exit(2);
    }
    if ($taskId <= 0) {
        fwrite(STDERR, "安全门：--resolve-manual-review 必须指定 --task=ID。\n");
        exit(2);
    }
    if (!isset($options['confirm-manual-review']) || !isset($options['apply'])) {
        fwrite(STDERR, "安全门：人工处置必须同时提供 --confirm-manual-review 与 --apply。\n");
        exit(2);
    }
    $result = StorageMigrationService::resolveManualReview($taskId, $resolution, null);
    fwrite(STDOUT, json_encode(['mode' => 'resolve-manual-review', 'resolution' => $resolution] + $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    exit($result['ok'] ? 0 : 1);
}

if ($taskId > 0) {
    $task = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ? LIMIT 1', [$taskId]);
    if ($task === null) {
        fwrite(STDERR, "任务 {$taskId} 不存在。\n");
        exit(2);
    }
    $fromId = (int) $task['source_backend_id'];
    $toId = (int) $task['target_backend_id'];
}

if ($fromId <= 0 || $toId <= 0) {
    fwrite(STDERR, "必须提供 --from=ID 与 --to=ID（或 --task=ID / --status）。\n");
    exit(2);
}
if ($fromId === $toId) {
    fwrite(STDERR, "--from 与 --to 不能相同。\n");
    exit(2);
}
$from = StorageBackendService::find($fromId);
$to = StorageBackendService::find($toId);
if ($from === null || $to === null) {
    fwrite(STDERR, "源或目标后端不存在。\n");
    exit(2);
}
if ((string) $to['status'] !== 'active') {
    fwrite(STDERR, "目标后端必须是 active 状态，当前：{$to['status']}。\n");
    exit(2);
}

$verifyOnly = isset($options['verify-only']);
// verify-only 只读校验，绝不因容量门禁或预留写入而改变行为；必须显式 --apply 才执行迁移。
$apply = isset($options['apply']);
$resume = isset($options['resume']);
$retry = isset($options['retry']);
$failedOnly = isset($options['failed-only']);
$deleteSource = isset($options['delete-source']);
$confirmDelete = isset($options['confirm-source-delete']);
$allowOver = isset($options['allow-over-capacity']);

if ($deleteSource && !$confirmDelete) {
    fwrite(STDERR, "安全门：--delete-source 必须同时提供 --confirm-source-delete。\n");
    exit(2);
}
if ($deleteSource && !$apply) {
    fwrite(STDERR, "安全门：删除源对象只能在 --apply 模式下执行。\n");
    exit(2);
}

$limit = max(1, min(500, (int) ($options['limit'] ?? 50)));
$type = strtolower(trim((string) ($options['type'] ?? 'all')));
if (!in_array($type, ['all', 'archive', 'media'], true)) {
    fwrite(STDERR, "--type 仅支持 all|archive|media\n");
    exit(2);
}
$types = $type === 'all' ? ['archive_file', 'media'] : [$type === 'archive' ? 'archive_file' : 'media'];
$batch = trim((string) ($options['batch'] ?? ''));
if ($batch === '') {
    $batch = 'mig-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
}

// ---------------------------------------------------------------- 候选
$resources = [];
if ($taskId > 0) {
    $row = Db::fetch('SELECT resource_type, resource_id FROM storage_object_migrations WHERE id = ?', [$taskId]);
    $resources[] = ['type' => (string) $row['resource_type'], 'id' => (int) $row['resource_id']];
} elseif ($singleId > 0) {
    foreach ($types as $t) {
        $table = $t === 'archive_file' ? 'archive_files' : 'media';
        $exists = (int) Db::value("SELECT COUNT(*) FROM {$table} WHERE id = ?", [$singleId]);
        if ($exists > 0) {
            $resources[] = ['type' => $t, 'id' => $singleId];
        }
    }
} else {
    foreach ($types as $t) {
        foreach (StorageMigrationService::candidateResourceIds($t, $fromId, $limit) as $resourceId) {
            $resources[] = ['type' => $t, 'id' => $resourceId];
        }
    }
    $resources = array_slice($resources, 0, $limit);
}

// 预估容量：只统计尚未提交归属的资源对象。
$candidateBytes = 0;
foreach ($resources as $resource) {
    $t = $resource['type'];
    if ($t === 'archive_file') {
        $candidateBytes += (int) Db::value(
            "SELECT COALESCE(SUM(file_size + CASE WHEN original_storage_key IS NOT NULL THEN COALESCE(original_size,0) ELSE 0 END),0)
             FROM archive_files WHERE id = ? AND storage_backend_id = ? AND deletion_status = 'active'",
            [$resource['id'], $fromId]
        );
    } else {
        $candidateBytes += (int) Db::value(
            "SELECT COALESCE(SUM(size_bytes),0) FROM media WHERE id = ? AND storage_backend_id = ? AND status <> 'hidden'",
            [$resource['id'], $fromId]
        );
    }
}
$remaining = StorageRouter::remaining($to);
$capacityBlocked = $remaining !== null && $candidateBytes > $remaining;

$plan = [
    'mode' => $verifyOnly ? 'verify-only' : ($apply ? 'apply' : 'dry-run'),
    'batch' => $batch,
    'from' => ['id' => $fromId, 'name' => $from['name'], 'status' => $from['status']],
    'to' => ['id' => $toId, 'name' => $to['name'], 'status' => $to['status'], 'remaining_bytes' => $remaining],
    'candidates' => count($resources),
    'candidate_bytes' => $candidateBytes,
    'capacity_blocked' => $capacityBlocked,
    'would_exceed_capacity' => $capacityBlocked,
    'keep_source' => !$deleteSource,
    'resume' => $resume,
    'retry' => $retry,
    'failed_only' => $failedOnly,
];
if ($json || !$apply) {
    fwrite(STDOUT, json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
}
if (!$apply) {
    $log('dry-run：未上传、未写库。确认后加 --apply。');
    exit(0);
}
if ($verifyOnly) {
    // 只读校验：不预留容量、不受容量上限阻断，也不写任何归属或预留行。
    $stats = ['verified' => 0, 'failed' => 0, 'batch' => $batch, 'keep_source' => !$deleteSource, 'verify_only' => true];
    foreach ($resources as $resource) {
        $result = StorageMigrationService::processResource($resource['type'], $resource['id'], $fromId, $toId, [
            'verify_only' => true,
            'batch_id' => $batch,
        ]);
        if ($result['ok']) {
            $stats['verified']++;
            $log("VERIFIED {$resource['type']} id={$resource['id']}");
        } else {
            $stats['failed']++;
            $log("VERIFY-FAIL {$resource['type']} id={$resource['id']} {$result['error']} ({$result['status']})");
        }
    }
    fwrite(STDOUT, json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    exit($stats['failed'] > 0 ? 1 : 0);
}
if ($capacityBlocked && !$allowOver) {
    fwrite(STDERR, "容量不足：需要 {$candidateBytes} 字节，目标仅剩 {$remaining} 字节。\n");
    exit(2);
}

// ---------------------------------------------------------------- 执行
if ($retry) {
    $reset = StorageMigrationService::resetRetryable(['from' => $fromId, 'to' => $toId, 'batch' => $resume ? $batch : null, 'limit' => $limit]);
    $log("retry：重置 {$reset} 条 retryable_failed 任务");
}

if ($resume || $failedOnly) {
    $filter = ['from' => $fromId, 'to' => $toId, 'limit' => $limit, 'delete_source' => $deleteSource];
    if ($failedOnly) {
        $filter['failed_only'] = true;
    }
    $result = StorageMigrationService::resume($filter);
    $payload = ['mode' => 'resume', 'batch' => $batch, 'keep_source' => !$deleteSource] + $result;
    fwrite(STDOUT, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    exit($result['failed'] > 0 ? 1 : 0);
}

$stats = ['migrated' => 0, 'failed' => 0, 'source_cleanup_pending' => 0, 'manual_review' => 0];
foreach ($resources as $resource) {
    $reservationKey = 'migrate:' . $resource['type'] . ':' . $resource['id'];
    $bytes = 0;
    foreach (Db::fetchAll(
        'SELECT expected_size FROM storage_object_migrations WHERE resource_type = ? AND resource_id = ? AND source_backend_id = ? AND target_backend_id = ?',
        [$resource['type'], $resource['id'], $fromId, $toId]
    ) as $existing) {
        $bytes += (int) $existing['expected_size'];
    }
    if ($bytes <= 0) {
        $bytes = $resource['type'] === 'archive_file'
            ? (int) Db::value("SELECT COALESCE(file_size,0) + COALESCE(original_size,0) FROM archive_files WHERE id = ?", [$resource['id']])
            : (int) Db::value('SELECT COALESCE(size_bytes,0) FROM media WHERE id = ?', [$resource['id']]);
    }
    // reserveOn 要求已存在 held 预留行（与上传链路一致），先建行再占后端容量。
    Db::query('DELETE FROM storage_reservations WHERE reservation_key = ?', [$reservationKey]);
    Db::insert('storage_reservations', [
        'reservation_key' => $reservationKey,
        'owner_type' => 'family',
        'owner_id' => 0,
        'resource_scope' => 'migration',
        'resource_id' => (int) $resource['id'],
        'bytes' => 0,
        'backend_bytes' => max(0, $bytes),
        'status' => 'held',
        'expires_at' => date('Y-m-d H:i:s', time() + 900),
    ]);
    $reserved = $bytes <= 0 || StorageRouter::reserveOn($toId, $reservationKey, max(1, $bytes));
    if (!$reserved && !$allowOver) {
        $stats['failed']++;
        Db::query('DELETE FROM storage_reservations WHERE reservation_key = ?', [$reservationKey]);
        $log("SKIP {$resource['type']} id={$resource['id']} E_TARGET_CAPACITY");
        continue;
    }
    try {
        $result = StorageMigrationService::processResource($resource['type'], $resource['id'], $fromId, $toId, [
            'delete_source' => $deleteSource,
            'batch_id' => $batch,
        ]);
    } finally {
        StorageRouter::releaseBackend($reservationKey);
    }
    if ($result['ok']) {
        $stats['migrated']++;
        $log("OK {$resource['type']} id={$resource['id']} status={$result['status']}");
    } else {
        $stats['failed']++;
        if ($result['status'] === 'source_cleanup_pending') {
            $stats['source_cleanup_pending']++;
        }
        if ($result['status'] === 'manual_review_required') {
            $stats['manual_review']++;
        }
        $log("FAIL {$resource['type']} id={$resource['id']} {$result['error']} ({$result['status']})");
        Audit::log('storage.backends.migrate_failed', 'storage_object_migration', null, [
            'from_backend' => $fromId,
            'to_backend' => $toId,
            'resource_type' => $resource['type'],
            'resource_id' => $resource['id'],
            'error_code' => $result['error'],
            'status' => $result['status'],
        ]);
    }
}

$stats['batch'] = $batch;
$stats['keep_source'] = !$deleteSource;
fwrite(STDOUT, json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
exit($stats['failed'] > 0 ? 1 : 0);
