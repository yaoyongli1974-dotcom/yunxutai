<?php
declare(strict_types=1);

/**
 * v2.8 存储可靠性专项测试。
 *
 * 依赖 bin/test.sh 启动的假 S3 服务（tests/Support/fake-s3-router.php），
 * 覆盖：真实探针读写校验、探针残留治理、draining/disabled 语义、
 * 跨后端迁移状态机、SHA-256 完整性、原始副本独立校验、源删除安全门、
 * 并发归属保护、回读失败重试、容量口径与只读对账。
 */

use App\Core\Db;
use App\Core\ObjectStorage;
use App\Core\Storage;
use App\Services\StorageBackendService;
use App\Services\StorageMigrationService;
use App\Services\StorageRouter;

$s3Endpoint = (string) (getenv('FAKE_S3_ENDPOINT') ?: '');
$fakeData = (string) (getenv('FAKE_S3_DATA') ?: (sys_get_temp_dir() . '/yxt-fake-s3'));

/**
 * @param array<string,mixed> $extra
 * @return array<string,mixed>
 */
function v280_backend(string $label, string $endpoint, string $prefix = ''): array
{
    $id = StorageBackendService::save([
        'name' => 'v280-' . $label . '-' . bin2hex(random_bytes(3)),
        'provider' => 'minio',
        'endpoint' => $endpoint,
        'bucket' => 'yxt-test',
        'region' => 'us-east-1',
        'object_prefix' => $prefix !== '' ? $prefix : 'v280-' . bin2hex(random_bytes(4)),
        'addressing_style' => 'path',
        'access_key' => 'test-access-key',
        'secret_key' => 'test-secret-key',
        'capacity_bytes' => null,
        'priority' => 100,
        'status' => 'active',
    ]);
    return StorageBackendService::find($id) ?? [];
}

/** 写入本地文件并返回 [relative, absolute, size, sha] */
function v280_local_file(string $name, string $content): array
{
    $dir = Storage::uploadsPath() . '/v280';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $relative = 'v280/' . $name;
    $absolute = $dir . '/' . $name;
    file_put_contents($absolute, $content);
    return [$relative, $absolute, strlen($content), hash('sha256', $content)];
}

function v280_task(string $type, int $id, string $component, int $from, int $to): ?array
{
    return Db::fetch(
        'SELECT * FROM storage_object_migrations WHERE task_key = ? LIMIT 1',
        [StorageMigrationService::taskKey($type, $id, $component, $from, $to)]
    );
}

function v280_flag(string $file, bool $on): void
{
    global $fakeData;
    if (!is_dir($fakeData)) {
        mkdir($fakeData, 0775, true);
    }
    $path = $fakeData . '/' . $file;
    if ($on) {
        file_put_contents($path, '1');
    } else {
        @unlink($path);
    }
}

/** @return array{archive_id:int,file_id:int,main:string,original:?string} */
function v280_archive(array $sourceBackend, bool $withOriginal, bool $writeLocal = true): array
{
    $suffix = bin2hex(random_bytes(4));
    $familyId = Db::insert('families', [
        'name' => 'v280-family-' . $suffix,
        'slug' => 'v280-family-' . $suffix,
        'owner_user_id' => 1,
    ]);
    $archiveId = Db::insert('archives', [
        'family_id' => $familyId,
        'title' => 'v280-archive-' . $suffix,
        'created_by' => 1,
    ]);
    [$mainKey, $mainAbs, $mainSize, $mainSha] = v280_local_file('main-' . $suffix . '.bin', random_bytes(96));
    $originalKey = null;
    $originalAbs = null;
    $originalSize = 0;
    $originalSha = null;
    if ($withOriginal) {
        [$originalKey, $originalAbs, $originalSize, $originalSha] = v280_local_file('original-' . $suffix . '.bin', random_bytes(128));
    }
    if ($writeLocal) {
        ObjectStorage::putObject($mainKey, $mainAbs, 'application/octet-stream', $sourceBackend);
        if ($originalKey !== null && $originalAbs !== null) {
            ObjectStorage::putObject($originalKey, $originalAbs, 'application/octet-stream', $sourceBackend);
        }
    }
    $fileId = Db::insert('archive_files', [
        'archive_id' => $archiveId,
        'storage_key' => $mainKey,
        'original_filename' => 'main.bin',
        'mime_type' => 'application/octet-stream',
        'file_size' => $mainSize,
        'sha256' => $mainSha,
        'file_role' => 'original',
        'processing_status' => 'ready',
        'storage_driver' => 's3',
        'storage_backend_id' => (int) $sourceBackend['id'],
        'original_storage_key' => $originalKey,
        'original_size' => $originalKey === null ? null : $originalSize,
        'original_sha256' => $originalSha,
        'object_key' => ObjectStorage::objectKey($mainKey, $sourceBackend),
        'remote_sync_status' => 'synced',
        'deletion_status' => 'active',
    ]);
    return ['archive_id' => $archiveId, 'file_id' => $fileId, 'main' => $mainKey, 'original' => $originalKey];
}

function v280_media(array $sourceBackend, bool $writeLocal = true): array
{
    $suffix = bin2hex(random_bytes(4));
    [$key, $abs, $size, $sha] = v280_local_file('media-' . $suffix . '.bin', random_bytes(80));
    if ($writeLocal) {
        ObjectStorage::putObject($key, $abs, 'application/octet-stream', $sourceBackend);
    }
    $id = Db::insert('media', [
        'memorial_id' => 1,
        'uploader_id' => 1,
        'kind' => 'document',
        'disk_path' => $key,
        'original_name' => 'media.bin',
        'mime' => 'application/octet-stream',
        'size_bytes' => $size,
        'visibility' => 'members',
        'status' => 'active',
        'storage_driver' => 's3',
        'storage_backend_id' => (int) $sourceBackend['id'],
    ]);
    return ['id' => $id, 'key' => $key, 'size' => $size, 'sha' => $sha];
}

if ($s3Endpoint === '') {
    test('v2.8 存储测试需要 FAKE_S3_ENDPOINT', function (): void {
        check(false, '未设置 FAKE_S3_ENDPOINT，无法验证真实对象读写链路');
    });
    return;
}

test('探针：active 后端必须完成 PUT/HEAD/GET/SHA/DELETE 全链路', function () use ($s3Endpoint): void {
    $backend = v280_backend('probe-ok', $s3Endpoint);
    $result = StorageBackendService::test((int) $backend['id']);
    check($result['status'] === 'healthy', '健康探针应返回 healthy，实际：' . $result['status']);
    check(($result['mode'] ?? '') === 'full', 'active 后端应执行完整探针');
    $ledger = Db::fetch('SELECT * FROM storage_probe_objects WHERE probe_key = ?', [(string) $result['probe_key']]);
    check($ledger !== null, '探针对象必须登记台账');
    check((string) $ledger['status'] === 'deleted', '探针删除确认后台账应为 deleted');
    check((int) Db::value("SELECT COUNT(*) FROM storage_probe_objects WHERE backend_id = ? AND status IN ('written','verified','delete_failed','abandoned')", [(int) $backend['id']]) === 0, '健康探针不得留下残留');
});

test('探针：读回内容损坏不得报告健康', function () use ($s3Endpoint): void {
    $backend = v280_backend('probe-corrupt', $s3Endpoint);
    v280_flag('__corrupt_all__', true);
    try {
        $result = StorageBackendService::test((int) $backend['id']);
    } finally {
        v280_flag('__corrupt_all__', false);
    }
    check($result['status'] === 'unhealthy', '内容不一致必须判定 unhealthy，实际：' . $result['status']);
    $row = StorageBackendService::find((int) $backend['id']);
    check((string) $row['last_health_status'] === 'unhealthy', '数据库健康状态必须为 unhealthy');
});

test('探针：删除失败进入 cleanup_pending 且可清理残留', function () use ($s3Endpoint): void {
    $backend = v280_backend('probe-cleanup', $s3Endpoint);
    v280_flag('__fail_delete_all__', true);
    try {
        $result = StorageBackendService::test((int) $backend['id']);
    } finally {
        v280_flag('__fail_delete_all__', false);
    }
    check($result['status'] === 'cleanup_pending', '删除未确认必须为 cleanup_pending，实际：' . $result['status']);
    $residue = Db::fetchAll("SELECT * FROM storage_probe_objects WHERE backend_id = ? AND status = 'delete_failed'", [(int) $backend['id']]);
    check(count($residue) === 1, '删除失败探针必须登记为残留');
    $cleanup = StorageBackendService::cleanupProbeResidue((int) $backend['id'], true, 10);
    check($cleanup['deleted'] === 1 && $cleanup['failed'] === 0, '残留清理应成功');
    check((int) Db::value("SELECT COUNT(*) FROM storage_probe_objects WHERE backend_id = ? AND status IN ('written','verified','delete_failed','abandoned')", [(int) $backend['id']]) === 0, '清理后不应有残留');
});

test('探针：draining 只读探测不写入，disabled 保持 unknown', function () use ($s3Endpoint): void {
    $backend = v280_backend('probe-draining', $s3Endpoint);
    StorageBackendService::setStatus((int) $backend['id'], 'draining');
    $before = count(ObjectStorage::listObjects($backend, trim((string) $backend['object_prefix'], '/'))['objects']);
    $result = StorageBackendService::test((int) $backend['id']);
    $after = count(ObjectStorage::listObjects($backend, trim((string) $backend['object_prefix'], '/'))['objects']);
    check(($result['mode'] ?? '') === 'readonly', 'draining 应执行只读探测');
    check($before === $after, 'draining 探针不得产生新对象');
    check($result['status'] === 'healthy', 'draining 只读探测应可用');

    StorageBackendService::setStatus((int) $backend['id'], 'disabled');
    $disabled = StorageBackendService::test((int) $backend['id']);
    check($disabled['status'] === 'unknown', 'disabled 后端不应写入探针');
    $row = StorageBackendService::find((int) $backend['id']);
    check((string) $row['last_health_status'] === 'unknown', 'disabled 健康状态应为 unknown');
});

test('迁移：主档案与原始副本独立校验并提交归属（保留源）', function () use ($s3Endpoint): void {
    $source = v280_backend('mig-src', $s3Endpoint);
    $target = v280_backend('mig-dst', $s3Endpoint);
    $archive = v280_archive($source, true);
    $result = StorageMigrationService::processResource('archive_file', $archive['file_id'], (int) $source['id'], (int) $target['id'], []);
    check($result['ok'], '迁移应成功：' . json_encode($result, JSON_UNESCAPED_UNICODE));
    $row = Db::fetch('SELECT * FROM archive_files WHERE id = ?', [$archive['file_id']]);
    check((int) $row['storage_backend_id'] === (int) $target['id'], '数据库归属应更新到目标后端');
    check((string) $row['object_key'] === ObjectStorage::objectKey($archive['main'], $target), 'object_key 应为目标后端键');
    $mainTask = v280_task('archive_file', $archive['file_id'], 'main', (int) $source['id'], (int) $target['id']);
    $originalTask = v280_task('archive_file', $archive['file_id'], 'original', (int) $source['id'], (int) $target['id']);
    check((string) $mainTask['status'] === 'completed', '主档案任务应 completed');
    check((string) $originalTask['status'] === 'completed', '原始副本任务应 completed');
    check((string) $mainTask['actual_sha256'] === (string) $row['sha256'], '任务摘要应与主档案一致');
    $targetVerify = ObjectStorage::verifyObject($archive['main'], $target);
    check($targetVerify['status'] === 'verified', '目标对象应可读回');
    $sourceHead = ObjectStorage::headObject($archive['main'], $source);
    check($sourceHead['status'] === 'exists', '默认策略必须保留源对象');
});

test('迁移：重复执行幂等，不重复创建任务', function () use ($s3Endpoint): void {
    $source = v280_backend('idem-src', $s3Endpoint);
    $target = v280_backend('idem-dst', $s3Endpoint);
    $media = v280_media($source);
    $first = StorageMigrationService::processResource('media', $media['id'], (int) $source['id'], (int) $target['id'], []);
    check($first['ok'], '首次迁移应成功');
    $second = StorageMigrationService::processResource('media', $media['id'], (int) $source['id'], (int) $target['id'], []);
    check($second['ok'], '重复迁移应幂等成功');
    $count = (int) Db::value(
        'SELECT COUNT(*) FROM storage_object_migrations WHERE resource_type = ? AND resource_id = ? AND source_backend_id = ? AND target_backend_id = ?',
        ['media', $media['id'], (int) $source['id'], (int) $target['id']]
    );
    check($count === 1, '同一资源/组件/后端组合只能有一个任务，实际：' . $count);
});

test('迁移：--delete-source 仅在归属提交后删除并记录状态', function () use ($s3Endpoint): void {
    $source = v280_backend('del-src', $s3Endpoint);
    $target = v280_backend('del-dst', $s3Endpoint);
    $media = v280_media($source);
    $result = StorageMigrationService::processResource('media', $media['id'], (int) $source['id'], (int) $target['id'], ['delete_source' => true]);
    check($result['ok'], '删除源对象流程应成功：' . json_encode($result, JSON_UNESCAPED_UNICODE));
    $task = v280_task('media', $media['id'], 'main', (int) $source['id'], (int) $target['id']);
    check((string) $task['source_cleanup_status'] === 'deleted', '源清理状态应为 deleted');
    check(ObjectStorage::headObject($media['key'], $source)['status'] === 'missing', '源对象应已删除');
    check(ObjectStorage::verifyObject($media['key'], $target)['status'] === 'verified', '目标对象必须保留');
});

test('迁移：未提交归属时 cleanupTask 拒绝删除源对象', function () use ($s3Endpoint): void {
    $source = v280_backend('gate-src', $s3Endpoint);
    $target = v280_backend('gate-dst', $s3Endpoint);
    $media = v280_media($source);
    $task = StorageMigrationService::ensureTask('media', $media['id'], 'main', (int) $source['id'], (int) $target['id']);
    $result = StorageMigrationService::cleanupTask((int) $task['id']);
    check(!$result['ok'], '未提交归属时清理必须被拒绝');
    check($result['error'] === 'E_NOT_COMMITTED', '应返回 E_NOT_COMMITTED');
    check(ObjectStorage::headObject($media['key'], $source)['status'] === 'exists', '拒绝清理时源对象必须存在');
});

test('迁移：目标内容损坏不得更新归属、不得删除源', function () use ($s3Endpoint): void {
    $source = v280_backend('bad-src', $s3Endpoint);
    $target = v280_backend('bad-dst', $s3Endpoint);
    $media = v280_media($source);
    v280_flag('__corrupt_put_all__', true);
    try {
        $result = StorageMigrationService::processResource('media', $media['id'], (int) $source['id'], (int) $target['id'], ['delete_source' => true]);
    } finally {
        v280_flag('__corrupt_put_all__', false);
    }
    check(!$result['ok'], '内容不一致时迁移必须失败');
    $task = v280_task('media', $media['id'], 'main', (int) $source['id'], (int) $target['id']);
    check((string) $task['status'] === 'retryable_failed', '任务应可重试，实际：' . $task['status']);
    check((string) $task['error_code'] === 'E_TARGET_CHECKSUM_MISMATCH', '错误码应为摘要不一致');
    $row = Db::fetch('SELECT * FROM media WHERE id = ?', [$media['id']]);
    check((int) $row['storage_backend_id'] === (int) $source['id'], '失败时数据库归属不得变更');
    check(ObjectStorage::headObject($media['key'], $source)['status'] === 'exists', '失败时源对象不得删除');

    $retry = StorageMigrationService::processResource('media', $media['id'], (int) $source['id'], (int) $target['id'], []);
    check($retry['ok'], '故障解除后重试应成功');
});

test('迁移：原始副本缺失必须阻断，不得把主档案成功当作整体成功', function () use ($s3Endpoint): void {
    $source = v280_backend('orig-src', $s3Endpoint);
    $target = v280_backend('orig-dst', $s3Endpoint);
    $archive = v280_archive($source, true, true);
    // 删除原始副本的本地文件与源远端对象，模拟真实缺失。
    $originalKey = (string) $archive['original'];
    $abs = Storage::absolute($originalKey);
    if ($abs !== null) {
        @unlink($abs);
    }
    ObjectStorage::deleteObjectResult($originalKey, $source);
    $result = StorageMigrationService::processResource('archive_file', $archive['file_id'], (int) $source['id'], (int) $target['id'], []);
    check(!$result['ok'], '原始副本缺失时迁移必须失败');
    $originalTask = v280_task('archive_file', $archive['file_id'], 'original', (int) $source['id'], (int) $target['id']);
    check((string) $originalTask['status'] === 'manual_review_required', '原始副本缺失应进入人工核验');
    check((string) $originalTask['error_code'] === 'E_SOURCE_MISSING', '错误码应为 E_SOURCE_MISSING');
    $row = Db::fetch('SELECT * FROM archive_files WHERE id = ?', [$archive['file_id']]);
    check((int) $row['storage_backend_id'] === (int) $source['id'], '原始副本失败时不得提交归属');
});

test('迁移：本地缺失但源远端可读时必须校验后继续', function () use ($s3Endpoint): void {
    $source = v280_backend('remote-src', $s3Endpoint);
    $target = v280_backend('remote-dst', $s3Endpoint);
    $archive = v280_archive($source, true, true);
    $abs = Storage::absolute($archive['main']);
    if ($abs !== null) {
        @unlink($abs);
    }
    $originalAbs = Storage::absolute((string) $archive['original']);
    if ($originalAbs !== null) {
        @unlink($originalAbs);
    }
    $result = StorageMigrationService::processResource('archive_file', $archive['file_id'], (int) $source['id'], (int) $target['id'], []);
    check($result['ok'], '源远端存在时应能继续迁移：' . json_encode($result, JSON_UNESCAPED_UNICODE));
    check(ObjectStorage::verifyObject($archive['main'], $target)['status'] === 'verified', '目标主档案必须完整');
});

test('迁移：并发归属变化触发人工核验，不覆盖其他任务', function () use ($s3Endpoint): void {
    $source = v280_backend('race-src', $s3Endpoint);
    $target = v280_backend('race-dst', $s3Endpoint);
    $other = v280_backend('race-other', $s3Endpoint);
    $media = v280_media($source);
    StorageMigrationService::ensureTask('media', $media['id'], 'main', (int) $source['id'], (int) $target['id']);
    // 模拟另一迁移已先一步改归属。
    Db::update('media', ['storage_backend_id' => (int) $other['id']], 'id = ?', [$media['id']]);
    $result = StorageMigrationService::processResource('media', $media['id'], (int) $source['id'], (int) $target['id'], []);
    check(!$result['ok'], '归属已被并发修改时不得继续');
    check($result['error'] === 'E_CONCURRENT_MIGRATION', '应识别并发迁移，实际：' . (string) $result['error']);
    $row = Db::fetch('SELECT * FROM media WHERE id = ?', [$media['id']]);
    check((int) $row['storage_backend_id'] === (int) $other['id'], '不得覆盖其他任务写入的归属');
});

test('迁移：源删除结果未知时进入待清理并可重试', function () use ($s3Endpoint): void {
    $source = v280_backend('unknown-src', $s3Endpoint);
    $target = v280_backend('unknown-dst', $s3Endpoint);
    $media = v280_media($source);
    $migrated = StorageMigrationService::processResource('media', $media['id'], (int) $source['id'], (int) $target['id'], []);
    check($migrated['ok'], '预置迁移应成功');
    $task = v280_task('media', $media['id'], 'main', (int) $source['id'], (int) $target['id']);
    Db::update('storage_object_migrations', [
        'status' => 'metadata_committed',
        'source_cleanup_status' => 'pending',
    ], 'id = ?', [(int) $task['id']]);
    // 把源后端 Endpoint 指向不可达端口，制造 unknown 结果。
    Db::update('storage_backends', ['endpoint' => 'http://127.0.0.1:9'], 'id = ?', [(int) $source['id']]);
    $cleanup = StorageMigrationService::cleanupTask((int) $task['id']);
    check(!$cleanup['ok'], '删除结果未知时不得报告完成');
    $after = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ?', [(int) $task['id']]);
    check((string) $after['status'] === 'source_cleanup_pending', '未知结果应进入 source_cleanup_pending，实际：' . $after['status']);
    Db::update('storage_backends', ['endpoint' => $s3Endpoint], 'id = ?', [(int) $source['id']]);
    $retry = StorageMigrationService::cleanupTask((int) $task['id']);
    check($retry['ok'], '源恢复可达后重试清理应成功：' . (string) $retry['error']);
});

test('容量：口径拆分与 draining 停止写入预留', function () use ($s3Endpoint): void {
    $backend = v280_backend('cap', $s3Endpoint);
    $media = v280_media($backend);
    $usage = StorageBackendService::usageBreakdown((int) $backend['id']);
    check($usage['media_bytes'] >= $media['size'], '媒体口径应包含新增对象');
    check($usage['accounted_bytes'] === $usage['main_bytes'] + $usage['original_bytes'] + $usage['media_bytes'], '会计口径应等于各分项之和');
    $key = 'cap-test-' . bin2hex(random_bytes(3));
    Db::insert('storage_reservations', [
        'reservation_key' => $key,
        'owner_type' => 'family',
        'owner_id' => 0,
        'resource_scope' => 'migration',
        'bytes' => 0,
        'backend_bytes' => 1024,
        'status' => 'held',
        'expires_at' => date('Y-m-d H:i:s', time() + 300),
    ]);
    check(StorageRouter::reserveOn((int) $backend['id'], $key, 1024), 'active 后端应允许预留');
    StorageBackendService::setStatus((int) $backend['id'], 'draining');
    check(!StorageRouter::reserveOn((int) $backend['id'], $key, 1024), 'draining 后端必须停止新写入预留');
});

test('探针清理：拒绝删除非探针前缀对象', function () use ($s3Endpoint): void {
    $backend = v280_backend('guard', $s3Endpoint);
    $key = 'archives/v280/legit-' . bin2hex(random_bytes(3)) . '.bin';
    [$relative, $abs] = v280_local_file('guard-' . bin2hex(random_bytes(3)) . '.bin', 'legit');
    ObjectStorage::putObject($key, $abs, 'application/octet-stream', $backend);
    Db::insert('storage_probe_objects', [
        'backend_id' => (int) $backend['id'],
        'probe_key' => $key,
        'size_bytes' => 5,
        'sha256' => hash('sha256', 'legit'),
        'status' => 'delete_failed',
    ]);
    $result = StorageBackendService::cleanupProbeResidue((int) $backend['id'], true, 10);
    check($result['failed'] >= 1, '非探针前缀必须拒绝删除');
    check(ObjectStorage::headObject($key, $backend)['status'] === 'exists', '业务对象绝不能被探针清理删除');
});

test('对账：只读识别孤儿对象且不删除', function () use ($s3Endpoint): void {
    $backend = v280_backend('recon', $s3Endpoint);
    $media = v280_media($backend);
    $orphanKey = 'v280-orphan-' . bin2hex(random_bytes(4)) . '.bin';
    [, $orphanAbs] = v280_local_file('orphan-' . bin2hex(random_bytes(4)) . '.bin', random_bytes(32));
    ObjectStorage::putObject($orphanKey, $orphanAbs, 'application/octet-stream', $backend);
    $command = ['php', 'bin/storage-reconcile.php', '--backend=' . (int) $backend['id'], '--json'];
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $env = getenv();
    $env['DB_DATABASE'] = (string) config('db.database');
    $process = proc_open($command, $descriptors, $pipes, BASE_PATH, $env);
    check(is_resource($process), '无法启动对账 CLI');
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    check($code === 0, '只读对账应退出 0，stderr=' . $stderr);
    $report = json_decode((string) $stdout, true);
    check(is_array($report), '对账输出必须是 JSON');
    $entry = $report['backends'][0] ?? [];
    check((int) $entry['orphan_remote'] >= 1, '应识别远端孤儿对象');
    check(ObjectStorage::headObject($orphanKey, $backend)['status'] === 'exists', '对账不得删除孤儿对象');
});

test('CDN：私有下载不得走 CDN，配置拒绝凭据/路径/查询串', function () use ($s3Endpoint): void {
    $backend = v280_backend('cdn', $s3Endpoint);
    Db::update('storage_backends', ['public_cdn_base' => 'https://cdn.example.com'], 'id = ?', [(int) $backend['id']]);
    $backend = StorageBackendService::find((int) $backend['id']);
    $url = ObjectStorage::presignedGetUrl('v280/private.bin', 300, null, null, $backend);
    $origin = (string) parse_url($s3Endpoint, PHP_URL_HOST) . ':' . (string) (parse_url($s3Endpoint, PHP_URL_PORT) ?: 80);
    check(str_contains($url, $origin), '私有下载必须直达源站签名地址：' . $url);
    check(!str_contains($url, 'cdn.example.com'), '私有档案下载不得使用公共 CDN');
    foreach (['https://user:pass@cdn.example.com', 'https://cdn.example.com/assets', 'https://cdn.example.com?a=1', 'https://127.0.0.1'] as $bad) {
        $rejected = false;
        try {
            StorageBackendService::normalizeCdnBase($bad);
        } catch (RuntimeException $e) {
            $rejected = true;
        }
        check($rejected, '非法 CDN 地址必须拒绝：' . $bad);
    }
    check(StorageBackendService::normalizeCdnBase('https://cdn.example.com/') === 'https://cdn.example.com', '合法 CDN 域名应规范化');
});

test('Provider：能力声明不得把协议仿真当作真实云验证', function (): void {
    $providers = StorageBackendService::providers();
    check($providers['cos']['real_provider_verified'] === false, 'COS 未接入真实云，不得声称真实验证');
    check($providers['s3']['production_approved'] === false, 'S3 未完成真实账号验证，不得标记生产批准');
    check($providers['oss']['code_supported'] === false, 'OSS4 签名未实现，不得标记代码支持');
    check($providers['minio']['unit_tested'] === true, 'MinIO 协议路径应有仿真单测覆盖');
});

test('迁移：安全终止未提交任务，不提交归属也不删除源', function (): void {
    $from = v280_backend('cancel-from', (string) getenv('FAKE_S3_ENDPOINT'));
    $to = v280_backend('cancel-to', (string) getenv('FAKE_S3_ENDPOINT'));
    $fixture = v280_archive($from, false);
    $task = StorageMigrationService::ensureTask('archive_file', (int) $fixture['file_id'], 'main', (int) $from['id'], (int) $to['id']);
    check($task !== [], '终止用例必须创建任务');
    $cancel = StorageMigrationService::cancelTasks(['id' => (int) $task['id']], true);
    check($cancel['cancelled'] === 1, '未提交任务应直接进入 cancelled');
    $row = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ?', [(int) $task['id']]);
    check((string) $row['status'] === 'cancelled', '任务状态必须为 cancelled');
    check((int) Db::value('SELECT storage_backend_id FROM archive_files WHERE id = ?', [(int) $fixture['file_id']]) === (int) $from['id'], '终止后数据库归属不得变化');
    check(ObjectStorage::headObject($fixture['main'], $from)['status'] === 'exists', '终止后源对象必须保留');
    $result = StorageMigrationService::processResource('archive_file', (int) $fixture['file_id'], (int) $from['id'], (int) $to['id'], ['batch_id' => 'cancel-test']);
    check(!$result['ok'] && $result['status'] === 'cancelled' && $result['error'] === 'E_CANCELLED', '已终止任务再次执行必须返回 E_CANCELLED，不得继续上传或提交');
    check(ObjectStorage::headObject($fixture['main'], $to)['status'] === 'missing', '已终止任务不得继续写入目标');
    $audits = (int) Db::value(
        "SELECT COUNT(*) FROM audit_logs WHERE target_type = 'storage_object_migration' AND target_id = ? AND action IN ('storage.backends.task_created','storage.backends.cancelled')",
        [(int) $task['id']]
    );
    check($audits >= 2, '任务创建与终止必须写审计');
});

test('迁移：运行中任务只登记终止请求，安全检查点停止', function (): void {
    $from = v280_backend('cancel-lock-from', (string) getenv('FAKE_S3_ENDPOINT'));
    $to = v280_backend('cancel-lock-to', (string) getenv('FAKE_S3_ENDPOINT'));
    $fixture = v280_archive($from, false);
    $task = StorageMigrationService::ensureTask('archive_file', (int) $fixture['file_id'], 'main', (int) $from['id'], (int) $to['id']);
    Db::update('storage_object_migrations', ['locked_until' => date('Y-m-d H:i:s', time() + 300)], 'id = ?', [(int) $task['id']]);
    $cancel = StorageMigrationService::cancelTasks(['id' => (int) $task['id']], true);
    check($cancel['pending'] === 1 && $cancel['cancelled'] === 0, '锁定任务只能登记终止请求');
    $row = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ?', [(int) $task['id']]);
    check($row['cancel_requested_at'] !== null, '必须记录终止请求时间');
    check((string) $row['status'] === 'pending', '锁定任务不得被外部直接改写状态');
    Db::update('storage_object_migrations', ['locked_until' => null], 'id = ?', [(int) $task['id']]);
    $result = StorageMigrationService::processResource('archive_file', (int) $fixture['file_id'], (int) $from['id'], (int) $to['id'], ['batch_id' => 'cancel-lock-test']);
    check(!$result['ok'] && $result['status'] === 'cancelled', '安全检查点必须停止任务');
    check((int) Db::value('SELECT storage_backend_id FROM archive_files WHERE id = ?', [(int) $fixture['file_id']]) === (int) $from['id'], '终止后不得提交归属');
});

test('迁移：已提交归属的任务不得被终止回滚，必须继续清理或人工处理', function (): void {
    $from = v280_backend('cancel-committed-from', (string) getenv('FAKE_S3_ENDPOINT'));
    $to = v280_backend('cancel-committed-to', (string) getenv('FAKE_S3_ENDPOINT'));
    $fixture = v280_archive($from, false);
    $result = StorageMigrationService::processResource('archive_file', (int) $fixture['file_id'], (int) $from['id'], (int) $to['id'], ['batch_id' => 'cancel-committed']);
    check($result['ok'], '前置迁移必须成功');
    $task = v280_task('archive_file', (int) $fixture['file_id'], 'main', (int) $from['id'], (int) $to['id']);
    check($task !== null && (string) $task['status'] === 'completed', '前置任务应完成');
    $cancel = StorageMigrationService::cancelTasks(['id' => (int) $task['id']], true);
    check($cancel['requested'] === 0 && $cancel['blocked'] >= 1, '已提交任务必须计为 blocked');
    $row = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ?', [(int) $task['id']]);
    check((string) $row['status'] === 'completed' && $row['cancel_requested_at'] === null, '已提交任务状态不得被终止篡改');
});

test('v2.8 夹具清理：不把测试媒体留给备份恢复校验', function (): void {
    $archives = Db::fetchAll("SELECT id FROM archives WHERE title LIKE 'v280-archive-%'");
    foreach ($archives as $archive) {
        Db::query('DELETE FROM archive_files WHERE archive_id = ?', [(int) $archive['id']]);
        Db::query('DELETE FROM archives WHERE id = ?', [(int) $archive['id']]);
    }
    Db::query("DELETE FROM media WHERE disk_path LIKE 'v280/%'");
    $backends = Db::fetchAll("SELECT id FROM storage_backends WHERE name LIKE 'v280-%'");
    foreach ($backends as $backend) {
        $id = (int) $backend['id'];
        Db::query('DELETE FROM storage_object_migrations WHERE source_backend_id = ? OR target_backend_id = ?', [$id, $id]);
        Db::query('DELETE FROM storage_probe_objects WHERE backend_id = ?', [$id]);
        Db::query('DELETE FROM storage_reservations WHERE backend_id = ?', [$id]);
        Db::query('DELETE FROM storage_backends WHERE id = ?', [$id]);
    }
    Db::query("DELETE FROM families WHERE name LIKE 'v280-family-%'");
    $dir = Storage::uploadsPath() . '/v280';
    if (is_dir($dir)) {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
    check(Db::value("SELECT COUNT(*) FROM media WHERE disk_path LIKE 'v280/%'") === 0, '测试媒体必须清理');
    check(Db::value("SELECT COUNT(*) FROM storage_backends WHERE name LIKE 'v280-%'") === 0, '测试后端必须清理');
});
