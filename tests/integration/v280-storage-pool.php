<?php
declare(strict_types=1);

/**
 * v2.8 存储池（多后端扩容）测试。
 *
 * 覆盖：后端密钥加密与安全输出、fill-first 选路、容量过滤、draining 排除、
 * 池满拒绝上传且不留下元数据、上传/删除记录并释放 backend_id。
 */

use App\Core\Db;
use App\Core\ObjectStorage;
use App\Core\SecretBox;
use App\Services\ArchiveDeletionService;
use App\Services\ArchiveStorageService;
use App\Services\StorageBackendService;
use App\Services\StorageRouter;

$poolFamilyId = (int) Db::value('SELECT id FROM families ORDER BY id ASC LIMIT 1');
$poolOwnerId = (int) Db::value('SELECT owner_user_id FROM families WHERE id = ? LIMIT 1', [$poolFamilyId]);
$poolOwner = Db::fetch('SELECT * FROM users WHERE id = ? LIMIT 1', [$poolOwnerId]);
check($poolOwner !== null, '存储池测试前置：家族所有者不存在');
// 自建 active 档案，不依赖前面用例是否保留了固定 id=1。
$poolArchiveId = Db::insert('archives', [
    'family_id' => $poolFamilyId,
    'title' => 'v280-pool-' . bin2hex(random_bytes(4)),
    'created_by' => $poolOwnerId,
    'status' => 'active',
]);
check((int) Db::value('SELECT COUNT(*) FROM archives WHERE id = ? AND status = ?', [$poolArchiveId, 'active']) === 1, '存储池测试前置：档案不可用');

/** @return array<string,mixed> */
$makeBackend = static function (string $suffix, int $capacity, int $priority): array {
    $id = StorageBackendService::save([
        'name' => 'test-pool-' . $suffix . '-' . bin2hex(random_bytes(4)),
        'provider' => 'minio',
        'endpoint' => (string) getenv('FAKE_S3_ENDPOINT'),
        'bucket' => 'test-bucket',
        'region' => 'ap-guangzhou',
        'object_prefix' => 'media',
        'addressing_style' => 'auto',
        'access_key' => 'AKIDTEST' . bin2hex(random_bytes(8)),
        'secret_key' => bin2hex(random_bytes(16)),
        'capacity_bytes' => $capacity,
        'priority' => $priority,
        'status' => 'active',
    ]);
    $row = StorageBackendService::find($id);
    check($row !== null, '存储后端创建失败');
    return $row;
};

$cleanupBackends = static function (array $ids): void {
    foreach ($ids as $id) {
        Db::query('DELETE FROM storage_backends WHERE id = ?', [(int) $id]);
    }
};

test('存储后端密钥加密且列表不泄漏', static function () use ($makeBackend): void {
    $row = $makeBackend('secret', 1000, 10);
    $id = (int) $row['id'];
    try {
        $raw = Db::fetch('SELECT access_key_encrypted, secret_key_encrypted FROM storage_backends WHERE id = ? LIMIT 1', [$id]);
        check(str_starts_with((string) $raw['access_key_encrypted'], SecretBox::PREFIX), 'AccessKey 未加密落库');
        check(str_starts_with((string) $raw['secret_key_encrypted'], SecretBox::PREFIX), 'SecretKey 未加密落库');
        check(!str_contains((string) $raw['access_key_encrypted'], (string) $row['access_key']), '密文包含明文 AccessKey');

        $safe = null;
        foreach (StorageBackendService::listSafe() as $item) {
            if ((int) $item['id'] === $id) {
                $safe = $item;
                break;
            }
        }
        check($safe !== null, '列表缺少新建后端');
        check(!array_key_exists('access_key_encrypted', $safe) && !array_key_exists('secret_key_encrypted', $safe), '列表输出包含密钥列');
        check(($safe['has_credentials'] ?? false) === true, '列表未标记已配置凭据');
        check(($safe['used_bytes'] ?? -1) === 0, '新后端已用容量应为 0');

        $again = StorageBackendService::save(['name' => $row['name'], 'provider' => 'minio', 'endpoint' => (string) getenv('FAKE_S3_ENDPOINT'), 'bucket' => 'test-bucket', 'region' => 'ap-guangzhou', 'object_prefix' => 'media', 'addressing_style' => 'auto', 'capacity_bytes' => 1000, 'priority' => 10, 'status' => 'active'], $id);
        check($again === $id, '更新返回了错误的后端 ID');
        $chain = StorageBackendService::find($id);
        check($chain !== null && $chain['access_key'] === $row['access_key'], '留空密钥更新后原密钥丢失');
    } finally {
        Db::query('DELETE FROM storage_backends WHERE id = ?', [$id]);
    }
});

test('fill-first 选路与容量过滤', static function () use ($makeBackend, $cleanupBackends, $poolArchiveId): void {
    $a = $makeBackend('a', 1000, 10);
    $b = $makeBackend('b', 1000, 20);
    $ids = [(int) $a['id'], (int) $b['id']];
    $storageKey = 'pool-test-' . bin2hex(random_bytes(6));
    try {
        $order = array_map(static fn (array $row): int => (int) $row['id'], StorageRouter::candidates(400));
        check($order === [$ids[0], $ids[1]], 'fill-first 顺序应按 priority 排列');

        Db::insert('archive_files', [
            'archive_id' => $poolArchiveId,
            'storage_key' => $storageKey,
            'original_filename' => 'used.bin',
            'mime_type' => 'application/octet-stream',
            'file_size' => 700,
            'sha256' => hash('sha256', 'used'),
            'file_role' => 'original',
            'processing_status' => 'ready',
            'storage_backend_id' => $ids[0],
        ]);
        $order = array_map(static fn (array $row): int => (int) $row['id'], StorageRouter::candidates(400));
        check($order === [$ids[1]], '容量不足的后端不应继续被选中');
        $order = array_map(static fn (array $row): int => (int) $row['id'], StorageRouter::candidates(300));
        check($order[0] === $ids[0], '未写满的 fill-first 后端应优先');

        StorageBackendService::setStatus($ids[0], 'draining', null);
        $order = array_map(static fn (array $row): int => (int) $row['id'], StorageRouter::candidates(1));
        check(!in_array($ids[0], $order, true), 'draining 后端不应接收新写入');
    } finally {
        Db::query('DELETE FROM archive_files WHERE storage_key = ?', [$storageKey]);
        $cleanupBackends($ids);
    }
});

test('池容量不足时拒绝上传且不留下元数据', static function () use ($makeBackend, $cleanupBackends, $poolOwner, $poolArchiveId): void {
    $a = $makeBackend('full-a', 10, 10);
    $b = $makeBackend('full-b', 10, 20);
    $ids = [(int) $a['id'], (int) $b['id']];
    $content = "%PDF-1.4\n% pool full probe\n" . str_repeat('x', 1600);
    $tmp = tempnam(sys_get_temp_dir(), 'yxt280');
    file_put_contents($tmp, $content);
    $name = 'pool-full-' . bin2hex(random_bytes(6)) . '.pdf';
    try {
        $error = null;
        $code = 0;
        try {
            ArchiveStorageService::storeFromPath($poolOwner, $poolArchiveId, $tmp, $name, 'test:280:full:' . bin2hex(random_bytes(4)), strlen($content));
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $code = $e instanceof \App\Core\HttpException ? $e->getStatusCode() : 0;
        }
        check($code === 413 || ($error !== null && str_contains($error, '存储池容量不足')), '池满时未拒绝上传：' . (string) $error);
        check((int) Db::value('SELECT COUNT(*) FROM archive_files WHERE original_filename = ?', [$name]) === 0, '池满失败后仍写入了元数据');
    } finally {
        @unlink($tmp);
        $cleanupBackends($ids);
    }
});

test('上传与删除记录 storage_backend_id 并释放容量', static function () use ($makeBackend, $cleanupBackends, $poolOwner, $poolArchiveId): void {
    $backend = $makeBackend('lifecycle', 100000, 5);
    $id = (int) $backend['id'];
    $content = "%PDF-1.4\n% storage pool lifecycle\n" . bin2hex(random_bytes(32));
    $tmp = tempnam(sys_get_temp_dir(), 'yxt280');
    file_put_contents($tmp, $content);
    try {
        $file = ArchiveStorageService::storeFromPath($poolOwner, $poolArchiveId, $tmp, 'pool-lifecycle.pdf', 'test:280:life:' . bin2hex(random_bytes(4)), strlen($content));
        check((int) ($file['storage_backend_id'] ?? 0) === $id, '上传未记录 storage_backend_id');
        check((int) Db::value('SELECT storage_backend_id FROM archive_files WHERE id = ?', [(int) $file['id']]) === $id, '数据库未保存 storage_backend_id');
        $used = StorageBackendService::usedBytes($id);
        check($used >= strlen($content), '后端已用容量未统计新文件');

        $result = ArchiveDeletionService::purgeArchiveFile((int) $file['id'], (string) $file['disk_path'], $file['original_storage_key'] ?? null, 'test');
        check((string) $result['status'] === 'completed', '删除未完成：' . json_encode($result));
        check((int) Db::value('SELECT COUNT(*) FROM archive_files WHERE id = ?', [(int) $file['id']]) === 0, '删除后元数据仍存在');
        check(StorageBackendService::usedBytes($id) < $used, '删除后后端已用容量未释放');
    } finally {
        @unlink($tmp);
        $cleanupBackends([$id]);
    }
});

test('后端容量预留计入 held，防止并发超卖', static function () use ($makeBackend, $cleanupBackends): void {
    $backend = $makeBackend('reserve', 1000, 1);
    $id = (int) $backend['id'];
    $now = date('Y-m-d H:i:s');
    $expires = date('Y-m-d H:i:s', time() + 600);
    $insert = static function (string $key, int $bytes) use ($now, $expires): void {
        Db::insert('storage_reservations', [
            'reservation_key' => $key,
            'owner_type' => 'family',
            'owner_id' => 18,
            'resource_scope' => 'archive',
            'bytes' => $bytes,
            'status' => 'held',
            'expires_at' => $expires,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    };
    $k1 = 'test:280:res:' . bin2hex(random_bytes(4));
    $k2 = 'test:280:res:' . bin2hex(random_bytes(4));
    try {
        $insert($k1, 600);
        $picked = StorageRouter::reserve($k1, 600);
        check($picked !== null && (int) $picked['id'] === $id, '首个预留未选中后端');

        $insert($k2, 600);
        check(StorageRouter::reserve($k2, 600) === null, 'held 预留未计入后端容量，存在超卖');

        StorageRouter::releaseBackend($k1);
        check(StorageRouter::reserve($k2, 600) !== null, '释放预留后仍无法使用剩余容量');
    } finally {
        Db::query("DELETE FROM storage_reservations WHERE reservation_key IN (?,?)", [$k1, $k2]);
        $cleanupBackends([$id]);
    }
});

test('后端缺失时删除 fail-closed，不回退旧配置', static function () use ($poolOwner, $poolArchiveId): void {
    $content = "%PDF-1.4\n% orphan backend probe\n" . bin2hex(random_bytes(24));
    $tmp = tempnam(sys_get_temp_dir(), 'yxt280');
    file_put_contents($tmp, $content);
    $file = ArchiveStorageService::storeFromPath($poolOwner, $poolArchiveId, $tmp, 'orphan-backend.pdf', 'test:280:orphan:' . bin2hex(random_bytes(4)), strlen($content));
    $id = (int) $file['id'];
    $abs = \App\Core\Storage::absolute((string) $file['disk_path']);
    try {
        Db::update('archive_files', ['storage_backend_id' => 999999999], 'id = ?', [$id]);
        $result = ArchiveDeletionService::purgeArchiveFile($id, (string) $file['disk_path'], $file['original_storage_key'] ?? null, 'test');
        check((string) $result['status'] === 'failed' && (string) $result['error_code'] === 'E_BACKEND_MISSING', '后端缺失未 fail-closed：' . json_encode($result));
        check((int) Db::value('SELECT COUNT(*) FROM archive_files WHERE id = ?', [$id]) === 1, 'fail-closed 后元数据被误删');
        check($abs !== null && is_file($abs), 'fail-closed 后本地文件被误删');
    } finally {
        Db::query('DELETE FROM archive_files WHERE id = ?', [$id]);
        Db::query("DELETE FROM archive_deletion_tasks WHERE resource_type = 'archive_file' AND resource_id = ?", [$id]);
        if ($abs !== null) {
            @unlink($abs);
        }
        @unlink($tmp);
    }
});

test('pending 同步重试跳过缺失后端且不改状态', static function () use ($poolOwner, $poolArchiveId): void {
    $content = "%PDF-1.4\n% pending retry probe\n" . bin2hex(random_bytes(24));
    $tmp = tempnam(sys_get_temp_dir(), 'yxt280');
    file_put_contents($tmp, $content);
    $file = ArchiveStorageService::storeFromPath($poolOwner, $poolArchiveId, $tmp, 'pending-retry.pdf', 'test:280:pending:' . bin2hex(random_bytes(4)), strlen($content));
    $id = (int) $file['id'];
    try {
        Db::update('archive_files', [
            'storage_driver' => 'local',
            'remote_sync_status' => 'pending',
            'storage_backend_id' => 999999999,
        ], 'id = ?', [$id]);
        $stats = \App\Services\StorageSyncService::retryPending(50);
        check($stats['scanned'] >= 1, 'driver=local 的 pending 文件未被扫描');
        check($stats['skipped'] >= 1, '缺失后端未被跳过');
        $row = Db::fetch('SELECT remote_sync_status, storage_backend_id FROM archive_files WHERE id = ?', [$id]);
        check((string) $row['remote_sync_status'] === 'pending', '重试失败后状态被错误改写');
        check((int) $row['storage_backend_id'] === 999999999, '重试失败后后端归属被错误改写');
    } finally {
        Db::query('DELETE FROM archive_files WHERE id = ?', [$id]);
        Db::query('DELETE FROM storage_reservations WHERE reservation_key = ?', ['sync:' . $id]);
        @unlink($tmp);
    }
});

test('CDN 域名仅用于公开资源，私有预签名必须直达源站', static function () use ($makeBackend, $cleanupBackends): void {
    $backend = $makeBackend('cdn', 1000000, 60);
    try {
        StorageBackendService::save([
            'id' => (int) $backend['id'],
            'name' => (string) $backend['name'],
            'provider' => 'cos',
            'endpoint' => 'https://cos.ap-guangzhou.myqcloud.com',
            'bucket' => 'test-bucket-1250000000',
            'region' => 'ap-guangzhou',
            'object_prefix' => 'media',
            'addressing_style' => 'auto',
            'public_cdn_base' => 'https://cdn.example.com',
            'capacity_bytes' => 1000000,
            'priority' => 60,
            'status' => 'active',
        ], (int) $backend['id']);
        $row = StorageBackendService::find((int) $backend['id']);
        check($row !== null && (string) $row['public_cdn_base'] === 'https://cdn.example.com', 'CDN 域名未保存');
        $url = ObjectStorage::presignedGetUrl('2026/12/a.jpg', 300, null, null, $row);
        check(!str_contains($url, 'cdn.example.com'), '私有档案预签名不得经过 CDN：' . $url);
        check(str_contains($url, 'cos.ap-guangzhou.myqcloud.com'), '私有预签名必须直达源站：' . $url);
        check(str_contains($url, 'X-Amz-Signature='), '预签名缺少签名');
    } finally {
        $cleanupBackends([(int) $backend['id']]);
    }
});

test('阿里云 OSS 未验证签名时明确拒绝', static function () use ($cleanupBackends): void {
    $id = StorageBackendService::save([
        'name' => 'test-oss-' . bin2hex(random_bytes(4)),
        'provider' => 'oss',
        'endpoint' => 'https://oss-cn-hangzhou.aliyuncs.com',
        'bucket' => 'test-oss-bucket',
        'region' => 'cn-hangzhou',
        'object_prefix' => 'media',
        'addressing_style' => 'auto',
        'access_key' => 'OSSTEST' . bin2hex(random_bytes(8)),
        'secret_key' => bin2hex(random_bytes(16)),
        'capacity_bytes' => null,
        'priority' => 70,
        'status' => 'active',
    ]);
    try {
        $row = StorageBackendService::find($id);
        $blocked = false;
        try {
            ObjectStorage::headObject('media/probe.txt', $row);
        } catch (RuntimeException $e) {
            $blocked = str_contains($e->getMessage(), 'E_PROVIDER_SIGNER_UNSUPPORTED');
        }
        check($blocked, 'OSS 未验证签名未被拒绝');
    } finally {
        $cleanupBackends([$id]);
    }
});
