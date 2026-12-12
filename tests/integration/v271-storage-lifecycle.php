<?php
declare(strict_types=1);

/**
 * v2.7.1 / YXT-271/272/273/274/275 核心闭环负向与一致性测试。
 *
 * 覆盖：统一上传（本地模式）元数据与校验、删除幂等与容量释放一次、
 * 容量预留并发不超额、凭据密文落库、容量报告 Run/SHA/时效绑定负向用例。
 */

use App\Core\Db;
use App\Core\Settings;
use App\Core\SecretBox;
use App\Core\ObjectStorage;
use App\Core\Storage;
use App\Release\EvidenceReport;
use App\Release\ReleaseIdentity;
use App\Services\ArchiveDeletionService;
use App\Services\ArchiveService;
use App\Services\ArchiveStorageService;
use App\Services\EntitlementService;
use App\Services\ResourceOwnershipService;
use App\Services\StorageQuotaService;

$headSha = (string) exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse HEAD');
$familyId = (int) Db::value('SELECT id FROM families ORDER BY id ASC LIMIT 1');
$ownerId = (int) Db::value('SELECT owner_user_id FROM families WHERE id = ? LIMIT 1', [$familyId]);
$owner = Db::fetch('SELECT * FROM users WHERE id = ? LIMIT 1', [$ownerId]);
check($owner !== null, '测试前置：家族所有者不存在');
// 不假设固定档案 id：前面的用例可能删除 id=1，这里自建一个 active 档案，避免顶层 check 中止整套件。
$archiveId = Db::insert('archives', [
    'family_id' => $familyId,
    'title' => 'v271-lifecycle-' . bin2hex(random_bytes(4)),
    'created_by' => $ownerId,
    'status' => 'active',
]);
check((int) Db::value('SELECT COUNT(*) FROM archives WHERE id = ? AND status = ?', [$archiveId, 'active']) === 1, '测试前置：档案不可用');

// 1. 统一上传：本地模式元数据、SHA-256、容量预留提交、files() 可见
test('统一上传与删除生命周期一致', static function () use ($owner, $archiveId): void {
$content = "%PDF-1.4\n% yunxutai v271 storage test\n" . bin2hex(random_bytes(64));
$tmp = tempnam(sys_get_temp_dir(), 'yxt271');
file_put_contents($tmp, $content);
$key = 'test:271:' . bin2hex(random_bytes(8));
$file = null;
try {
    $file = ArchiveStorageService::storeFromPath($owner, $archiveId, $tmp, 'v271-test.pdf', $key, strlen($content));
    check((int) $file['file_size'] === strlen($content) && strlen($content) > 0, '上传大小与实际内容不一致');
    check((string) $file['storage_driver'] === 'local', '本地模式应记录 storage_driver=local');
    check(hash_equals((string) $file['sha256'], hash('sha256', $content)), '上传 SHA-256 不一致');
    check((string) $file['deletion_status'] === 'active', '新上传文件应处于 active');
    $reservation = StorageQuotaService::reservation($key);
    check($reservation !== null && (string) $reservation['status'] === 'committed', '上传成功后容量预留未提交');
    check((int) $reservation['resource_id'] === (int) $file['id'], '容量预留未绑定最终资源');
    check(is_file(Storage::absolute((string) $file['disk_path'])), '上传后本地文件不存在');
    $listed = array_column(ArchiveService::files($archiveId), 'id');
    check(in_array((int) $file['id'], array_map('intval', $listed), true), 'files() 未返回新上传文件');
} finally {
    @unlink($tmp);
}

// 2. 删除：幂等、记录清理、容量只释放一次
if ($file !== null) {
    $before = (int) Db::value(
        'SELECT COALESCE(SUM(file_size),0) FROM archive_files WHERE archive_id = ?',
        [$archiveId]
    );
    $first = ArchiveDeletionService::purgeArchiveFile((int) $file['id'], (string) $file['disk_path'], $file['original_storage_key'] ?? null, 'test');
    check((string) $first['status'] === 'completed', '本地删除未完成：' . json_encode($first));
    check((int) Db::value('SELECT COUNT(*) FROM archive_files WHERE id = ?', [(int) $file['id']]) === 0, '删除后 archive_files 记录仍存在');
    $absAfter = Storage::absolute((string) $file['disk_path']);
    check($absAfter === null || !is_file($absAfter), '删除后本地文件仍存在');
    if (!empty($file['original_storage_key'])) {
        $absOriginal = Storage::absolute((string) $file['original_storage_key']);
        check($absOriginal === null || !is_file($absOriginal), '删除后原始副本仍存在');
    }
    $second = ArchiveDeletionService::purgeArchiveFile((int) $file['id'], (string) $file['disk_path'], null, 'test');
    check(in_array((string) $second['status'], ['already', 'completed'], true), '重复删除不幂等');
    $after = (int) Db::value(
        'SELECT COALESCE(SUM(file_size),0) FROM archive_files WHERE archive_id = ?',
        [$archiveId]
    );
    check($after === $before - (int) $file['file_size'], '删除后容量扣减不唯一或数值错误');
}
});

// 3. 路径穿越必须拒绝
test('删除路径穿越被拒绝', static function (): void {
$blocked = false;
try {
    ArchiveDeletionService::purgeArchiveFile(999999, '../../etc/passwd', null, 'test');
} catch (Throwable $e) {
    $blocked = true;
}
check($blocked, '删除路径包含 ../ 未被拒绝');
});

// 4. 凭据密文落库与解密
test('OSS Secret 密文落库与解密', static function (): void {
$secret = 'v271-secret-' . bin2hex(random_bytes(8));
$previous = Settings::get('storage.s3.secret_key');
Settings::set('storage.s3.secret_key', $secret);
$raw = (string) Db::value("SELECT value FROM platform_settings WHERE name = 'storage.s3.secret_key' LIMIT 1");
check($raw !== '' && !str_contains($raw, $secret), 'Secret 以明文落入数据库');
check(str_starts_with($raw, SecretBox::PREFIX), 'Secret 未使用版本化密文前缀');
check(Settings::get('storage.s3.secret_key') === $secret, 'Secret 解密结果不一致');
$bad = false;
try {
    SecretBox::decrypt(SecretBox::PREFIX . base64_encode(random_bytes(40)));
} catch (Throwable $e) {
    $bad = $e->getMessage() === 'E_SECRET_DECRYPT' || str_contains($e->getMessage(), 'E_SECRET_DECRYPT');
}
check($bad, '错误密文未以 E_SECRET_DECRYPT 拒绝');
if ($previous === null || $previous === '') {
    Db::query("DELETE FROM platform_settings WHERE name = 'storage.s3.secret_key'");
} else {
    Settings::set('storage.s3.secret_key', $previous);
}
});

// 5. 存储模式语义：object_primary 在读取/回收链路完成前必须拒绝
test('存储模式语义校验', static function (): void {
$modes = [];
foreach (['local', 'mirror', 'object_primary', 'bogus'] as $mode) {
    try {
        Storage::assertModeSupported($mode);
        $modes[$mode] = 'ok';
    } catch (Throwable $e) {
        $modes[$mode] = 'blocked';
    }
}
check($modes['local'] === 'ok' && $modes['mirror'] === 'ok', 'local/mirror 模式应被接受');
check($modes['object_primary'] === 'blocked' && $modes['bogus'] === 'blocked', '不完整模式未被拒绝');
});

// 6. 对象存储寻址：cos/oss 必须 virtual-hosted，minio 保持 path-style
test('COS/OSS 使用 virtual-hosted 寻址', static function (): void {
    $base = [
        'bucket' => 'yunxutai-cn-1257719815',
        'region' => 'ap-guangzhou',
        'access_key' => 'AKIDEXAMPLE',
        'secret_key' => 'SECRETEXAMPLE',
        'prefix' => 'media',
    ];
    $cases = [
        'https://cos.ap-guangzhou.myqcloud.com' => ['yunxutai-cn-1257719815.cos.ap-guangzhou.myqcloud.com', '/media/2026/12/a%20b.jpg'],
        'https://oss-cn-hangzhou.aliyuncs.com' => ['yunxutai-cn-1257719815.oss-cn-hangzhou.aliyuncs.com', '/media/2026/12/a%20b.jpg'],
        'https://minio.local:9000' => ['minio.local', '/yunxutai-cn-1257719815/media/2026/12/a%20b.jpg'],
        'https://yunxutai-cn-1257719815.cos.ap-guangzhou.myqcloud.com' => ['yunxutai-cn-1257719815.cos.ap-guangzhou.myqcloud.com', '/media/2026/12/a%20b.jpg'],
    ];
    foreach ($cases as $endpoint => [$host, $path]) {
        $url = ObjectStorage::presignedGetUrl('2026/12/a b.jpg', 300, $base + ['endpoint' => $endpoint], 1700000000);
        check(parse_url($url, PHP_URL_HOST) === $host, $endpoint . ' 的 host 不正确：' . parse_url($url, PHP_URL_HOST));
        check(parse_url($url, PHP_URL_PATH) === $path, $endpoint . ' 的 path 不正确：' . parse_url($url, PHP_URL_PATH));
        check(str_contains((string) parse_url($url, PHP_URL_QUERY), 'X-Amz-Signature='), '预签名缺少签名参数');
    }
    // 显式 path 覆盖：私有 MinIO 网关使用 IP/自定义域名时必须保留桶路径。
    $pathUrl = ObjectStorage::presignedGetUrl('2026/12/a b.jpg', 300, $base + [
        'endpoint' => 'https://minio.local:9000',
        'addressing_style' => 'path',
    ], 1700000000);
    check(parse_url($pathUrl, PHP_URL_PATH) === '/yunxutai-cn-1257719815/media/2026/12/a%20b.jpg', 'path 覆盖未生效');
});

// 6. 容量并发：4 个独立进程争抢 1000 字节，400 字节/次，成功数不得超过 2
test('容量预留并发不超额', static function (): void {
$concurrentOwner = 990271;
Db::query('DELETE FROM storage_reservations WHERE owner_type = ? AND owner_id = ?', ['user', $concurrentOwner]);
Db::query('DELETE FROM storage_quotas WHERE owner_type = ? AND owner_id = ?', ['user', $concurrentOwner]);
Db::insert('storage_quotas', [
    'owner_type' => 'user',
    'owner_id' => $concurrentOwner,
    'plan_slug' => 'free',
    'quota_bytes' => 1000,
    'used_bytes' => 0,
]);
$childCode = <<<'PHP'
define('BASE_PATH', getenv('BASE_PATH'));
require BASE_PATH . '/app/bootstrap.php';
use App\Services\StorageQuotaService;
try {
    $r = StorageQuotaService::reserve('user', (int) getenv('OWNER'), 400, getenv('KEY'), 'test', 300);
    echo json_encode(['status' => $r['status'], 'reused' => $r['reused'] ?? false]);
} catch (Throwable $e) {
    echo json_encode(['status' => 'blocked', 'error' => $e->getMessage()]);
}
PHP;
$procs = [];
// 继承父进程环境，让子进程按真实 .env/环境读取数据库凭据；
// 仅覆盖并发测试需要的变量，避免把空 DB_PASSWORD 当成凭据导致全部子进程连接失败。
$env = getenv();
unset($env['DB_PASSWORD']);
$env['APP_ENV'] = 'testing';
$env['BASE_PATH'] = BASE_PATH;
for ($i = 0; $i < 4; $i++) {
    $childEnv = $env + ['OWNER' => (string) $concurrentOwner, 'KEY' => 'test:concurrent:' . $i];
    $procs[$i] = proc_open([PHP_BINARY, '-r', $childCode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, $childEnv);
    $procPipes[$i] = $pipes;
}
$held = 0;
$blockedCount = 0;
foreach ($procs as $i => $proc) {
    $out = (string) stream_get_contents($procPipes[$i][1]);
    (string) stream_get_contents($procPipes[$i][2]);
    fclose($procPipes[$i][1]);
    fclose($procPipes[$i][2]);
    proc_close($proc);
    $decoded = json_decode($out, true);
    if (!is_array($decoded)) {
        continue;
    }
    if (($decoded['status'] ?? '') === 'held') {
        $held++;
    } else {
        $blockedCount++;
    }
}
check($held <= 2, '并发预留超出配额上限：成功 ' . $held . ' 次');
check($held >= 1, '并发预留全部失败，测试未形成有效竞争');
check($held + $blockedCount === 4, '并发子进程结果不完整');
$heldBytes = (int) Db::value(
    "SELECT COALESCE(SUM(bytes),0) FROM storage_reservations WHERE owner_type = 'user' AND owner_id = ? AND status = 'held'",
    [$concurrentOwner]
);
check($heldBytes <= 1000, '并发预留总字节超过配额：' . $heldBytes);
Db::query('DELETE FROM storage_reservations WHERE owner_type = ? AND owner_id = ?', ['user', $concurrentOwner]);
Db::query('DELETE FROM storage_quotas WHERE owner_type = ? AND owner_id = ?', ['user', $concurrentOwner]);
});

// 7. 容量报告负向：缺失 Run、过期、SHA 不符、状态非 PASS、故障证据缺失都必须 FAIL
test('容量报告 Run/SHA/时效绑定负向用例', static function () use ($headSha): void {
$context = [
    'target_version' => APP_VERSION,
    'expected_sha' => $headSha,
    'expected_run_id' => '48612829872',
    'now' => time(),
    'max_age_seconds' => 86400,
    'crash_injection_required' => true,
];
$roundIds = [EvidenceReport::newRoundId(), EvidenceReport::newRoundId()];
$validLoad = [
    'status' => 'PASS',
    'target_version' => APP_VERSION,
    'git_commit' => $headSha,
    'run_id' => '48612829872',
    'generated_at' => gmdate('c'),
    'tasks_per_round' => 1000,
    'workers_per_round' => 8,
    'requested_duration_seconds' => 1800,
    'actual_duration_seconds' => 1800,
    'all_invariants_ok' => true,
    'db_versions' => ['8.4'],
    'totals' => ['completed' => 1000],
    'rounds' => array_map(static fn(string $id): array => [
        'round' => 1, 'round_id' => $id, 'exit_code' => 0,
        'report' => ['round_id' => $id, 'task_events' => ['completed' => 1, 'failed' => 0]],
    ], $roundIds),
    'worker_crash_injection' => [
        'crash_injection' => 'PASS', 'process_exit_confirmed' => true, 'lease_recovered' => true,
        'reclaimed_by_other_worker' => true, 'terminal_state_verified' => true, 'identity_verified' => true,
        'pid_reuse_detected' => false,
        'evidence' => ['lease_recovery' => ['final_invariants' => ['status' => 'PASS']]],
    ],
];
check(ReleaseIdentity::validateLoadReport($validLoad, $context)['status'] === 'PASS', '合法容量报告被误拒');

$negatives = [
    'status 非 PASS' => array_replace($validLoad, ['status' => 'FAIL']),
    '缺少 run_id' => array_replace($validLoad, ['run_id' => '']),
    'run_id 不匹配' => array_replace($validLoad, ['run_id' => '999']),
    'generated_at 过期' => array_replace($validLoad, ['generated_at' => gmdate('c', time() - 172800)]),
    'SHA 不匹配' => array_replace($validLoad, ['git_commit' => str_repeat('a', 40)]),
    'SHA 非完整' => array_replace($validLoad, ['git_commit' => 'abc123']),
    '故障注入缺失' => array_replace($validLoad, ['worker_crash_injection' => ['crash_injection' => 'PASS']]),
];
foreach ($negatives as $name => $report) {
    $result = ReleaseIdentity::validateLoadReport($report, $context);
    check($result['status'] === 'FAIL', '容量报告负向用例未拒绝：' . $name);
}

});

// 8. 套餐权益与资源归属（YXT-279/280）
test('套餐权益与资源归属一致', static function (): void {
    $familyId = 18;
    $e = EntitlementService::forOwner('family', $familyId);
    check($e['quota_bytes'] > 0 && $e['used_bytes'] >= 0, '权益未返回有效容量口径');
    check($e['readable'] === true && $e['exportable'] === true, '降级/超额时必须保留查看与导出能力');
    check($e['max_file_bytes'] > 0, '未返回单文件上限');
    check($e['downgrade_policy'] === 'retain_readonly', '降级策略必须为保留只读而非删除资料');
    if ($e['writable']) {
        EntitlementService::assertCanWrite('family', $familyId, 1);
    }
    $tooLarge = false;
    try {
        EntitlementService::assertCanWrite('family', $familyId, (int) $e['max_file_bytes'] + 1);
    } catch (App\Core\HttpException $ex) {
        $tooLarge = $ex->getStatusCode() === 413;
    }
    check($tooLarge, '超过单文件上限未被 413 拒绝');

    $billing = EntitlementService::billingOwner('family', $familyId);
    check($billing['storage_owner_type'] === 'family' && $billing['storage_owner_id'] === $familyId, '家族容量主体不正确');
    check($billing['billing_owner_type'] === 'user' && $billing['billing_owner_id'] > 0, '家族账单主体未解析到 owner_user_id');

    $ownership = ResourceOwnershipService::forArchive(1);
    check($ownership !== null && $ownership['orphan_risk'] === false, '档案归属解析失败');
    check($ownership['storage_owner_type'] === 'family' && $ownership['shared'] === true, '档案应归属家族共享空间');
    check($ownership['deletion_policy'] === 'retain_on_family_end', '家族终止不得级联删除档案');

    check(ResourceOwnershipService::can('owner', 'delete_approve'), '家族所有者应可审批删除');
    check(!ResourceOwnershipService::can('viewer', 'upload'), '只读成员不应可上传');
});
