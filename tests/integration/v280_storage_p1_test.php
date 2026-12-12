<?php
declare(strict_types=1);

/**
 * v2.8 存储 P1 回归：人工核验处置、resume 清理真实性、提交后终止竞态、
 * 全后端失败回滚、媒体同步失败归属，以及 CLI 破坏性操作安全门。
 */

use App\Core\Db;
use App\Core\HttpException;
use App\Core\ObjectStorage;
use App\Core\Storage;
use App\Services\ArchiveStorageService;
use App\Services\StorageBackendService;
use App\Services\StorageMigrationService;

$s3Endpoint = (string) (getenv('FAKE_S3_ENDPOINT') ?: '');
if ($s3Endpoint === '') {
    test('v2.8 P1 测试需要 FAKE_S3_ENDPOINT', function (): void {
        check(false, '未设置 FAKE_S3_ENDPOINT，无法验证对象存储链路');
    });
    return;
}

/** 创建一条处于 manual_review_required 的原始副本任务。 */
function v280_p1_manual_review_task(string $s3Endpoint, string $label): array
{
    $source = v280_backend($label . '-src', $s3Endpoint);
    $target = v280_backend($label . '-dst', $s3Endpoint);
    $archive = v280_archive($source, true, true);
    $originalKey = (string) $archive['original'];
    $abs = Storage::absolute($originalKey);
    if ($abs !== null) {
        @unlink($abs);
    }
    ObjectStorage::deleteObjectResult($originalKey, $source);
    $result = StorageMigrationService::processResource(
        'archive_file',
        $archive['file_id'],
        (int) $source['id'],
        (int) $target['id'],
        []
    );
    $task = v280_task('archive_file', $archive['file_id'], 'original', (int) $source['id'], (int) $target['id']);
    check(!$result['ok'], '前置：原始副本缺失应导致迁移失败');
    check($task !== null && (string) $task['status'] === 'manual_review_required', '前置：任务应进入人工核验');
    return [$source, $target, $archive, $task];
}

test('人工核验：requeue 回到 pending 并清理错误/锁/终止请求', function () use ($s3Endpoint): void {
    [, , , $task] = v280_p1_manual_review_task($s3Endpoint, 'p1-requeue');
    Db::update('storage_object_migrations', [
        'locked_until' => date('Y-m-d H:i:s', time() + 600),
        'cancel_requested_at' => date('Y-m-d H:i:s'),
    ], 'id = ?', [(int) $task['id']]);

    $result = StorageMigrationService::resolveManualReview((int) $task['id'], 'requeue', 1);
    check($result['ok'], 'requeue 应成功：' . (string) ($result['error'] ?? ''));
    $row = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ?', [(int) $task['id']]);
    check((string) $row['status'] === 'pending', 'requeue 后状态应为 pending');
    check($row['error_code'] === null && $row['locked_until'] === null && $row['cancel_requested_at'] === null, 'requeue 应清空错误、锁和终止请求');
});

test('人工核验：skip 保留源归属并标记 skipped', function () use ($s3Endpoint): void {
    [$source, , $archive, $task] = v280_p1_manual_review_task($s3Endpoint, 'p1-skip');
    $result = StorageMigrationService::resolveManualReview((int) $task['id'], 'skip', 1);
    check($result['ok'], 'skip 应成功：' . (string) ($result['error'] ?? ''));
    $row = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ?', [(int) $task['id']]);
    check((string) $row['status'] === 'skipped', 'skip 后状态应为 skipped');
    $file = Db::fetch('SELECT * FROM archive_files WHERE id = ?', [(int) $archive['file_id']]);
    check((int) $file['storage_backend_id'] === (int) $source['id'], 'skip 不得改变数据库归属');
    check(ObjectStorage::headObject((string) $archive['main'], $source)['status'] === 'exists', 'skip 不得删除源对象');
});

test('人工核验：归属已提交时拒绝 skip', function () use ($s3Endpoint): void {
    $source = v280_backend('p1-skip-guard-src', $s3Endpoint);
    $target = v280_backend('p1-skip-guard-dst', $s3Endpoint);
    $other = v280_backend('p1-skip-guard-other', $s3Endpoint);
    $media = v280_media($source);
    $task = StorageMigrationService::ensureTask('media', (int) $media['id'], 'main', (int) $source['id'], (int) $target['id']);
    Db::update('storage_object_migrations', ['status' => 'manual_review_required'], 'id = ?', [(int) $task['id']]);
    Db::update('media', ['storage_backend_id' => (int) $other['id']], 'id = ?', [(int) $media['id']]);

    $result = StorageMigrationService::resolveManualReview((int) $task['id'], 'skip', 1);
    check(!$result['ok'], '归属已变化时 skip 必须被拒绝');
    check($result['error'] === 'E_OWNERSHIP_COMMITTED', '应返回 E_OWNERSHIP_COMMITTED');
    $row = Db::fetch('SELECT status FROM storage_object_migrations WHERE id = ?', [(int) $task['id']]);
    check((string) $row['status'] === 'manual_review_required', '拒绝 skip 后状态不得改变');
});

test('resume：source_cleanup_pending 必须继续清理而不是假报 completed', function () use ($s3Endpoint): void {
    $source = v280_backend('p1-resume-src', $s3Endpoint);
    $target = v280_backend('p1-resume-dst', $s3Endpoint);
    $media = v280_media($source);
    $first = StorageMigrationService::processResource('media', (int) $media['id'], (int) $source['id'], (int) $target['id'], []);
    check($first['ok'], '前置迁移应成功');
    $task = v280_task('media', (int) $media['id'], 'main', (int) $source['id'], (int) $target['id']);
    Db::update('storage_object_migrations', [
        'status' => 'source_cleanup_pending',
        'source_cleanup_status' => 'pending',
    ], 'id = ?', [(int) $task['id']]);

    $resume = StorageMigrationService::processResource('media', (int) $media['id'], (int) $source['id'], (int) $target['id'], []);
    check($resume['ok'], 'resume 清理应成功：' . json_encode($resume, JSON_UNESCAPED_UNICODE));
    $after = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ?', [(int) $task['id']]);
    check((string) $after['status'] === 'completed', 'resume 后任务应 completed，实际：' . $after['status']);
    check((string) $after['source_cleanup_status'] === 'deleted', 'resume 后应记录源已删除');
    check(ObjectStorage::headObject((string) $media['key'], $source)['status'] === 'missing', 'resume 必须真正删除源对象');
    check(ObjectStorage::verifyObject((string) $media['key'], $target)['status'] === 'verified', '目标对象必须保留');
});

test('取消竞态：已提交归属的任务收到终止请求仍必须完成清理', function () use ($s3Endpoint): void {
    $source = v280_backend('p1-race-src', $s3Endpoint);
    $target = v280_backend('p1-race-dst', $s3Endpoint);
    $media = v280_media($source);
    $first = StorageMigrationService::processResource('media', (int) $media['id'], (int) $source['id'], (int) $target['id'], []);
    check($first['ok'], '前置迁移应成功');
    $task = v280_task('media', (int) $media['id'], 'main', (int) $source['id'], (int) $target['id']);
    Db::update('storage_object_migrations', [
        'status' => 'metadata_committed',
        'source_cleanup_status' => 'pending',
        'cancel_requested_at' => date('Y-m-d H:i:s'),
    ], 'id = ?', [(int) $task['id']]);

    $resume = StorageMigrationService::processResource('media', (int) $media['id'], (int) $source['id'], (int) $target['id'], []);
    check($resume['ok'], '已提交任务不得被终止请求阻断清理：' . json_encode($resume, JSON_UNESCAPED_UNICODE));
    $after = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ?', [(int) $task['id']]);
    check((string) $after['status'] === 'completed', '清理完成后任务应 completed');
    check(ObjectStorage::headObject((string) $media['key'], $source)['status'] === 'missing', '源对象必须被清理，不能因终止请求泄漏');
});

test('上传：所有后端写入失败必须 413 并回滚，不留下成功档案行', function () use ($s3Endpoint): void {
    v280_backend('p1-fail-pool', $s3Endpoint);
    $suffix = bin2hex(random_bytes(4));
    $owner = make_family_user('p1-fail');
    $familyId = \App\Services\FamilyService::create(
        $owner,
        'p1-fail-' . $suffix,
        'p1-fail-' . $suffix
    );
    $archiveId = Db::insert('archives', [
        'family_id' => $familyId,
        'title' => 'p1-fail-archive-' . $suffix,
        'created_by' => (int) $owner['id'],
    ]);
    $content = '%PDF-1.4' . bin2hex(random_bytes(64));
    $tmp = tempnam(sys_get_temp_dir(), 'yxt-p1-fail');
    file_put_contents($tmp, $content);
    $before = (int) Db::value('SELECT COUNT(*) FROM archive_files WHERE archive_id = ?', [$archiveId]);
    $code = 0;
    $fault = new class {
        public function __destruct()
        {
            v280_flag('__fail_put_all__', false);
        }
    };
    v280_flag('__fail_put_all__', true);
    try {
        ArchiveStorageService::storeFromPath($owner, $archiveId, $tmp, 'p1-fail.pdf', 'test:p1:fail:' . $suffix, strlen($content));
    } catch (HttpException $e) {
        $code = $e->getStatusCode();
    } finally {
        unset($fault);
        @unlink($tmp);
    }
    check($code === 413, '全部后端失败应返回 413，实际：' . $code);
    $after = (int) Db::value('SELECT COUNT(*) FROM archive_files WHERE archive_id = ?', [$archiveId]);
    check($after === $before, '失败上传不得留下 archive_files 记录');
});

test('媒体同步：失败结果不得把文件记到未写入的后端', function () use ($s3Endpoint): void {
    $backend = v280_backend('p1-media-null', $s3Endpoint);
    [$key, $abs] = v280_local_file('p1-media-' . bin2hex(random_bytes(4)) . '.bin', random_bytes(48));
    // 故障注入在 __destruct 恢复，避免断言失败时把全局 500 泄漏给后续用例。
    $fault = new class {
        public function __destruct()
        {
            v280_flag('__fail_put_all__', false);
        }
    };
    v280_flag('__fail_put_all__', true);
    try {
        $sync = Storage::syncMediaResult($key, 'application/octet-stream', $backend);
    } finally {
        unset($fault);
        @unlink($abs);
    }
    check((string) $sync['remote_sync_status'] === 'pending', '同步失败应返回 pending');
    check($sync['backend_id'] === null, '同步失败时 backend_id 必须为 null');
});

test('CLI 安全门：破坏性操作缺少确认必须非零退出', function (): void {
    $bin = escapeshellarg(BASE_PATH . '/bin/storage-migrate-backends.php');
    $php = escapeshellarg(PHP_BINARY);
    $cases = [
        '--from=1 --to=2 --apply --delete-source',
        '--cancel --apply',
        '--resolve-manual-review=requeue --task=1 --apply',
        '--resolve-manual-review=bad --task=1 --confirm-manual-review --apply',
    ];
    foreach ($cases as $args) {
        $output = [];
        $code = 0;
        exec($php . ' ' . $bin . ' ' . $args . ' 2>&1', $output, $code);
        check($code === 2, '安全门应以 2 退出：' . $args . '，实际：' . $code . ' ' . implode(' | ', $output));
    }
});
