<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Core\LunarCalendar;
use App\Core\Policy;
use App\Core\QrCode;
use App\Models\Memorial;
use App\Models\User;
use App\Services\AnniversaryReminderService;
use App\Services\ArchiveService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\MemorialService;
use App\Services\MemoryCollectionService;
use App\Services\OfflineExportService;
use App\Services\StewardshipService;

/**
 * 四项重点新功能集成测试：
 * 1. 农历/公历忌日与传统节气提醒
 * 2. 亲友免注册记忆征集链接与审核入库
 * 3. 专属纪念二维码海报与可打印纪念册
 * 4. 馆主移交 / 接任保管人与全量离线包自助导出
 */

test('新功能1：农历历法精准互转、闰月识别与传统祭扫节气计算', function (): void {
    $cny2026 = LunarCalendar::solarToLunar(2026, 2, 17);
    check($cny2026 !== null && $cny2026['year'] === 2026 && $cny2026['month'] === 1 && $cny2026['day'] === 1 && !$cny2026['is_leap'], '2026-02-17 应为农历 2026 正月初一');
    check(LunarCalendar::lunarToSolar(2026, 1, 1, false) === '2026-02-17', '农历 2026 正月初一应转回 2026-02-17');

    // 2025 年有闰六月（2025-07-25 为闰六月初一）
    $leap2025 = LunarCalendar::solarToLunar(2025, 7, 25);
    check($leap2025 !== null && $leap2025['year'] === 2025 && $leap2025['month'] === 6 && $leap2025['day'] === 1 && $leap2025['is_leap'], '2025-07-25 应为农历闰六月初一');
    check($leap2025['label'] === '农历闰六月初一', '闰月中文格式不正确：' . $leap2025['label']);

    $festivals = LunarCalendar::traditionalFestivalsForYear(2026);
    check(count($festivals) === 4, '应返回清明/中元/寒衣/冬至 4 个传统祭扫日');
    check($festivals[0]['key'] === 'qingming' && $festivals[0]['date'] === '2026-04-05', '2026 清明应为 2026-04-05，实际 ' . $festivals[0]['date']);
});

test('新功能1：农历忌日提醒派发与幂等去重、仪表盘未来纪念日展示', function (): void {
    $email = 'anniv-' . bin2hex(random_bytes(4)) . '@example.com';
    $password = 'AnnivPass1234';
    $uid = User::create($email, $password, '提醒测试用户');
    $memId = MemorialService::create([
        'full_name' => '测试先人甲',
        'gender' => 'male',
        'birth_date' => '1940-03-15',
        'death_date' => '2020-02-17',
        'birth_place' => '',
        'death_place' => '',
        'bio' => '测试生平',
        'title' => '纪念测试先人甲',
        'summary' => '测试引言',
        'visibility' => 'private',
        'slug' => 'anniv-m-' . bin2hex(random_bytes(4)),
    ], $uid);
    Memorial::update($memId, ['status' => 'active']);
    $mem = Memorial::find($memId);
    check($mem !== null, '应找到新建纪念馆');

    // 设置农历正月初一忌日（2026-02-17）
    AnniversaryReminderService::saveDeceasedLunarDates((int) ($mem['person_id'] ?? $mem['deceased_id']), [
        'death_lunar_month' => 1,
        'death_lunar_day' => 1,
        'death_lunar_leap' => 0,
    ]);

    // 提前 7 天（2026-02-10）查询 upcoming 与派发提醒
    $upcoming = AnniversaryReminderService::upcomingForUser($uid, 30, '2026-02-10');
    $foundLunar = false;
    foreach ($upcoming as $ev) {
        if ($ev['kind'] === 'death_lunar' && $ev['date'] === '2026-02-17' && $ev['days_left'] === 7) {
            $foundLunar = true;
        }
    }
    check($foundLunar, '2026-02-10 未来 30 天内应命中农历正月初一忌日（2026-02-17）');

    $before = (int) Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'anniversary'", [$uid]);
    AnniversaryReminderService::dispatchDueReminders('2026-02-10', [7, 0], false);
    $afterFirst = (int) Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'anniversary'", [$uid]);
    check($afterFirst > $before, '首次派发应写入站内 anniversary 提醒');

    // 同一天再次执行，dedupe_key 幂等，不得重复写入
    AnniversaryReminderService::dispatchDueReminders('2026-02-10', [7, 0], false);
    $afterSecond = (int) Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'anniversary'", [$uid]);
    check($afterSecond === $afterFirst, '同日重复执行提醒脚本不得产生重复通知');
});

test('新功能2：亲友免注册记忆征集链接创建、匿名投稿与审核入库闭环', function (): void {
    $ownerEmail = 'collect-owner-' . bin2hex(random_bytes(4)) . '@example.com';
    $ownerPass = 'CollectPass1234';
    $ownerId = User::create($ownerEmail, $ownerPass, '征集馆主');
    $memId = MemorialService::create([
        'full_name' => '张老先生',
        'gender' => 'male',
        'birth_date' => '1935-06-01',
        'death_date' => '2018-09-10',
        'birth_place' => '',
        'death_place' => '',
        'bio' => '生平简介',
        'title' => '纪念张老先生',
        'summary' => '',
        'visibility' => 'private',
        'slug' => 'collect-m-' . bin2hex(random_bytes(4)),
    ], $ownerId);
    Memorial::update($memId, ['status' => 'active']);
    $mem = Memorial::find($memId);
    check($mem !== null, '应找到纪念馆');

    $created = MemoryCollectionService::createLink($mem, $ownerId, [
        'title' => '征集老照片与故事',
        'prompt' => '欢迎各位亲友分享回忆',
        'expires_days' => 10,
        'max_submissions' => 5,
        'allow_photo' => 1,
    ]);
    $token = $created['token'];
    $storedHash = (string) Db::value('SELECT token_hash FROM memory_collect_links WHERE id = ?', [$created['id']]);
    check($storedHash === hash('sha256', $token) && $storedHash !== $token, '征集令牌数据库必须只存 SHA-256 摘要');

    // 匿名亲友无需登录访问 /collect/{token} 并提交回忆
    reset_session();
    $formRes = http('GET', '/collect/' . $token);
    check($formRes['status'] === 200, '有效征集链接应返回 200，实际 ' . $formRes['status']);
    check(stripos($formRes['headers'], 'Referrer-Policy: no-referrer') !== false, '征集页应下发 Referrer-Policy: no-referrer');
    check(preg_match('/name="_token"\s+value="([a-f0-9]{32,})"/', $formRes['body'], $mCsrf) === 1, '征集页缺少 CSRF');
    check(preg_match('/验证：\s*(\d+)\s*\+\s*(\d+)\s*=\s*\?/', $formRes['body'], $mCap) === 1, '征集页缺少验证码');
    $ans = (string) ((int) $mCap[1] + (int) $mCap[2]);

    $submitRes = http('POST', '/collect/' . $token, [
        '_token' => $mCsrf[1],
        'contributor_name' => '表弟小明',
        'relation' => '表弟',
        'title' => '夏夜院子里的蒲扇',
        'content' => '小时候每年暑假去老宅，表哥总把最凉快的竹椅让给我们。',
        'captcha' => $ans,
    ]);
    check($submitRes['status'] === 200 && effective_path($submitRes['url']) === '/collect/done', '投稿提交后应跳转 /collect/done');

    $subs = MemoryCollectionService::submissionsForMemorial($memId, 'pending');
    check(count($subs) === 1, '投稿应进入 pending 待审池');
    $subId = (int) $subs[0]['id'];

    // 审核前文章表尚未新增
    $artBefore = (int) Db::value('SELECT COUNT(*) FROM articles WHERE memorial_id = ?', [$memId]);
    check($artBefore === 0, '未审核前不得直接发布到纪念文章');

    // 馆主审核通过并入馆为纪念文章
    $reviewed = MemoryCollectionService::review($mem, $subId, $ownerId, 'approve', '核实无误', 'article');
    check($reviewed['status'] === 'approved' && $reviewed['published_type'] === 'article', '审核通过应转为纪念文章');
    $artAfter = (int) Db::value('SELECT COUNT(*) FROM articles WHERE memorial_id = ? AND status = ?', [$memId, 'published']);
    check($artAfter === 1, '审核通过后文章应落库发布');

    // 撤销链接后外部访问返回 410
    MemoryCollectionService::revokeLink($memId, (int) $created['id'], $ownerId);
    $revokedRes = http('GET', '/collect/' . $token, null, [], false);
    check($revokedRes['status'] === 410, '撤销后的征集链接应返回 410，实际 ' . $revokedRes['status']);
});

test('新功能3：纯 PHP 原生 SVG 二维码海报与可打印纪念册（含私密馆鉴权）', function (): void {
    $svg = QrCode::svg('https://yunxutai.cn/m/zhang-mingyuan');
    check(str_contains($svg, '<svg') && str_contains($svg, '<path d="M'), 'QrCode::svg 应生成标准矢量 SVG');
    $longSvg = QrCode::svg('https://yunxutai.cn/m/a-very-long-memorial-slug-for-version-selection-test-1234567890');
    check(str_contains($longSvg, '<svg') && str_contains($longSvg, 'viewBox='), '长链接应自动升版本生成合法 SVG');

    reset_session();
    $poster = http('GET', '/m/zhang-mingyuan/poster');
    check($poster['status'] === 200, '公开纪念馆海报页应返回 200');
    check_contains($poster['body'], '专属纪念码');
    check_contains($poster['body'], '<svg');

    $qrDownload = http('GET', '/m/zhang-mingyuan/qr.svg');
    check($qrDownload['status'] === 200, '公开纪念馆 SVG 纪念码下载应返回 200');
    check(stripos($qrDownload['headers'], 'image/svg+xml') !== false, '应返回 image/svg+xml');

    $printPage = http('GET', '/m/zhang-mingyuan/print');
    check($printPage['status'] === 200, '公开纪念馆打印纪念册页应返回 200');
    check_contains($printPage['body'], '可打印纪念册');
    check_contains($printPage['body'], 'data-print-trigger');

    // 私密馆未登录访问 poster / qr.svg / print 必须全部 404
    $uid = User::create('priv-qr-' . bin2hex(random_bytes(4)) . '@example.com', 'PrivQrPass1234', '私密馆主');
    $privSlug = 'priv-qr-' . bin2hex(random_bytes(4));
    MemorialService::create([
        'full_name' => '私密测试逝者',
        'gender' => 'unknown',
        'birth_date' => '',
        'death_date' => '',
        'birth_place' => '',
        'death_place' => '',
        'bio' => '',
        'title' => '私密纪念馆',
        'summary' => '',
        'visibility' => 'private',
        'slug' => $privSlug,
    ], $uid);
    foreach (['/poster', '/qr.svg', '/print'] as $suffix) {
        $res = http('GET', '/m/' . $privSlug . $suffix, null, [], false);
        check($res['status'] === 404, "未登录访问私密馆 {$suffix} 必须返回 404，实际 {$res['status']}");
    }
});

test('新功能4：接任保管人预设、馆主所有权移交与纪念馆/家族全量离线 ZIP 导出', function (): void {
    $ownerEmail = 'steward-owner-' . bin2hex(random_bytes(4)) . '@example.com';
    $memberEmail = 'steward-next-' . bin2hex(random_bytes(4)) . '@example.com';
    $otherEmail = 'steward-other-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'StewardPass1234';

    $ownerId = User::create($ownerEmail, $pass, '原馆主');
    $nextId = User::create($memberEmail, $pass, '接任家人');
    $otherId = User::create($otherEmail, $pass, '无关用户');

    $memId = MemorialService::create([
        'full_name' => '托付测试先人',
        'gender' => 'female',
        'birth_date' => '1938-05-01',
        'death_date' => '2021-10-01',
        'birth_place' => '杭州',
        'death_place' => '杭州',
        'bio' => '一段珍贵的家族生平记录。',
        'title' => '纪念托付测试先人',
        'summary' => '一生勤恳温暖',
        'visibility' => 'private',
        'slug' => 'steward-m-' . bin2hex(random_bytes(4)),
    ], $ownerId);
    Memorial::update($memId, ['status' => 'active']);
    Db::insert('memorial_members', [
        'memorial_id' => $memId,
        'user_id' => $nextId,
        'role' => 'editor',
        'status' => 'active',
    ]);
    $mem = Memorial::find($memId);
    $ownerUser = User::find($ownerId);
    $nextUser = User::find($nextId);
    $otherUser = User::find($otherId);
    check($mem !== null && $ownerUser !== null && $nextUser !== null && $otherUser !== null, '应初始化测试用户与纪念馆');

    // 1. 预设接任保管人
    StewardshipService::saveSteward($mem, $ownerId, [
        'steward_name' => '接任家人',
        'steward_email' => $memberEmail,
        'relation' => '女儿',
        'inactivity_days' => 180,
        'note' => '长期托付给女儿保管',
    ]);
    $steward = StewardshipService::getSteward($memId);
    check($steward !== null && $steward['steward_name'] === '接任家人' && (int) $steward['inactivity_days'] === 180, '接任保管人应正确保存');

    // 2. 发起馆主移交
    $issued = StewardshipService::initiateTransfer($mem, $ownerId, $nextId);
    $transferToken = $issued['token'];

    // 非指定受让人不得确认
    $denied = false;
    try {
        StewardshipService::acceptTransfer($transferToken, $otherUser);
    } catch (HttpException $e) {
        $denied = ($e->getStatusCode() === 403);
    }
    check($denied, '非指定受让人确认移交必须被拒绝（403）');

    // 指定受让人确认接任：原子互换 owner / editor
    StewardshipService::acceptTransfer($transferToken, $nextUser);
    check(Policy::memberRole($memId, $nextId) === 'owner', '接任后受让人必须成为 owner');
    check(Policy::memberRole($memId, $ownerId) === 'editor', '接任后原馆主必须转为 editor');

    // 移交令牌一次性消费：再次使用必须失败（410）
    $reused = false;
    try {
        StewardshipService::acceptTransfer($transferToken, $nextUser);
    } catch (HttpException $e) {
        $reused = ($e->getStatusCode() === 410);
    }
    check($reused, '移交令牌一次性消费，再次使用必须返回 410');

    // 3. 新馆主自助导出纪念馆全量离线包（ZIP）
    $memZip = OfflineExportService::exportMemorialZip($mem, $nextUser);
    check(is_file($memZip['path']) && $memZip['size_bytes'] > 0, '纪念馆离线 ZIP 应生成成功');
    $zip = new ZipArchive();
    check($zip->open($memZip['path']) === true, '纪念馆离线包应为合法 ZIP 文件');
    $indexHtml = (string) $zip->getFromName('index.html');
    $dataJson = (string) $zip->getFromName('data.json');
    $zip->close();
    check_contains($indexHtml, '托付测试先人');
    $parsed = json_decode($dataJson, true);
    check(is_array($parsed) && ($parsed['scope'] ?? '') === 'memorial' && ($parsed['memorial']['full_name'] ?? '') === '托付测试先人', 'data.json 结构应完整');
    @unlink($memZip['path']);

    // 4. 家族全量离线包导出（含权限校验）
    $familyId = FamilyService::create($nextUser, '托付导出家族', 'exp-fam-' . bin2hex(random_bytes(4)), [
        'description' => '用于验证全量家族离线导出',
        'privacy' => 'private',
    ]);
    ArchiveService::create($nextUser, $familyId, [
        'title' => '族谱影印件',
        'archive_type' => 'document',
        'privacy' => 'family',
    ]);
    FamilyTimelineService::create($nextUser, $familyId, [
        'title' => '迁居记录',
        'event_date' => '1979-08-01',
        'privacy' => 'family',
    ]);

    // 无权用户导出家族应被拒绝（404）
    $unauthFamilyExport = false;
    try {
        OfflineExportService::exportFamilyZip($familyId, $otherUser);
    } catch (HttpException $e) {
        $unauthFamilyExport = in_array($e->getStatusCode(), [403, 404], true);
    }
    check($unauthFamilyExport, '非家族负责人导出家族离线包必须被拒绝');

    $famZip = OfflineExportService::exportFamilyZip($familyId, $nextUser);
    check(is_file($famZip['path']) && $famZip['size_bytes'] > 0, '家族离线 ZIP 应生成成功');
    $fzip = new ZipArchive();
    check($fzip->open($famZip['path']) === true, '家族离线包应为合法 ZIP 文件');
    $famHtml = (string) $fzip->getFromName('index.html');
    $famJson = json_decode((string) $fzip->getFromName('data.json'), true);
    $fzip->close();
    check_contains($famHtml, '托付导出家族');
    check(is_array($famJson) && ($famJson['scope'] ?? '') === 'family' && count($famJson['archives'] ?? []) === 1 && count($famJson['events'] ?? []) === 1, '家族 data.json 应完整包含档案与事件');
    @unlink($famZip['path']);
});
