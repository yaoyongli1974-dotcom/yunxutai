<?php
declare(strict_types=1);

/**
 * v2.8 存储 P2 回归：Endpoint 形态校验、后端重名、删除守卫、
 * verify-only 只读、backfill 容量阻断、reconcile 输出路径守卫、未验证厂商审计。
 *
 * 依赖 bin/test.sh 提供的 FAKE_S3_ENDPOINT 假 S3 服务。
 */

use App\Core\Db;
use App\Core\ObjectStorage;
use App\Core\Storage;
use App\Services\StorageBackendService;

$s3Endpoint = (string) (getenv('FAKE_S3_ENDPOINT') ?: '');
if ($s3Endpoint === '') {
    test('v2.8 P2 测试需要 FAKE_S3_ENDPOINT', function (): void {
        check(false, '未设置 FAKE_S3_ENDPOINT，无法验证对象存储链路');
    });
    return;
}

/** 直接调用 save 建立测试后端；异常不吞，便于断言。 */
function v280_p2_new_backend(string $label, string $endpoint, array $overrides = []): int
{
    return StorageBackendService::save(array_merge([
        'name' => 'v280-p2-' . $label . '-' . bin2hex(random_bytes(4)),
        'provider' => 'minio',
        'endpoint' => $endpoint,
        'bucket' => 'yxt-test',
        'region' => 'us-east-1',
        'object_prefix' => 'v280-p2-' . bin2hex(random_bytes(4)),
        'addressing_style' => 'path',
        'access_key' => 'test-access-key',
        'secret_key' => 'test-secret-key',
        'capacity_bytes' => null,
        'priority' => 100,
        'status' => 'active',
    ], $overrides));
}

/** 捕获 RuntimeException 消息；未抛异常返回空字符串。 */
function v280_p2_capture(callable $fn): string
{
    try {
        $fn();
        return '';
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
}

/** 执行 bin 下的 CLI，合并 stdout/stderr 并返回退出码。 */
function v280_p2_cli(string $script, array $args = []): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/bin/' . $script);
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg((string) $arg);
    }
    $output = [];
    $code = 0;
    exec($cmd . ' 2>&1', $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output)];
}

test('v2.8 P2 保存：带路径的 endpoint 被拒绝', function () use ($s3Endpoint): void {
    $name = 'v280-p2-path-' . bin2hex(random_bytes(4));
    try {
        $message = v280_p2_capture(function () use ($s3Endpoint, $name): void {
            v280_p2_new_backend('path', $s3Endpoint . '/prefix', ['name' => $name]);
        });
        check($message !== '', '带路径 endpoint 应抛出异常');
        check(str_contains($message, '路径'), '异常信息应说明不能包含路径，实际：' . $message);
    } finally {
        Db::query('DELETE FROM storage_backends WHERE name = ?', [$name]);
    }
});

test('v2.8 P2 保存：带查询串的 endpoint 被拒绝', function () use ($s3Endpoint): void {
    $name = 'v280-p2-query-' . bin2hex(random_bytes(4));
    try {
        $message = v280_p2_capture(function () use ($s3Endpoint, $name): void {
            v280_p2_new_backend('query', $s3Endpoint . '/?x=1', ['name' => $name]);
        });
        check($message !== '', '带查询串 endpoint 应抛出异常');
        check(stripos($message, 'SQLSTATE') === false && stripos($message, 'duplicate') === false, '不应暴露底层数据库错误：' . $message);
    } finally {
        Db::query('DELETE FROM storage_backends WHERE name = ?', [$name]);
    }
});

test('v2.8 P2 保存：合法 endpoint 可保存', function () use ($s3Endpoint): void {
    $id = 0;
    try {
        $id = v280_p2_new_backend('valid', $s3Endpoint);
        check($id > 0, '合法 endpoint 应保存成功');
        check(StorageBackendService::find($id) !== null, '保存后应可按 id 查询到后端');
    } finally {
        if ($id > 0) {
            Db::query('DELETE FROM storage_backends WHERE id = ?', [$id]);
        }
    }
});

test('v2.8 P2 保存：重名后端被明确拒绝', function () use ($s3Endpoint): void {
    $name = 'v280-p2-dup-' . bin2hex(random_bytes(4));
    try {
        $first = v280_p2_new_backend('dup', $s3Endpoint, ['name' => $name]);
        check($first > 0, '首次保存应成功');
        $message = v280_p2_capture(fn (): int => v280_p2_new_backend('dup', $s3Endpoint, ['name' => $name]));
        check($message !== '', '重名保存应抛出异常');
        check(str_contains($message, '已存在'), '重名信息应明确提示已存在，实际：' . $message);
        check(stripos($message, 'SQLSTATE') === false && stripos($message, 'duplicate') === false, '不应暴露底层数据库错误：' . $message);
        check((int) Db::value('SELECT COUNT(*) FROM storage_backends WHERE name = ?', [$name]) === 1, '重名保存不得写入第二条记录');
    } finally {
        Db::query('DELETE FROM storage_backends WHERE name = ?', [$name]);
    }
});

test('v2.8 P2 删除守卫：未完成迁移任务阻止删除', function () use ($s3Endpoint): void {
    $backendId = 0;
    $taskId = 0;
    try {
        $backendId = v280_p2_new_backend('del-mig', $s3Endpoint);
        $suffix = bin2hex(random_bytes(4));
        $taskId = Db::insert('storage_object_migrations', [
            'task_key' => 'p2-guard-' . $suffix,
            'batch_id' => '',
            'resource_type' => 'archive_file',
            'resource_id' => 0,
            'component' => 'main',
            'source_backend_id' => $backendId,
            'target_backend_id' => $backendId,
            'source_key' => 'p2/source-' . $suffix,
            'target_key' => 'p2/target-' . $suffix,
            'status' => 'pending',
        ]);
        $message = v280_p2_capture(fn () => StorageBackendService::delete($backendId));
        check($message !== '', '存在未完成迁移任务时删除应失败');
        check(str_contains($message, '未完成迁移任务'), '应提示未完成迁移任务，实际：' . $message);
        check(StorageBackendService::find($backendId) !== null, '被拒绝删除的后端应仍然存在');
    } finally {
        if ($taskId > 0) {
            Db::query('DELETE FROM storage_object_migrations WHERE id = ?', [$taskId]);
        }
        if ($backendId > 0) {
            Db::query('DELETE FROM storage_backends WHERE id = ?', [$backendId]);
        }
    }
});

test('v2.8 P2 删除守卫：进行中的容量预留阻止删除', function () use ($s3Endpoint): void {
    $backendId = 0;
    $reservationId = 0;
    try {
        $backendId = v280_p2_new_backend('del-res', $s3Endpoint);
        $reservationId = Db::insert('storage_reservations', [
            'reservation_key' => 'p2-res-' . bin2hex(random_bytes(4)),
            'owner_type' => 'family',
            'owner_id' => 0,
            'resource_scope' => 'space',
            'resource_id' => null,
            'bytes' => 1,
            'backend_bytes' => 1,
            'backend_id' => $backendId,
            'status' => 'held',
            'expires_at' => date('Y-m-d H:i:s', time() + 600),
        ]);
        $message = v280_p2_capture(fn () => StorageBackendService::delete($backendId));
        check($message !== '', '存在进行中容量预留时删除应失败');
        check(str_contains($message, '容量预留'), '应提示容量预留，实际：' . $message);
        check(StorageBackendService::find($backendId) !== null, '被拒绝删除的后端应仍然存在');
    } finally {
        if ($reservationId > 0) {
            Db::query('DELETE FROM storage_reservations WHERE id = ?', [$reservationId]);
        }
        if ($backendId > 0) {
            Db::query('DELETE FROM storage_backends WHERE id = ?', [$backendId]);
        }
    }
});

test('v2.8 P2 删除守卫：无引用后端可删除', function () use ($s3Endpoint): void {
    $backendId = v280_p2_new_backend('del-ok', $s3Endpoint);
    try {
        StorageBackendService::delete($backendId);
        check(Db::fetch('SELECT id FROM storage_backends WHERE id = ?', [$backendId]) === null, '无引用后端应被删除');
    } finally {
        Db::query('DELETE FROM storage_backends WHERE id = ?', [$backendId]);
    }
});

test('v2.8 P2 verify-only 只读：不建迁移预留、不改归属', function () use ($s3Endpoint): void {
    $sourceId = 0;
    $targetId = 0;
    $fileId = 0;
    $archiveId = 0;
    $mainAbs = null;
    try {
        $source = v280_backend('p2-verify-src', $s3Endpoint);
        $target = v280_backend('p2-verify-dst', $s3Endpoint);
        $sourceId = (int) $source['id'];
        $targetId = (int) $target['id'];
        $archive = v280_archive($source, false, true);
        $fileId = (int) $archive['file_id'];
        $archiveId = (int) $archive['archive_id'];
        $mainKey = (string) $archive['main'];
        $mainAbs = Storage::absolute($mainKey);
        check($mainAbs !== null && is_file($mainAbs), '前置：本地主文件缺失');
        // 目标端预先写入相同内容，供 verify-only 校验源/目标一致性（只读操作）。
        ObjectStorage::putObject($mainKey, (string) $mainAbs, 'application/octet-stream', $target);

        $before = (int) Db::value("SELECT COUNT(*) FROM storage_reservations WHERE resource_scope = 'migration' AND status = 'held'");
        // v2.8 P2：--verify-only 已是独立只读模式，不需要 --apply，也不应写预留或改归属。
        $run = v280_p2_cli('storage-migrate-backends.php', [
            '--from=' . $sourceId,
            '--to=' . $targetId,
            '--type=archive',
            '--verify-only',
        ]);
        check($run['code'] === 0, 'verify-only 应退出 0，实际：' . $run['code'] . '，输出：' . $run['output']);
        $after = (int) Db::value("SELECT COUNT(*) FROM storage_reservations WHERE resource_scope = 'migration' AND status = 'held'");
        check($after === $before, 'verify-only 不得新增 held 迁移预留：before=' . $before . ' after=' . $after);
        $owner = Db::value('SELECT storage_backend_id FROM archive_files WHERE id = ?', [$fileId]);
        check($owner !== null && (int) $owner === $sourceId, 'verify-only 不得改变数据库归属，实际：' . var_export($owner, true));
    } finally {
        if ($sourceId > 0 || $targetId > 0) {
            Db::query(
                'DELETE FROM storage_object_migrations WHERE source_backend_id IN (?, ?) OR target_backend_id IN (?, ?)',
                [$sourceId, $targetId, $sourceId, $targetId]
            );
            Db::query('DELETE FROM storage_backends WHERE id IN (?, ?)', [$sourceId, $targetId]);
        }
        if ($fileId > 0) {
            Db::query('DELETE FROM archive_files WHERE id = ?', [$fileId]);
        }
        if ($archiveId > 0) {
            Db::query('DELETE FROM archives WHERE id = ?', [$archiveId]);
        }
        if ($mainAbs !== null) {
            @unlink($mainAbs);
        }
    }
});

test('v2.8 P2 backfill：超容量写入被阻断', function () use ($s3Endpoint): void {
    $baseId = 0;
    $tinyId = 0;
    $fileId = 0;
    $archiveId = 0;
    try {
        $baseId = v280_p2_new_backend('backfill-src', $s3Endpoint);
        $tinyId = v280_p2_new_backend('tiny', $s3Endpoint, ['capacity_bytes' => 1]);
        $archive = v280_archive(StorageBackendService::find($baseId) ?? [], false, true);
        $fileId = (int) $archive['file_id'];
        $archiveId = (int) $archive['archive_id'];

        // 构造一条 storage_backend_id 为 NULL 的 s3 档案行。
        Db::update('archive_files', ['storage_backend_id' => null], 'id = ?', [$fileId]);

        $run = v280_p2_cli('storage-backends-backfill.php', ['--backend=' . $tinyId, '--apply']);
        check($run['code'] === 2, '超容量回填应退出 2，实际：' . $run['code'] . '，输出：' . $run['output']);
        check(str_contains($run['output'], '容量不足'), '应提示容量不足，输出：' . $run['output']);
        $owner = Db::value('SELECT storage_backend_id FROM archive_files WHERE id = ?', [$fileId]);
        check($owner === null, '被阻断的行 storage_backend_id 应仍为 NULL，实际：' . var_export($owner, true));
    } finally {
        if ($fileId > 0) {
            Db::query('DELETE FROM archive_files WHERE id = ?', [$fileId]);
        }
        if ($archiveId > 0) {
            Db::query('DELETE FROM archives WHERE id = ?', [$archiveId]);
        }
        $ids = array_values(array_filter([$baseId, $tinyId], static fn (int $id): bool => $id > 0));
        if ($ids !== []) {
            Db::query('DELETE FROM storage_backends WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        }
    }
});

test('v2.8 P2 reconcile：--output 路径守卫', function () use ($s3Endpoint): void {
    $backendId = v280_p2_new_backend('reconcile', $s3Endpoint);
    $relative = 'storage/logs/v280-p2-reconcile.json';
    $absolute = BASE_PATH . '/' . $relative;
    try {
        $outside = v280_p2_cli('storage-reconcile.php', ['--backend=' . $backendId, '--output=/tmp/x.json']);
        check($outside['code'] === 1, '非 storage/logs 绝对路径应退出 1，实际：' . $outside['code'] . '，输出：' . $outside['output']);

        $traversal = v280_p2_cli('storage-reconcile.php', ['--backend=' . $backendId, '--output=../../etc/x.json']);
        check($traversal['code'] === 1, '含 .. 的路径应退出 1，实际：' . $traversal['code'] . '，输出：' . $traversal['output']);

        @unlink($absolute);
        $ok = v280_p2_cli('storage-reconcile.php', ['--backend=' . $backendId, '--output=' . $relative]);
        check($ok['code'] === 0, 'storage/logs 下路径应退出 0，实际：' . $ok['code'] . '，输出：' . $ok['output']);
        check(is_file($absolute), '合法路径应写出报告文件');
    } finally {
        @unlink($absolute);
        Db::query('DELETE FROM storage_backends WHERE id = ?', [$backendId]);
    }
});

test('v2.8 P2 审计：未验证 provider 记录审计', function () use ($s3Endpoint): void {
    $id = 0;
    try {
        $id = v280_p2_new_backend('audit', $s3Endpoint, ['provider' => 'minio']);
        $count = (int) Db::value(
            "SELECT COUNT(*) FROM audit_logs
             WHERE action = 'storage.backend.unverified_provider' AND target_type = 'storage_backend' AND target_id = ?",
            [$id]
        );
        check($count > 0, '未验证 provider 保存应写入审计日志');
    } finally {
        if ($id > 0) {
            Db::query("DELETE FROM audit_logs WHERE action = 'storage.backend.unverified_provider' AND target_id = ?", [$id]);
            Db::query('DELETE FROM storage_backends WHERE id = ?', [$id]);
        }
    }
});
