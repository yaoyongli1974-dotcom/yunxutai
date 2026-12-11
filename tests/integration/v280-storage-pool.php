<?php
declare(strict_types=1);

/**
 * v2.8 存储池（多后端扩容）测试。
 *
 * 覆盖：后端密钥加密与安全输出、fill-first 选路、容量过滤、draining 排除、
 * 池满拒绝上传且不留下元数据、上传/删除记录并释放 backend_id。
 */

use App\Core\Db;
use App\Core\SecretBox;
use App\Services\ArchiveDeletionService;
use App\Services\ArchiveStorageService;
use App\Services\StorageBackendService;
use App\Services\StorageRouter;

$poolFamilyId = 18;
$poolArchiveId = 1;
$poolOwnerId = (int) Db::value('SELECT owner_user_id FROM families WHERE id = ? LIMIT 1', [$poolFamilyId]);
$poolOwner = Db::fetch('SELECT * FROM users WHERE id = ? LIMIT 1', [$poolOwnerId]);
check($poolOwner !== null, '存储池测试前置：家族所有者不存在');
check((int) Db::value('SELECT COUNT(*) FROM archives WHERE id = ? AND status = ?', [$poolArchiveId, 'active']) === 1, '存储池测试前置：档案不可用');

/** @return array<string,mixed> */
$makeBackend = static function (string $suffix, int $capacity, int $priority): array {
    $id = StorageBackendService::save([
        'name' => 'test-pool-' . $suffix . '-' . bin2hex(random_bytes(4)),
        'provider' => 'cos',
        'endpoint' => 'https://cos.ap-guangzhou.myqcloud.com',
        'bucket' => 'test-bucket-1250000000',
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

        $again = StorageBackendService::save(['name' => $row['name'], 'provider' => 'cos', 'endpoint' => 'https://cos.ap-guangzhou.myqcloud.com', 'bucket' => 'test-bucket-1250000000', 'region' => 'ap-guangzhou', 'object_prefix' => 'media', 'addressing_style' => 'auto', 'capacity_bytes' => 1000, 'priority' => 10, 'status' => 'active'], $id);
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
        try {
            ArchiveStorageService::storeFromPath($poolOwner, $poolArchiveId, $tmp, $name, 'test:280:full:' . bin2hex(random_bytes(4)), strlen($content));
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
        check($error !== null && str_contains($error, 'E_STORAGE_POOL_FULL'), '池满时未拒绝上传：' . (string) $error);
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
