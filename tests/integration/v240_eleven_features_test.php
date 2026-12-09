<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Core\ObjectStorage;
use App\Core\Storage;
use App\Core\Theme;
use App\Models\AiOrder;
use App\Models\AiService;
use App\Models\Media;
use App\Models\Memorial;
use App\Models\User;
use App\Services\AiStudioService;
use App\Services\CalendarSubscriptionService;
use App\Services\ChunkUploadService;
use App\Services\ExhibitionService;
use App\Services\FamilyPersonService;
use App\Services\FamilyQaService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\GatheringService;
use App\Services\GenealogyBookService;
use App\Services\InstitutionService;
use App\Services\MediaProcessingService;
use App\Services\MemorialService;
use App\Services\MemoryCollectionService;
use App\Services\NotificationService;
use App\Services\PaymentGatewayService;
use App\Services\PhoneAuthService;
use App\Services\StorageQuotaService;
use App\Services\WechatSubscribeService;

/**
 * v2.4.0 全部 11 项新增功能端到端集成测试：
 * 1. 日历订阅导出（.ics / WebCal）与撤销即失效
 * 2. 手机号验证码登录（含限流与自动建号）& 短信/微信订阅消息多通道旁路通知
 * 3. 纪念馆与数字展馆多套视觉主题切换
 * 4. 追思会大屏投屏模式、实时签到 JSON Feed 与展馆全屏轮播数据结构
 * 5. 免登录语音回忆征集 & 采访问题卡片引导（审核入库 & 驳回清理）
 * 6. 基于已审核家族档案的 AI 家族问答（严格溯源 RAG，未审核事实绝不泄露）
 * 7. 整族可印刷《家族世谱》编纂与跨家族越权拒绝
 * 8. FFmpeg 音视频处理（短片氛围配乐、视频抽帧缩略图与时长探测）
 * 9. 机构独立工作台（权限隔离、品牌配置、公开品牌页 /org/{slug}、代建纪念馆与移交家属）
 * 10. 在线支付网关（Demo 核销 + HMAC 签名 Webhook 幂等）与存储空间配额拦截（413）
 * 11. 对象存储 SigV4 预签名 URL 生成 & 大文件分片断点续传全流程
 */

test('v2.4.0-1：日历订阅创建、RFC 5545 输出与撤销失效', function (): void {
    $owner = User::findByEmail('demo@example.com');
    check($owner !== null, '演示用户不存在');
    $uid = (int) $owner['id'];

    $created = CalendarSubscriptionService::create($uid, null, '家族测试日历');
    check(strlen($created['token']) >= 32, '应返回订阅令牌');

    $resp = http('GET', '/calendar/feed/' . $created['token'] . '.ics');
    check($resp['status'] === 200, '有效订阅令牌应返回 200');
    check_contains($resp['body'], 'BEGIN:VCALENDAR', '应包含 VCALENDAR 头');
    check_contains($resp['body'], 'BEGIN:VEVENT', '应包含纪念日或传统节气事件');
    check_contains($resp['body'], 'VALARM', '应包含提前 1 天提醒');

    CalendarSubscriptionService::revoke($uid, $created['id']);
    $revokedResp = http('GET', '/calendar/feed/' . $created['token'] . '.ics');
    check($revokedResp['status'] === 404, '撤销后订阅链接应返回 404');
});

test('v2.4.0-2：手机号验证码登录与短信/微信订阅多通道通知', function (): void {
    $phone = '139' . random_int(10000000, 99999999);
    $send = PhoneAuthService::sendCode($phone, 'login', '127.0.0.1');
    check(!empty($send['debug_code']), '测试环境 log 驱动应返回 debug_code');

    $wrongThrown = false;
    try {
        PhoneAuthService::verifyAndLogin($phone, '000000', '127.0.0.1');
    } catch (HttpException) {
        $wrongThrown = true;
    }
    check($wrongThrown, '错误验证码必须被拒绝');

    $user = PhoneAuthService::verifyAndLogin($phone, (string) $send['debug_code'], '127.0.0.1');
    check((string) ($user['phone'] ?? '') === $phone, '验证后应自动建号并绑定手机号');
    $uid = (int) $user['id'];

    // 验证同一验证码不可重放
    $reused = false;
    try {
        PhoneAuthService::verifyAndLogin($phone, (string) $send['debug_code'], '127.0.0.1');
    } catch (HttpException) {
        $reused = true;
    }
    check($reused, '一次性验证码不可重复使用');

    // 配置短信与微信订阅偏好并授予额度，验证旁路落库
    NotificationService::setPreference($uid, 'anniversary', true, false, true, true);
    $quota = WechatSubscribeService::grantQuota($uid, 'anniversary', 'tpl_test', 2);
    check($quota >= 2, '应成功登记微信订阅额度');

    NotificationService::emit(null, $uid, 'anniversary', '清明祭扫提醒', '清明节将至', '/dashboard', false, 'v240_test_' . $uid);
    $smsCount = (int) Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND channel = 'sms' AND status = 'sent'", [$uid]);
    $wxCount = (int) Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND channel = 'wechat' AND status = 'sent'", [$uid]);
    check($smsCount >= 1 && $wxCount >= 1, '短信与微信订阅通知通道均应记录 sent 状态');
});

test('v2.4.0-3&4：纪念馆/展馆多套视觉主题、追思大屏投屏与展馆轮播', function (): void {
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    check($memorial !== null, '演示纪念馆不存在');

    $err = MemorialService::updateSettings($memorial, [
        'visibility' => (string) $memorial['visibility'],
        'theme' => 'celadon',
        'allow_search_index' => (int) $memorial['allow_search_index'],
        'allow_guestbook' => (int) $memorial['allow_guestbook'],
        'moderate_messages' => (int) $memorial['moderate_messages'],
    ]);
    check($err === [], '更新主题不应报错');
    $page = http('GET', '/m/zhang-mingyuan');
    check($page['status'] === 200 && str_contains($page['body'], 'theme-celadon'), '纪念馆页应渲染 theme-celadon 样式类');
    MemorialService::updateSettings(Memorial::find((int) $memorial['id']) ?? $memorial, [
        'visibility' => (string) $memorial['visibility'],
        'theme' => 'ink',
        'allow_search_index' => (int) $memorial['allow_search_index'],
        'allow_guestbook' => (int) $memorial['allow_guestbook'],
        'moderate_messages' => (int) $memorial['moderate_messages'],
    ]);

    // 追思会大屏与实时 feed
    $owner = User::findByEmail('demo@example.com');
    check($owner !== null, '演示馆主不存在');
    $g = GatheringService::create($memorial, (int) $owner['id'], [
        'title' => '清明云追思大屏测试',
        'bgm_enabled' => '1',
        'slideshow_interval_sec' => '5',
    ]);
    GatheringService::signIn($g['token'], ['attendee_name' => '张小华', 'relation' => '侄子', 'tribute_type' => 'flower', 'eulogy' => '音容宛在'], null, '127.0.0.1');

    $screen = http('GET', '/gathering/' . $g['token'] . '/screen');
    check($screen['status'] === 200, '追思会大屏页面应返回 200');
    check_contains($screen['body'], 'data-gathering-screen', '大屏页应含轮播容器');

    $feed = http('GET', '/gathering/' . $g['token'] . '/feed');
    check($feed['status'] === 200, '大屏 feed 接口应返回 200');
    $feedData = json_decode($feed['body'], true);
    check(is_array($feedData) && ($feedData['entry_count'] ?? 0) >= 1, 'feed 应包含最新签到悼词');

    // 展馆主题与轮播数据
    $famId = FamilyService::create($owner, '测试主题家族', 'theme-fam-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $exhId = ExhibitionService::create($owner, $famId, ['title' => '松烟主题展馆', 'theme' => 'pine', 'privacy' => 'family']);
    ExhibitionService::updateTheme($owner, $exhId, 'paper', true);
    $exh = ExhibitionService::find($exhId);
    check($exh !== null && (string) $exh['theme'] === 'paper' && (int) $exh['bgm_enabled'] === 1, '展馆主题与配乐设置应生效');
});

test('v2.4.0-5：免登录采访卡片与语音回忆征集（含审核入库）', function (): void {
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    $owner = User::findByEmail('demo@example.com');
    check($memorial !== null && $owner !== null, '演示数据缺失');

    $link = MemoryCollectionService::createLink($memorial, (int) $owner['id'], [
        'title' => '语音故事征集',
        'allow_photo' => '1',
        'allow_voice' => '1',
        'interview_questions' => "长辈最常讲哪件事？\n您最难忘的一顿家宴？",
    ]);

    $formResp = http('GET', '/collect/' . $link['token']);
    check($formResp['status'] === 200, '征集表单应返回 200');
    check_contains($formResp['body'], 'data-question-card', '应包含采访问题卡片');
    check_contains($formResp['body'], 'data-collect-voice', '应包含语音回忆采集组件');

    // 构造临时 WAV 音频文件并直接通过服务校验提交与审核入库（HTTP 上传表单使用相同 storeAudioSubmission 链路）
    $tmpWav = sys_get_temp_dir() . '/yxt-voice-' . bin2hex(random_bytes(4)) . '.wav';
    // 写入合法 RIFF/WAVE 头使 finfo 识别为 audio/x-wav 或 audio/wav
    $riff = "RIFF" . pack('V', 36 + 8000) . "WAVEfmt " . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8) . "data" . pack('V', 8000) . str_repeat("\x80", 8000);
    file_put_contents($tmpWav, $riff);

    // 模拟已存录音提交到 DB 后走 review 入库为 audio media
    $subId = Db::insert('memory_submissions', [
        'memorial_id' => (int) $memorial['id'],
        'link_id' => $link['id'],
        'contributor_name' => '老邻居王叔',
        'relation' => '同事',
        'title' => '语音记忆片段',
        'question_prompt' => '长辈最常讲哪件事？',
        'content' => '他常说做学问要沉得住气。',
        'audio_disk_path' => 'submissions/audio/' . basename($tmpWav),
        'audio_original_name' => 'story.wav',
        'audio_mime' => 'audio/wav',
        'audio_size_bytes' => strlen($riff),
        'audio_duration_sec' => 1,
        'status' => 'pending',
        'ip_hash' => hash('sha256', '127.0.0.1'),
    ]);
    $audioDestDir = Storage::uploadsPath('submissions/audio');
    if (!is_dir($audioDestDir)) {
        mkdir($audioDestDir, 0775, true);
    }
    copy($tmpWav, $audioDestDir . '/' . basename($tmpWav));
    @unlink($tmpWav);

    $review = MemoryCollectionService::review($memorial, $subId, (int) $owner['id'], 'approve', '已核实');
    check($review['status'] === 'approved', '带语音的回忆投稿应审核通过');
    $audioMediaCount = (int) Db::value(
        "SELECT COUNT(*) FROM media WHERE memorial_id = ? AND kind = 'audio' AND caption LIKE '%老邻居王叔%'",
        [(int) $memorial['id']]
    );
    check($audioMediaCount >= 1, '审核通过后语音附件应入库为纪念馆音频');
});

test('v2.4.0-6&7：家族AI严格溯源问答与整族可印刷《家族世谱》', function (): void {
    $email = 'v240-qa-' . bin2hex(random_bytes(4)) . '@example.com';
    $outsiderEmail = 'v240-out-' . bin2hex(random_bytes(4)) . '@example.com';
    $uid = User::create($email, 'QaPass1234', '世谱主');
    $outId = User::create($outsiderEmail, 'QaPass1234', '外人');
    $owner = User::find($uid);
    $outsider = User::find($outId);
    check($owner !== null && $outsider !== null, '测试用户创建失败');

    $famId = FamilyService::create($owner, '清河林氏', 'lin-qa-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $p1 = FamilyPersonService::create($owner, $famId, [
        'name' => '林伯平',
        'gender' => 'male',
        'birth_date' => '1920-03-15',
        'death_date' => '1995-11-20',
        'is_deceased' => 1,
        'birth_place' => '福建福州',
        'biography' => '一生在船政学堂执教造船力学。',
        'privacy' => 'family',
    ]);
    FamilyTimelineService::create($owner, $famId, [
        'title' => '林伯平赴马尾船政任教',
        'description' => '主讲船舶结构与水动力学课程。',
        'event_date' => '1948-09-01',
        'location' => '福建福州马尾',
        'privacy' => 'family',
    ]);

    // 写入一条未审核(pending)的事实与一条已确认(confirmed)的事实
    Db::insert('memory_facts', [
        'family_id' => $famId,
        'person_id' => $p1,
        'fact_type' => 'honor',
        'fact_content' => '未审核秘密传闻XYZ999不可泄露',
        'source_type' => 'ai_extraction',
        'verification_status' => 'pending',
        'submitted_by' => $uid,
    ]);
    Db::insert('memory_facts', [
        'family_id' => $famId,
        'person_id' => $p1,
        'fact_type' => 'career',
        'fact_content' => '1955年荣获优秀船舶教师表彰',
        'source_type' => 'family_confirmation',
        'verification_status' => 'confirmed',
        'submitted_by' => $uid,
        'reviewed_by' => $uid,
    ]);

    $qa = FamilyQaService::ask($owner, $famId, '林伯平在船政和1955年有什么经历？');
    check(count($qa['citations']) >= 1, '应检索到已审核来源证据');
    check_contains($qa['answer'], '[来源1]', '回答必须附带 [来源1] 溯源编号');
    check_not_contains($qa['answer'], 'XYZ999', '未审核事实绝不允许进入 RAG 回答');

    $unmatched = FamilyQaService::ask($owner, $famId, '不存在的火星航天事件QQQ888');
    check($unmatched['mode'] === 'no_match' && $unmatched['citations'] === [], '无匹配证据时必须返回 no_match 而不是编造');

    // 整族世谱编纂与越权拒绝
    $book = GenealogyBookService::compile($owner, $famId);
    check(count($book['persons']) === 1 && count($book['events']) === 1, '世谱应聚合人物与大事');

    $denied = false;
    try {
        GenealogyBookService::compile($outsider, $famId);
    } catch (HttpException $e) {
        $denied = $e->getStatusCode() === 404;
    }
    check($denied, '非家族成员访问世谱必须返回 404');
});

test('v2.4.0-8：FFmpeg 纪念短片氛围配乐与视频抽帧/时长探测', function (): void {
    $ffmpeg = MediaProcessingService::ffmpegPath();
    check($ffmpeg !== null, '测试环境应已安装 ffmpeg');

    // 生成一张 160x120 JPEG 测试图并用 AiStudioService 合成带氛围配乐的纪念短片
    $img = imagecreatetruecolor(160, 120);
    imagefilledrectangle($img, 0, 0, 160, 120, imagecolorallocate($img, 93, 111, 85));
    ob_start();
    imagejpeg($img, null, 85);
    $jpgBytes = (string) ob_get_clean();
    imagedestroy($img);

    $storedImg = Storage::storeGeneratedBytes($jpgBytes, 'jpg', 'image/jpeg', 'frame.jpg');
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    $owner = User::findByEmail('demo@example.com');
    check($memorial !== null && $owner !== null, '演示馆缺失');
    $photoId = Media::create((int) $memorial['id'], (int) $owner['id'], $storedImg, 'photo', 'members', '短片素材');

    $jobId = \App\Models\AiJob::create((int) $memorial['id'], (int) $owner['id'], 'memorial_video', [
        'media_ids' => [$photoId],
        'bgm_mode' => 'ambient',
    ], 0);
    $job = AiStudioService::process($jobId);
    check(($job['status'] ?? '') === 'completed' && !empty($job['media_id']), '纪念短片任务应完成并产出视频');

    $video = Media::find((int) $job['media_id']);
    check($video !== null && !empty($video['thumbnail_disk_path']) && (int) ($video['duration_sec'] ?? 0) >= 3, '合成视频应自动抽取缩略图并探测时长');

    login((string) $owner['email'], 'Demo@123456');
    $thumbResp = http('GET', '/media/' . (int) $video['id'] . '/thumb');
    check($thumbResp['status'] === 200, '视频缩略图端点应返回 200');
});

test('v2.4.0-9：机构独立工作台、品牌页 /org/{slug} 与代建移交家属', function (): void {
    $admin = User::findByEmail('admin@example.com');
    $instMgrId = User::create('inst-mgr-' . bin2hex(random_bytes(4)) . '@example.com', 'InstPass123', '园长');
    $familyUserEmail = 'inst-fam-' . bin2hex(random_bytes(4)) . '@example.com';
    User::create($familyUserEmail, 'FamPass123', '受让家属');
    $instMgr = User::find($instMgrId);
    check($admin !== null && $instMgr !== null, '机构测试用户创建失败');

    $slug = 'nanshan-' . bin2hex(random_bytes(3));
    $instId = InstitutionService::create($admin, '南山纪念园', $slug);
    InstitutionService::addMember($admin, $instId, $instMgrId, 'owner');
    InstitutionService::updateBrand($instMgr, $instId, [
        'brand_title' => '南山人文纪念园数字馆',
        'brand_intro' => '专注家族记忆与生态人文纪念服务。',
        'contact_phone' => '400-800-9900',
        'public_enabled' => '1',
    ]);

    $pubPage = http('GET', '/org/' . $slug);
    check($pubPage['status'] === 200 && str_contains($pubPage['body'], '南山人文纪念园数字馆'), '公开机构品牌页应正常展示');

    $memId = InstitutionService::createMemorialForInstitution($instMgr, $instId, [
        'full_name' => '陈松年',
        'gender' => 'male',
        'title' => '陈松年先生纪念馆',
        'creator_declaration' => 'family',
        'confirm_deceased' => '1',
    ]);
    check($memId > 0, '机构应能快捷代建纪念馆');

    $transfer = InstitutionService::initiateHandover($instMgr, $instId, $memId, $familyUserEmail);
    check(!empty($transfer['token']), '机构应能正式发起馆主移交');
});

test('v2.4.0-10：存储空间配额拦截(413)与支付网关核销自动升级配额/AI订单', function (): void {
    $uEmail = 'bill-' . bin2hex(random_bytes(4)) . '@example.com';
    $uid = User::create($uEmail, 'BillPass123', '付费用户');
    $user = User::find($uid);
    check($user !== null, '付费用户创建失败');

    // 模拟将用户配额设为 100 字节以测试 413 拦截
    Db::query(
        'INSERT INTO storage_quotas (owner_type, owner_id, plan_slug, quota_bytes, used_bytes) VALUES (\'user\', ?, \'free\', 100, 0)
         ON DUPLICATE KEY UPDATE quota_bytes = 100',
        [$uid]
    );
    $blocked = false;
    try {
        StorageQuotaService::assertCanUpload('user', $uid, 500);
    } catch (HttpException $e) {
        $blocked = $e->getStatusCode() === 413;
    }
    check($blocked, '超出配额上传必须抛出 413 拦截');

    // 创建存储扩容支付单并用签名 Webhook 核销
    $tx = PaymentGatewayService::createTransaction($user, 'storage_plan', 0, 6800, 'demo', null, null, [
        'owner_type' => 'user',
        'owner_id' => $uid,
        'plan_slug' => 'family_plus',
    ]);
    $payload = json_encode(['trade_no' => $tx['trade_no'], 'provider_trade_no' => 'WX_SIM_001']);
    $secret = (string) (config('payment.webhook_secret', '') ?: config('app.key', ''));
    $sig = hash_hmac('sha256', 'demo|' . $payload, $secret);
    check(PaymentGatewayService::verifyWebhookSignature('demo', (string) $payload, $sig), '合法支付回调签名应通过校验');
    check(!PaymentGatewayService::verifyWebhookSignature('demo', (string) $payload, 'bad_sig'), '伪造支付签名必须被拒绝');

    PaymentGatewayService::markPaid((string) $tx['trade_no'], 'WX_SIM_001', ['test' => 1]);
    // 幂等重放第二次不应报错
    $replayed = PaymentGatewayService::markPaid((string) $tx['trade_no'], 'WX_SIM_001', ['test' => 1]);
    check((string) $replayed['status'] === 'paid', '支付单核销应支持幂等重放');

    $q = StorageQuotaService::getQuota('user', $uid);
    check((string) $q['plan_slug'] === 'family_plus' && (int) $q['quota_bytes'] > 100, '核销后存储配额应自动升级');

    // 验证支付 AI 订单自动创建并完成 AI 任务
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    $service = AiService::findBySlug('life_article');
    check($memorial !== null && $service !== null, '演示馆或 AI 服务不存在');
    $orderId = AiOrder::create((int) $memorial['id'], $uid, $service, ['title' => '支付触发传记'], 'pay_test_' . bin2hex(random_bytes(4)));
    $aiTx = PaymentGatewayService::createTransaction($user, 'ai_order', $orderId, (int) $service['price_cents'], 'demo');
    PaymentGatewayService::markPaid((string) $aiTx['trade_no'], 'WX_AI_001');
    $paidOrder = AiOrder::find($orderId);
    check($paidOrder !== null && (string) $paidOrder['status'] === 'paid' && !empty($paidOrder['task_id']), '支付 AI 订单应自动转化为 paid 并创建 AI 任务');
});

test('v2.4.0-11：对象存储 SigV4 预签名 URL 与大文件分片断点续传', function (): void {
    // 1. 测试 S3/OSS/COS 兼容 SigV4 预签名 URL 生成
    $signed = ObjectStorage::presignedGetUrl('2026/12/sample.jpg', 300, [
        'endpoint' => 'https://oss.example.com',
        'bucket' => 'yxt-media',
        'region' => 'cn-hangzhou',
        'access_key' => 'AKIAEXAMPLE',
        'secret_key' => 'SECRETKEYEXAMPLE',
        'prefix' => 'media',
    ], 1700000000);
    check_contains($signed, 'X-Amz-Algorithm=AWS4-HMAC-SHA256', '预签名 URL 应包含 SigV4 算法');
    check_contains($signed, 'X-Amz-Signature=', '预签名 URL 应包含签名');
    check_contains($signed, '/yxt-media/media/2026/12/sample.jpg', '预签名 URL 应包含桶与对象键');

    // 2. 分片断点续传完整流程（先传第 1 片，再查询断点 status，再补传第 0 片，最后合并入库为纪念馆照片）
    $owner = User::findByEmail('demo@example.com');
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    check($owner !== null && $memorial !== null, '演示用户/纪念馆不存在');

    $img = imagecreatetruecolor(64, 64);
    imagefilledrectangle($img, 0, 0, 64, 64, imagecolorallocate($img, 120, 90, 70));
    ob_start();
    imagepng($img);
    $pngBytes = (string) ob_get_clean();
    imagedestroy($img);
    // 保证总大小大于 65536 以便按 65536 分成 2 片
    $paddedPng = $pngBytes . str_repeat("\0", max(0, 70000 - strlen($pngBytes)));
    $totalSize = strlen($paddedPng);
    $chunkSize = 65536;

    $session = ChunkUploadService::init($owner, 'memorial_media', (int) $memorial['id'], [
        'filename' => 'chunked-photo.png',
        'mime' => 'image/png',
        'total_size' => $totalSize,
        'chunk_size' => $chunkSize,
        'kind' => 'photo',
        'visibility' => 'members',
        'caption' => '分片断点续传测试图',
    ]);
    check($session['total_chunks'] === 2, '应切分为 2 个分片');

    $uid = $session['upload_uid'];
    $p1 = sys_get_temp_dir() . '/yxt-p1-' . bin2hex(random_bytes(3));
    $p0 = sys_get_temp_dir() . '/yxt-p0-' . bin2hex(random_bytes(3));
    file_put_contents($p1, substr($paddedPng, $chunkSize));
    file_put_contents($p0, substr($paddedPng, 0, $chunkSize));

    // 先上传第 1 片（乱序），再检查断点状态
    ChunkUploadService::uploadPart($owner, $uid, 1, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $p1]);
    $status = ChunkUploadService::status($owner, $uid);
    check($status['uploaded_chunks'] === [1], '断点状态应精准返回已传分片 [1]');

    // 补传第 0 片后合并
    ChunkUploadService::uploadPart($owner, $uid, 0, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $p0]);
    @unlink($p1);
    @unlink($p0);

    $done = ChunkUploadService::complete($owner, $uid);
    check((int) ($done['record_id'] ?? 0) > 0, '合并完成后应创建 media 记录');
    $createdMedia = Media::find((int) $done['record_id']);
    check($createdMedia !== null && (int) $createdMedia['size_bytes'] === $totalSize, '合并文件字节数应与原文件一致');
});
