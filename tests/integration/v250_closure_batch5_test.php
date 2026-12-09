<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Models\LifeEvent;
use App\Models\Memorial;
use App\Services\ArchiveService;
use App\Services\ChunkUploadService;
use App\Services\FamilyService;
use App\Services\StorageQuotaService;

/**
 * v2.5.0 闭环修复 Batch 5（A27–A31）回归测试。
 * 覆盖：生平年表年份字段、祭奠记录总计、存储套餐续费/降级、
 * 档案分片上传统一落盘与配额复核、账号设置校验失败时的页面数据完整性。
 */

test('v2.5 A27 生平年表打印与离线导出使用 year_label', function (): void {
    $memorial = Memorial::find(1);
    check($memorial !== null, '演示纪念馆不存在');
    $owner = Db::fetch("SELECT * FROM users WHERE email = 'demo@example.com' LIMIT 1");
    check(is_array($owner), '演示馆主不存在');

    $label = '约' . random_int(1600, 1699) . '年';
    $eventId = LifeEvent::create((int) $memorial['id'], [
        'event_date' => null,
        'year_label' => $label,
        'title' => '无确切日期的年表事件',
        'description' => '仅提供年份标签。',
    ], (int) $owner['id']);

    $response = http('GET', '/m/' . (string) $memorial['slug'] . '/print');
    check($response['status'] === 200, '打印页应可访问，实际 ' . $response['status']);
    check_contains($response['body'], $label, '打印页应显示 year_label');
    check_not_contains($response['body'], 'Undefined array key &quot;event_year&quot;', '打印页不应读取 event_year');
    check_not_contains($response['body'], 'Undefined array key "event_year"', '打印页不应读取 event_year');

    $export = file_get_contents(BASE_PATH . '/app/Services/OfflineExportService.php');
    check(is_string($export), '离线导出服务文件不可读');
    check_contains($export, "year_label", '离线导出应使用 year_label');
    check_not_contains($export, "event_year", '离线导出不应再读取 event_year');

    Db::query('DELETE FROM life_events WHERE id = ?', [$eventId]);
});

test('v2.5 A28 祭奠记录页传入总数并正确展示分类计数', function (): void {
    $memorial = Memorial::find(1);
    check($memorial !== null, '演示纪念馆不存在');
    $note = 'v250-tribute-' . bin2hex(random_bytes(4));
    Db::insert('tributes', [
        'memorial_id' => (int) $memorial['id'],
        'type' => 'flower',
        'note' => $note,
        'is_anonymous' => 1,
        'status' => 'visible',
    ]);

    $counts = \App\Models\Tribute::countsByType((int) $memorial['id']);
    $total = array_sum($counts);
    $response = http('GET', '/m/' . (string) $memorial['slug'] . '/tributes');
    check($response['status'] === 200, '祭奠记录页应可访问，实际 ' . $response['status']);
    check_contains($response['body'], '共 ' . $total . ' 次', '祭奠记录页应显示总次数');
    check_contains($response['body'], '献花 ' . (int) $counts['flower'], '祭奠记录页应显示献花计数');
    check_contains($response['body'], '这是安静的事实记录，不设任何排行。', '祭奠记录页应正常渲染说明');
});

test('v2.5 A29 存储套餐续费顺延且降级生效', function (): void {
    $user = make_family_user('v250-quota');
    $userId = (int) $user['id'];

    StorageQuotaService::applyPlan('user', $userId, 'family_plus');
    $first = Db::fetch('SELECT * FROM storage_quotas WHERE owner_type = ? AND owner_id = ? LIMIT 1', ['user', $userId]);
    check($first !== null && !empty($first['expires_at']), '首次购买应写入到期时间');
    $firstExpires = strtotime((string) $first['expires_at']);

    StorageQuotaService::applyPlan('user', $userId, 'family_plus');
    $second = Db::fetch('SELECT * FROM storage_quotas WHERE owner_type = ? AND owner_id = ? LIMIT 1', ['user', $userId]);
    check($second !== null && !empty($second['expires_at']), '续费后应保留到期时间');
    $secondExpires = strtotime((string) $second['expires_at']);
    $deltaDays = ($secondExpires - $firstExpires) / 86400;
    check($deltaDays >= 364 && $deltaDays <= 366, '提前续费应在原到期时间上顺延一年，实际 ' . round($deltaDays, 2) . ' 天');

    $plans = StorageQuotaService::plans();
    StorageQuotaService::applyPlan('user', $userId, 'free');
    $free = Db::fetch('SELECT * FROM storage_quotas WHERE owner_type = ? AND owner_id = ? LIMIT 1', ['user', $userId]);
    check($free !== null, '降级后配额记录应存在');
    check((int) $free['quota_bytes'] === (int) $plans['free']['quota_bytes'], '降级后配额应等于免费套餐额度，而不是保留更大额度');
    check($free['expires_at'] === null, '免费套餐不应保留付费到期时间');
});

test('v2.5 A30 档案分片上传复用统一存储并写入处理记录', function (): void {
    $owner = make_family_user('v250-chunk-owner');
    $familyId = FamilyService::create($owner, '分片档案家族', 'v250-chunk-' . bin2hex(random_bytes(3)));
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '分片上传档案',
        'privacy' => 'private',
    ]);

    $img = imagecreatetruecolor(64, 64);
    imagefilledrectangle($img, 0, 0, 64, 64, imagecolorallocate($img, 33, 99, 66));
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    imagedestroy($img);
    $padded = $png . str_repeat("\0", max(0, 70000 - strlen($png)));
    $totalSize = strlen($padded);
    $chunkSize = 65536;

    $session = ChunkUploadService::init($owner, 'archive_file', $archiveId, [
        'filename' => 'v250-chunked.png',
        'mime' => 'image/png',
        'total_size' => $totalSize,
        'chunk_size' => $chunkSize,
    ]);
    check($session['total_chunks'] === 2, '测试文件应切分为两片');
    $uid = $session['upload_uid'];
    $p0 = sys_get_temp_dir() . '/v250-p0-' . bin2hex(random_bytes(4));
    $p1 = sys_get_temp_dir() . '/v250-p1-' . bin2hex(random_bytes(4));
    file_put_contents($p0, substr($padded, 0, $chunkSize));
    file_put_contents($p1, substr($padded, $chunkSize));
    ChunkUploadService::uploadPart($owner, $uid, 1, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $p1]);
    ChunkUploadService::uploadPart($owner, $uid, 0, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $p0]);
    @unlink($p0);
    @unlink($p1);

    $done = ChunkUploadService::complete($owner, $uid);
    check((int) ($done['record_id'] ?? 0) > 0, '分片合并应生成档案文件记录');
    $file = Db::fetch('SELECT * FROM archive_files WHERE id = ? LIMIT 1', [(int) $done['record_id']]);
    check($file !== null, '档案文件记录不存在');
    check((string) $file['processing_method'] !== 'chunk_merge', '分片上传应使用统一存储处理，而不是直接标记 chunk_merge');
    check((string) $file['sha256'] !== '' && (string) $file['processed_sha256'] !== '', '文件应记录处理前后哈希');
    check((string) $file['verified'] === '1', '档案文件应标记为已校验');

    $processing = Db::fetch('SELECT * FROM archive_file_processing WHERE archive_file_id = ? LIMIT 1', [(int) $file['id']]);
    check($processing !== null, '应写入 archive_file_processing 处理记录');
    check((string) $processing['original_sha256'] === (string) $file['original_sha256'], '处理记录原始哈希应与文件记录一致');
    check((string) $processing['processed_sha256'] === (string) $file['processed_sha256'], '处理记录处理哈希应与文件记录一致');
    check((string) $processing['verified'] === '1', '处理记录应标记为已验证');
});

test('v2.5 A30 分片合并落库前重新复核配额', function (): void {
    $owner = make_family_user('v250-chunk-quota');
    $familyId = FamilyService::create($owner, '分片配额家族', 'v250-chunkq-' . bin2hex(random_bytes(3)));
    $archiveId = ArchiveService::create($owner, $familyId, ['title' => '配额复核档案', 'privacy' => 'private']);

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lK3Q6wAAAABJRU5ErkJggg==');
    check(is_string($png) && $png !== '', '测试 PNG 解码失败');
    $padded = $png . str_repeat("\0", max(0, 70000 - strlen($png)));
    $totalSize = strlen($padded);
    $session = ChunkUploadService::init($owner, 'archive_file', $archiveId, [
        'filename' => 'quota-check.png',
        'mime' => 'image/png',
        'total_size' => $totalSize,
        'chunk_size' => 65536,
    ]);
    $uid = $session['upload_uid'];
    $p0 = sys_get_temp_dir() . '/v250-q0-' . bin2hex(random_bytes(4));
    $p1 = sys_get_temp_dir() . '/v250-q1-' . bin2hex(random_bytes(4));
    file_put_contents($p0, substr($padded, 0, 65536));
    file_put_contents($p1, substr($padded, 65536));
    ChunkUploadService::uploadPart($owner, $uid, 0, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $p0]);
    ChunkUploadService::uploadPart($owner, $uid, 1, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $p1]);
    @unlink($p0);
    @unlink($p1);

    Db::query(
        'INSERT INTO storage_quotas (owner_type, owner_id, plan_slug, quota_bytes, used_bytes)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE plan_slug = VALUES(plan_slug), quota_bytes = VALUES(quota_bytes), used_bytes = VALUES(used_bytes)',
        ['family', $familyId, 'free', 10, 0]
    );

    $status = 0;
    try {
        ChunkUploadService::complete($owner, $uid);
    } catch (HttpException $e) {
        $status = $e->getStatusCode();
    }
    check($status === 413, '合并后超出配额应返回 413，实际 ' . $status);
    check(db_count('archive_files', 'archive_id = ?', [$archiveId]) === 0, '配额不足时不应落库档案文件');
});

test('v2.5 A31 账号设置校验失败时仍提供完整页面数据', function (): void {
    $user = make_family_user('v250-account');
    login((string) $user['email'], 'FamilyTest@123');
    $token = csrf_token('/account');

    $profile = http('POST', '/account/profile', [
        '_token' => $token,
        'display_name' => 'x',
        'phone' => '',
    ], [], false);
    check($profile['status'] === 422, '资料校验失败应返回 422，实际 ' . $profile['status']);
    check_contains($profile['body'], '手机日历订阅（.ics / WebCal）', '资料校验失败页仍应保留日历订阅区块');
    check_contains($profile['body'], '当前套餐', '资料校验失败页仍应保留套餐区块');

    $password = http('POST', '/account/password', [
        '_token' => $token,
        'current_password' => 'wrong-password',
        'password' => 'NewPassword@123',
        'password_confirmation' => 'NewPassword@123',
    ], [], false);
    check($password['status'] === 422, '密码校验失败应返回 422，实际 ' . $password['status']);
    check_contains($password['body'], '微信账号绑定', '密码校验失败页仍应保留微信绑定区块');

    $dataRequest = http('POST', '/account/data-request', [
        '_token' => $token,
        'type' => 'invalid-type',
    ], [], false);
    check($dataRequest['status'] === 422, '数据申请校验失败应返回 422，实际 ' . $dataRequest['status']);
    check_contains($dataRequest['body'], '数据与隐私', '数据申请校验失败页仍应正常渲染');

    $totp = http('POST', '/account/totp/activate', [
        '_token' => $token,
        'code' => 'abc',
    ], [], false);
    check($totp['status'] === 422, '二次验证校验失败应返回 422，实际 ' . $totp['status']);
    check_contains($totp['body'], '二次验证', '二次验证校验失败页仍应正常渲染');
});
