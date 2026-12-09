<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Models\Article;
use App\Models\Memorial;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\Ai\ProviderRequestRegistry;
use App\Services\AiWorkflowService;
use App\Services\ArchiveService;
use App\Services\EmailVerificationService;
use App\Services\FamilyAnnualChronicleService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\GatheringService;
use App\Services\GenealogyService;
use App\Services\InstitutionService;
use App\Services\KinshipService;
use App\Services\MemorialService;
use App\Services\VoiceNoteService;

/**
 * 全部剩余 9 项建议功能（模块 A–G）端到端集成测试：
 * A. 私密家书信箱 + 追思会线上签到与一键归档
 * B. 老照片/档案语音附注 + 鉴权播放
 * C. 交互式世系分层图 + 中国亲属称谓推算 + 动态视角 JSON
 * D. AI 候选事实一键入时间轴（幂等）+ 多家书批量建单 + 家族年度记忆年记归档
 * E. 专项服务交付样例 + 书面报价/样稿进度透明确认
 * F. 账号邮箱一次性验证令牌（哈希落库）+ 微信账号解绑
 * G. 运维治理控制台（Provider 人工对账 + 文件资产审批签发/撤销）+ 机构管理后台
 */

test('模块A：私密家书权限隔离与线上追思会签到及归档为长文', function (): void {
    $ownerEmail = 'mod-a-owner-' . bin2hex(random_bytes(4)) . '@example.com';
    $authorEmail = 'mod-a-author-' . bin2hex(random_bytes(4)) . '@example.com';
    $otherEmail = 'mod-a-other-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'ModAPass1234';
    $ownerId = User::create($ownerEmail, $pass, '馆主甲');
    User::create($authorEmail, $pass, '写信亲友');
    User::create($otherEmail, $pass, '陌生访客');

    $slug = 'mod-a-mem-' . bin2hex(random_bytes(4));
    $memId = MemorialService::create([
        'full_name' => '追思测试先人',
        'gender' => 'female',
        'birth_date' => '1938-05-01',
        'death_date' => '2022-09-10',
        'birth_place' => '',
        'death_place' => '',
        'bio' => '生平简述',
        'title' => '纪念追思测试先人',
        'summary' => '引言',
        'visibility' => 'public',
        'slug' => $slug,
    ], $ownerId);
    Memorial::update($memId, [
        'status' => 'active',
        'visibility' => 'public',
        'verification_status' => 'verified',
    ]);

    // 作者提交私密家书
    $secretText = '这是一封仅作者与馆主可见的私密家书-' . bin2hex(random_bytes(4));
    login($authorEmail, $pass);
    $tok = csrf_token('/m/' . $slug . '/messages');
    $post = http('POST', '/m/' . $slug . '/messages', [
        '_token' => $tok,
        'author_name' => '写信亲友',
        'relation' => '晚辈',
        'content' => $secretText,
        'is_private' => '1',
    ], [], false);
    check($post['status'] === 302, '提交私密家书应 302 重定向，实际 ' . $post['status']);

    // 作者本人可见
    $authorCheck = http('GET', '/m/' . $slug . '/messages');
    check(str_contains($authorCheck['body'], $secretText), '写信作者应能在私密信箱看到自己的信');

    // 匿名访客不可见私密家书
    reset_session();
    $guestPage = http('GET', '/m/' . $slug . '/messages');
    check(!str_contains($guestPage['body'], $secretText), '匿名访客绝不应看到私密家书');

    // 其他无关登录用户不可见私密家书
    login($otherEmail, $pass);
    $otherPage = http('GET', '/m/' . $slug . '/messages');
    check(!str_contains($otherPage['body'], $secretText), '无关用户绝不应看到他人私密家书');

    // 馆主可见
    login($ownerEmail, $pass);
    $ownerCheck = http('GET', '/m/' . $slug . '/messages');
    check(str_contains($ownerCheck['body'], $secretText), '馆主应能看到收到的私密家书');

    // 线上追思会：馆主创建 -> 亲友免登录签到 -> 一键归档为纪念馆长文
    $mem = Memorial::find($memId);
    check($mem !== null, '应找到新建纪念馆');
    $created = GatheringService::create($mem, $ownerId, [
        'title' => '三周年线上追思会',
        'description' => '家人朋友远程共同怀念',
    ]);
    $token = $created['token'];
    $gatheringId = $created['id'];
    check($gatheringId > 0 && strlen($token) >= 32, '追思会创建应返回有效令牌');

    reset_session();
    $gPage = http('GET', '/gathering/' . $token);
    check($gPage['status'] === 200 && str_contains($gPage['body'], '三周年线上追思会'), '追思会公开页应正常打开');
    check(preg_match('/name="_token"\s+value="([a-f0-9]{32,})"/', $gPage['body'], $tm) === 1, '追思会页应包含 CSRF token');
    check(preg_match('/(\d+)\s*\+\s*(\d+)\s*=/', $gPage['body'], $cm) === 1, '追思会页应包含防滥用算术题');
    $sign = http('POST', '/gathering/' . $token, [
        '_token' => $tm[1],
        'attendee_name' => '远方故友',
        'relation' => '老同学',
        'tribute_type' => 'candle',
        'eulogy' => '音容宛在，永远怀念。',
        'captcha' => (string) ((int) $cm[1] + (int) $cm[2]),
    ], [], false);
    check($sign['status'] === 302, '追思会签到应成功重定向，实际 ' . $sign['status']);

    $articleId = GatheringService::archiveToArticle($mem, $gatheringId, $ownerId);
    check($articleId > 0, '追思会应能归档为纪念馆长文');
    $article = Article::find($articleId);
    check($article !== null && str_contains((string) $article['content'], '远方故友'), '归档长文应包含追思会签到与悼词');
});

test('模块B：老照片语音附注、AI 转写联动与鉴权播放隔离', function (): void {
    $ownerEmail = 'mod-b-owner-' . bin2hex(random_bytes(4)) . '@example.com';
    $outsiderEmail = 'mod-b-out-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'ModBPass1234';
    $ownerId = User::create($ownerEmail, $pass, '档案主');
    User::create($outsiderEmail, $pass, '局外人');
    $owner = User::find($ownerId);
    check($owner !== null, '应找到档案主');

    $familyId = FamilyService::create($owner, '语音测试家族', 'voice-fam-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '1978 年全家福',
        'archive_type' => 'photo',
        'privacy' => 'family',
    ]);

    // 通过真实 HTTP multipart 上传最小合法 WAV 音频
    $tmpWav = sys_get_temp_dir() . '/yxt-wav-' . bin2hex(random_bytes(4)) . '.wav';
    $wavHeader = "RIFF\x24\x00\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00\x40\x1f\x00\x00\x40\x1f\x00\x00\x01\x00\x08\x00data\x00\x00\x00\x00";
    file_put_contents($tmpWav, $wavHeader);

    login($ownerEmail, $pass);
    $tok = csrf_token('/archives/' . $archiveId);
    $uploadResp = http('POST', '/archives/' . $archiveId . '/voice-notes', [
        '_token' => $tok,
        'speaker_name' => '大伯',
        'duration_sec' => '12',
        'transcript' => '这是 1978 年春节在老宅门口拍的全家福。',
        'trigger_transcribe' => '1',
    ], ['audio' => $tmpWav], false);
    @unlink($tmpWav);
    check($uploadResp['status'] === 302, '上传语音附注应 302 重定向，实际 ' . $uploadResp['status']);

    $notes = VoiceNoteService::listForArchive($owner, $archiveId);
    check(count($notes) === 1, '应查到新增的语音附注');
    $noteId = (int) $notes[0]['id'];
    check(!empty($notes[0]['workflow_id']), '勾选 AI 转写应自动创建转写工作流');

    // 鉴权播放：家族成员 200，局外人 404
    $playOk = http('GET', '/archives/voice-notes/' . $noteId . '/play');
    check($playOk['status'] === 200 && str_starts_with($playOk['body'], 'RIFF'), '授权家族成员应可播放语音附注');

    login($outsiderEmail, $pass);
    $playDeny = http('GET', '/archives/voice-notes/' . $noteId . '/play');
    check($playDeny['status'] === 404, '未授权用户访问语音附注应返回 404，实际 ' . $playDeny['status']);
});

test('模块C：中国亲属称谓推算算法与交互世系图 JSON 鉴权', function (): void {
    $persons = [
        ['id' => 1, 'name' => '我', 'gender' => 'male'],
        ['id' => 2, 'name' => '父', 'gender' => 'male'],
        ['id' => 3, 'name' => '母', 'gender' => 'female'],
        ['id' => 4, 'name' => '爷', 'gender' => 'male'],
        ['id' => 5, 'name' => '奶', 'gender' => 'female'],
        ['id' => 6, 'name' => '外公', 'gender' => 'male'],
        ['id' => 7, 'name' => '外婆', 'gender' => 'female'],
        ['id' => 8, 'name' => '叔', 'gender' => 'male'],
        ['id' => 9, 'name' => '姑', 'gender' => 'female'],
        ['id' => 10, 'name' => '舅', 'gender' => 'male'],
        ['id' => 11, 'name' => '堂弟', 'gender' => 'male'],
        ['id' => 12, 'name' => '表妹', 'gender' => 'female'],
        ['id' => 13, 'name' => '妻', 'gender' => 'female'],
        ['id' => 14, 'name' => '子', 'gender' => 'male'],
    ];
    $rels = [
        ['person_a_id' => 2, 'person_b_id' => 1, 'relationship_type' => 'parent', 'status' => 'confirmed'],
        ['person_a_id' => 3, 'person_b_id' => 1, 'relationship_type' => 'parent', 'status' => 'confirmed'],
        ['person_a_id' => 4, 'person_b_id' => 2, 'relationship_type' => 'parent', 'status' => 'confirmed'],
        ['person_a_id' => 5, 'person_b_id' => 2, 'relationship_type' => 'parent', 'status' => 'confirmed'],
        ['person_a_id' => 6, 'person_b_id' => 3, 'relationship_type' => 'parent', 'status' => 'confirmed'],
        ['person_a_id' => 7, 'person_b_id' => 3, 'relationship_type' => 'parent', 'status' => 'confirmed'],
        ['person_a_id' => 2, 'person_b_id' => 8, 'relationship_type' => 'sibling', 'status' => 'confirmed'],
        ['person_a_id' => 2, 'person_b_id' => 9, 'relationship_type' => 'sibling', 'status' => 'confirmed'],
        ['person_a_id' => 3, 'person_b_id' => 10, 'relationship_type' => 'sibling', 'status' => 'confirmed'],
        ['person_a_id' => 8, 'person_b_id' => 11, 'relationship_type' => 'parent', 'status' => 'confirmed'],
        ['person_a_id' => 10, 'person_b_id' => 12, 'relationship_type' => 'parent', 'status' => 'confirmed'],
        ['person_a_id' => 1, 'person_b_id' => 13, 'relationship_type' => 'spouse', 'status' => 'confirmed'],
        ['person_a_id' => 1, 'person_b_id' => 14, 'relationship_type' => 'parent', 'status' => 'confirmed'],
    ];

    $k = KinshipService::computeFromFocus(1, $persons, $rels);
    check($k[1]['term'] === '本人' && $k[1]['generation'] === 0, '本人称谓异常');
    check($k[2]['term'] === '父亲' && $k[2]['generation'] === -1, '父亲称谓异常：' . $k[2]['term']);
    check($k[3]['term'] === '母亲' && $k[3]['generation'] === -1, '母亲称谓异常：' . $k[3]['term']);
    check($k[4]['term'] === '祖父' && $k[4]['generation'] === -2, '祖父称谓异常：' . $k[4]['term']);
    check($k[5]['term'] === '祖母' && $k[5]['generation'] === -2, '祖母称谓异常：' . $k[5]['term']);
    check($k[6]['term'] === '外祖父' && $k[6]['generation'] === -2, '外祖父称谓异常：' . $k[6]['term']);
    check($k[7]['term'] === '外祖母' && $k[7]['generation'] === -2, '外祖母称谓异常：' . $k[7]['term']);
    check($k[8]['term'] === '伯父/叔父', '伯父/叔父称谓异常：' . $k[8]['term']);
    check($k[9]['term'] === '姑母', '姑母称谓异常：' . $k[9]['term']);
    check($k[10]['term'] === '舅父', '舅父称谓异常：' . $k[10]['term']);
    check($k[11]['term'] === '堂兄弟' && $k[11]['generation'] === 0, '堂兄弟称谓异常：' . $k[11]['term']);
    check($k[12]['term'] === '表姐妹' && $k[12]['generation'] === 0, '表姐妹称谓异常：' . $k[12]['term']);
    check($k[13]['term'] === '妻子' && $k[13]['generation'] === 0, '妻子称谓异常：' . $k[13]['term']);
    check($k[14]['term'] === '儿子' && $k[14]['generation'] === 1, '儿子称谓异常：' . $k[14]['term']);

    // HTTP JSON 动态视角切换接口与权限测试
    $ownerEmail = 'mod-c-owner-' . bin2hex(random_bytes(4)) . '@example.com';
    $outEmail = 'mod-c-out-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'ModCPass1234';
    $ownerId = User::create($ownerEmail, $pass, '谱系主');
    User::create($outEmail, $pass, '非成员');
    $owner = User::find($ownerId);
    check($owner !== null, '应找到谱系主');

    $famId = FamilyService::create($owner, '世系测试族', 'kin-fam-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $pFather = FamilyPersonService::create($owner, $famId, ['name' => '张父', 'gender' => 'male', 'is_deceased' => 1, 'privacy' => 'family']);
    $pSon = FamilyPersonService::create($owner, $famId, ['name' => '张子', 'gender' => 'male', 'privacy' => 'private']);
    $relId = GenealogyService::submit($owner, $famId, $pFather, $pSon, 'parent');
    GenealogyService::review($owner, $famId, $relId, 'confirmed');

    login($ownerEmail, $pass);
    $graphResp = http('GET', '/families/' . $famId . '/genealogy/graph?focus=' . $pSon);
    check($graphResp['status'] === 200, '世系 JSON 接口应返回 200');
    $json = json_decode($graphResp['body'], true);
    check(is_array($json) && (int) ($json['focus_id'] ?? 0) === $pSon, 'JSON 应包含正确 focus_id');
    check(($json['kinship'][(string) $pFather]['term'] ?? '') === '父亲', '以儿子视角看父亲应返回“父亲”');

    login($outEmail, $pass);
    $denyResp = http('GET', '/families/' . $famId . '/genealogy/graph?focus=' . $pSon);
    check($denyResp['status'] === 404, '局外人访问私密家族世系 JSON 应返回 404');
});

test('模块D：AI 事实一键入轴幂等、多家书批量建单与家族年度记忆年记归档', function (): void {
    $ownerEmail = 'mod-d-owner-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'ModDPass1234';
    $ownerId = User::create($ownerEmail, $pass, '工坊主');
    $owner = User::find($ownerId);
    check($owner !== null, '应找到工坊主');

    $famId = FamilyService::create($owner, '年记测试族', 'chron-fam-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);

    // 插入一条未确认候选事实，校验禁止直接入轴
    $factId = Db::insert('memory_facts', [
        'family_id' => $famId,
        'fact_type' => 'event',
        'fact_content' => '1988年5月12日 全家从苏州迁至南京定居。',
        'source_type' => 'ai_extraction',
        'fact_kind' => 'ai_inferred',
        'confidence' => 0.85,
        'verification_status' => 'pending',
        'review_status' => 'pending',
        'submitted_by' => $ownerId,
    ]);

    $blocked = false;
    try {
        AiWorkflowService::promoteFactToTimeline($owner, $factId);
    } catch (HttpException $e) {
        $blocked = $e->getStatusCode() === 422;
    }
    check($blocked, '未经人工确认的候选事实禁止写入时间轴');

    // 人工确认后一键入轴，且重复调用保持幂等
    AiWorkflowService::reviewFact($owner, $factId, 'confirmed');
    $eventId1 = AiWorkflowService::promoteFactToTimeline($owner, $factId);
    $eventId2 = AiWorkflowService::promoteFactToTimeline($owner, $factId);
    check($eventId1 > 0 && $eventId1 === $eventId2, '同一事实重复入轴应幂等返回同一事件 ID');
    $evRow = Db::fetch('SELECT event_date, title FROM family_events WHERE id = ?', [$eventId1]);
    check($evRow !== null && (string) $evRow['event_date'] === '1988-05-12', '应自动解析文本中的日期 1988-05-12');

    // HTTP 批量建单（两封家书以 --- 分隔）
    login($ownerEmail, $pass);
    $tok = csrf_token('/families/' . $famId . '/ai');
    $batchPost = http('POST', '/families/' . $famId . '/ai/batch-workflows', [
        '_token' => $tok,
        'type' => 'extract_facts',
        'bulk_text' => "第一封家书：1965年春考入中学。\n---\n第二封家书：1972年秋回乡探亲。",
    ], [], false);
    check($batchPost['status'] === 302, '批量建单应 302 重定向');
    $wfCount = (int) Db::value('SELECT COUNT(*) FROM ai_workflows WHERE family_id = ?', [$famId]);
    check($wfCount === 2, '两段 --- 分隔的家书应批量建立 2 个 AI 任务，实际 ' . $wfCount);

    // 家族年度记忆年记页面与一键归档
    $year = (int) date('Y');
    $chronPage = http('GET', '/families/' . $famId . '/chronicle?year=' . $year);
    check($chronPage['status'] === 200 && str_contains($chronPage['body'], '年度回顾'), '家族年记页面应正常渲染');

    $archiveId = FamilyAnnualChronicleService::archiveChronicle($owner, $famId, $year);
    check($archiveId > 0, '年度记忆年记应可永久归档到数字档案馆');
    $arch = Db::fetch('SELECT title, archive_type FROM archives WHERE id = ?', [$archiveId]);
    check($arch !== null && str_contains((string) $arch['title'], '年度家族记忆年记'), '归档档案标题应包含年度家族记忆年记');
});

test('模块E：专项服务样例展示、书面报价更新与客户透明确认流转', function (): void {
    $userEmail = 'mod-e-user-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'ModEPass1234';
    $uid = User::create($userEmail, $pass, '委托家属');

    $reqId = ServiceRequest::create($uid, null, '委托家属', '13800001111', 'photo_restore', '修复两张老照片');
    $admin = User::findByEmail('admin@example.com');
    check($admin !== null, '演示管理员不存在');

    // 管理员出具书面报价
    ServiceRequest::updateProgress($reqId, 'contacted', 'quoted', 18000, '2 张修复含高清原图，3 个工作日出样', null, (int) $admin['id']);

    login($userEmail, $pass);
    $svcPage = http('GET', '/services');
    check($svcPage['status'] === 200 && str_contains($svcPage['body'], '交付样例'), '服务页应展示交付样例对比');
    check(str_contains($svcPage['body'], '确认书面报价'), '服务页应展示待确认书面报价按钮');

    // 客户确认报价 -> 自动进入 in_progress
    $confirm1 = http('POST', '/services/requests/' . $reqId . '/confirm', [
        '_token' => csrf_token('/services'),
    ], [], false);
    check($confirm1['status'] === 302, '确认书面报价应重定向');
    $row1 = ServiceRequest::find($reqId);
    check($row1 !== null && (string) $row1['delivery_stage'] === 'in_progress' && !empty($row1['customer_confirmed_at']), '确认报价后阶段应流转至 in_progress');

    // 管理员上传样稿说明 -> 客户确认验收 -> completed
    ServiceRequest::updateProgress($reqId, 'contacted', 'sample_ready', 18000, '2 张修复含高清原图', '样稿已发送至预留邮箱，请验收', (int) $admin['id']);
    $confirm2 = http('POST', '/services/requests/' . $reqId . '/confirm', [
        '_token' => csrf_token('/services'),
    ], [], false);
    check($confirm2['status'] === 302, '确认样稿验收应重定向');
    $row2 = ServiceRequest::find($reqId);
    check($row2 !== null && (string) $row2['delivery_stage'] === 'completed', '确认样稿后阶段应流转至 completed');
});

test('模块F：邮箱验证令牌哈希落库一次性消费与微信绑定解绑', function (): void {
    $email = 'mod-f-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'ModFPass1234';
    $uid = User::create($email, $pass, '验证用户');
    $user = User::find($uid);
    check($user !== null && empty($user['email_verified_at']), '新账号初始应未验证邮箱');

    $issued = EmailVerificationService::issue($user);
    check(strlen($issued['token']) === 64, '应签发 64 位十六进制验证令牌');

    // 数据库中只保存 SHA-256 哈希，绝不保存明文
    $hashCount = (int) Db::value('SELECT COUNT(*) FROM email_verifications WHERE token_hash = ?', [hash('sha256', $issued['token'])]);
    check($hashCount === 1, 'email_verifications 应保存 token_hash');
    $rawLeak = (int) Db::value('SELECT COUNT(*) FROM email_verifications WHERE token_hash = ?', [$issued['token']]);
    check($rawLeak === 0, '数据库不得保存明文验证令牌');

    // 通过 HTTP 消费一次性验证链接（不自动跟随重定向）
    reset_session();
    $resp = http('GET', '/verify-email/' . $issued['token'], null, [], false);
    check($resp['status'] === 302, '访问验证链接应 302 重定向，实际 ' . $resp['status']);
    $after = User::find($uid);
    check($after !== null && !empty($after['email_verified_at']), '验证成功后 users.email_verified_at 应已写入');

    // 重放同一令牌必须失败
    check(EmailVerificationService::verify($issued['token']) === null, '已消费的邮箱验证令牌禁止重放');

    // 微信绑定状态展示与安全解绑
    Db::insert('wx_identities', [
        'user_id' => $uid,
        'openid' => 'wx-test-openid-' . bin2hex(random_bytes(4)),
        'provider' => 'miniapp',
    ]);
    login($email, $pass);
    $secPage = http('GET', '/account?tab=security');
    check($secPage['status'] === 200 && str_contains($secPage['body'], '解除微信绑定'), '账号安全页应展示已绑定微信及解绑按钮');

    $unbind = http('POST', '/account/wechat/unbind', [
        '_token' => csrf_token('/account?tab=security'),
    ], [], false);
    check($unbind['status'] === 302, '解绑微信应重定向');
    $left = (int) Db::value('SELECT COUNT(*) FROM wx_identities WHERE user_id = ?', [$uid]);
    check($left === 0, '解绑后 wx_identities 应清零');
});

test('模块G：运维治理台（对账与文件审批）与机构管理后台权限及流程', function (): void {
    // 非管理员访问应 403
    $normEmail = 'mod-g-user-' . bin2hex(random_bytes(4)) . '@example.com';
    $normPass = 'ModGPass1234';
    $normUid = User::create($normEmail, $normPass, '普通用户');
    $normUser = User::find($normUid);
    check($normUser !== null, '应找到普通用户');
    login($normEmail, $normPass);
    check(http('GET', '/admin/governance')['status'] === 403, '普通用户访问运维治理台必须 403');
    check(http('GET', '/admin/institutions')['status'] === 403, '普通用户访问机构管理后台必须 403');

    // 管理员登录操作治理台
    login('admin@example.com', 'TestAdmin@123');

    // 构造一条待对账 Provider 请求
    $bKey = 'modg-' . bin2hex(random_bytes(8));
    $pr = ProviderRequestRegistry::start($bKey, 'mock-provider', 'text');
    ProviderRequestRegistry::transition((string) $pr['request_id'], ProviderRequestRegistry::SENT_UNKNOWN, [], 'test', 'timeout');

    $govPage = http('GET', '/admin/governance');
    check($govPage['status'] === 200 && str_contains($govPage['body'], (string) $pr['request_id']), '治理台应展示待人工对账的 Provider 请求');

    // Web 提交人工对账
    $rec = http('POST', '/admin/governance/provider-requests/' . urlencode((string) $pr['request_id']) . '/reconcile', [
        '_token' => csrf_token('/admin/governance'),
        'to' => 'SUCCEEDED',
        'reason' => '人工核对上游账单确认成功',
    ], [], false);
    check($rec['status'] === 302, '提交对账应重定向');
    check(ProviderRequestRegistry::current((string) $pr['request_id']) === ProviderRequestRegistry::SUCCEEDED, '对账后状态应为 SUCCEEDED');

    // Web 签发并撤销文件资产一次性审批令牌
    $dummySha = hash('sha256', 'dummy-file-' . bin2hex(random_bytes(4)));
    $dummyPath = 'uploads/test-gov-' . bin2hex(random_bytes(4)) . '.jpg';
    $issueResp = http('POST', '/admin/governance/file-approvals', [
        '_token' => csrf_token('/admin/governance'),
        'file_path' => $dummyPath,
        'sha256' => $dummySha,
        'operation' => 'quarantine',
        'ttl_seconds' => '1800',
        'reason' => '治理台测试签发',
    ], [], false);
    check($issueResp['status'] === 302, '签发文件审批令牌应重定向');
    $apRow = Db::fetch('SELECT token_hash, status FROM file_asset_approvals WHERE file_path = ? ORDER BY id DESC LIMIT 1', [$dummyPath]);
    check($apRow !== null && (string) $apRow['status'] === 'ACTIVE', '审批令牌应落库且状态为 ACTIVE');

    $revResp = http('POST', '/admin/governance/file-approvals/revoke', [
        '_token' => csrf_token('/admin/governance'),
        'token_hash' => (string) $apRow['token_hash'],
        'reason' => '治理台测试撤销',
    ], [], false);
    check($revResp['status'] === 302, '撤销审批令牌应重定向');
    $apAfter = Db::fetch('SELECT status FROM file_asset_approvals WHERE token_hash = ? LIMIT 1', [(string) $apRow['token_hash']]);
    check($apAfter !== null && (string) $apAfter['status'] === 'REVOKED', '撤销后令牌状态应变为 REVOKED');

    // 机构管理后台：创建机构 -> 显式挂载家族 -> 解除挂载
    $famId = FamilyService::create($normUser, '机构挂载测试族', 'inst-fam-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $instSlug = 'qingsong-' . bin2hex(random_bytes(4));
    $instPage = http('GET', '/admin/institutions');
    check($instPage['status'] === 200, '管理员访问机构管理页应返回 200');

    $createInst = http('POST', '/admin/institutions', [
        '_token' => csrf_token('/admin/institutions'),
        'name' => '青松测试纪念园',
        'slug' => $instSlug,
        'contact' => '010-88886666',
    ], [], false);
    check($createInst['status'] === 302, '创建机构应重定向');
    $instRow = Db::fetch('SELECT id FROM institutions WHERE slug = ? LIMIT 1', [$instSlug]);
    check($instRow !== null, '新建机构应落库');
    $instId = (int) $instRow['id'];

    $attach = http('POST', '/admin/institutions/' . $instId . '/families', [
        '_token' => csrf_token('/admin/institutions'),
        'family_id' => (string) $famId,
    ], [], false);
    check($attach['status'] === 302, '挂载家族应重定向');
    $bound = InstitutionService::institutionOfFamily($famId);
    check($bound !== null && (int) $bound['id'] === $instId, '家族应已显式关联到机构');

    $detach = http('POST', '/admin/institutions/' . $instId . '/families/detach', [
        '_token' => csrf_token('/admin/institutions'),
        'family_id' => (string) $famId,
    ], [], false);
    check($detach['status'] === 302, '解除家族关联应重定向');
    check(InstitutionService::institutionOfFamily($famId) === null, '解除后家族应无机构归属');

    reset_session();
});
