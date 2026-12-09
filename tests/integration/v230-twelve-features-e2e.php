<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Storage;
use App\Models\Memorial;
use App\Models\User;
use App\Models\Verification;
use App\Services\ArchiveService;
use App\Services\Backup\S3SyncClient;
use App\Services\DualApprovalService;
use App\Services\ExhibitionService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\GenealogyService;
use App\Services\GenealogyTransferService;
use App\Services\HeirloomService;
use App\Services\MemorialService;
use App\Services\MigrationMapService;
use App\Services\TimeCapsuleService;
use App\Services\VerificationSecurityService;

/**
 * v2.3.0 全部 12 项深度增强能力端到端集成测试：
 * 1. 适老化大字模式 + 语音朗读按钮 + PWA manifest/sw.js
 * 2. 家族记忆统一全文检索（含跨模块筛选与权限隔离）
 * 3. 离线家族迁徙足迹与祖籍地脉图（SVG + 省市坐标）
 * 4. GEDCOM 5.5.1 双向导入导出 + CSV 批量导入（预览/重名/正式提交）
 * 5. 传家宝老物件数字器物馆
 * 6. 时间胶囊（未到期严格封存、到期自动拆封、发信人撤回）
 * 7. 数字展馆沉浸式章节策展 + 访问口令保护 + 原生二维码展签
 * 8. 逝者身份核验证件防挪用水印 + 结案满期定时脱敏清理
 * 9. 家族高敏操作双人共审护栏（严禁自审，双人复核原子生效）
 * 10. 纯 PHP 原生异地加密备份同步（AWS SigV4 + AES-256-GCM + 治理台日志）
 * 11. /api/v1 移动端与微信小程序对齐接口全链路校验
 */

test('v2.3.0-1：适老化大字切换、语音朗读入口与 PWA 清单/ServiceWorker', function (): void {
    reset_session();
    $home = http('GET', '/');
    check($home['status'] === 200, '首页应返回 200');
    check_contains($home['body'], 'manifest.json', '页面应声明 PWA manifest');
    check_contains($home['body'], 'data-elder-toggle', '导航栏应包含适老化大字模式切换按钮');

    $manifest = http('GET', '/manifest.json');
    check($manifest['status'] === 200, '/manifest.json 应可访问');
    $mf = json_decode($manifest['body'], true);
    check(is_array($mf) && ($mf['short_name'] ?? '') === '云叙台', 'manifest.json 内容格式正确');

    $sw = http('GET', '/sw.js');
    check($sw['status'] === 200 && str_contains($sw['body'], 'NEVER_CACHE_PREFIXES'), '/sw.js 应声明不缓存私密路径');

    $mem = http('GET', '/m/zhang-mingyuan');
    check($mem['status'] === 200 && str_contains($mem['body'], 'data-tts-btn'), '纪念馆生平页应包含语音朗读按钮');
});

test('v2.3.0-2&3：家族统一全文检索、权限隔离与离线迁徙足迹地脉图', function (): void {
    $ownerEmail = 'v230-s-owner-' . bin2hex(random_bytes(4)) . '@example.com';
    $outEmail = 'v230-s-out-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'V230Pass1234';
    $ownerId = User::create($ownerEmail, $pass, '检索主');
    User::create($outEmail, $pass, '局外人');
    $owner = User::find($ownerId);
    check($owner !== null, '应找到检索主');

    $famId = FamilyService::create($owner, '江南迁徙张氏', 'mig-fam-' . bin2hex(random_bytes(4)), [
        'origin_place' => '山西洪洞',
        'privacy' => 'private',
    ]);
    $pId = FamilyPersonService::create($owner, $famId, [
        'name' => '张明清',
        'gender' => 'male',
        'birth_date' => '1932-04-10',
        'birth_place' => '江苏苏州',
        'death_date' => '2008-10-01',
        'death_place' => '江苏南京',
        'is_deceased' => 1,
        'privacy' => 'family',
    ]);
    ArchiveService::create($owner, $famId, [
        'title' => '苏州老宅契纸扫描件',
        'archive_type' => 'document',
        'event_date' => '1954-06-01',
        'location' => '江苏苏州',
        'privacy' => 'family',
    ]);
    FamilyTimelineService::create($owner, $famId, [
        'title' => '举家迁居南京鼓楼',
        'event_date' => '1975-09-01',
        'location' => '江苏南京',
        'privacy' => 'family',
        'person_ids' => [$pId],
    ]);
    HeirloomService::create($owner, $famId, [
        'name' => '苏州旧铜镇纸',
        'era_label' => '民国',
        'material' => '黄铜',
        'current_custodian' => '长房',
    ]);

    // 统一全文检索：命中人物/档案/器物，局外人 404
    login($ownerEmail, $pass);
    $searchPage = http('GET', '/families/' . $famId . '/search?q=' . rawurlencode('苏州'));
    check($searchPage['status'] === 200, '检索页应返回 200');
    check_contains($searchPage['body'], '张明清', '应命中出生地在苏州的人物');
    check_contains($searchPage['body'], '苏州老宅契纸扫描件', '应命中标题含苏州的档案');
    check_contains($searchPage['body'], '苏州旧铜镇纸', '应命中传家宝器物');

    // 离线迁徙足迹图
    $map = MigrationMapService::build($owner, $famId);
    check(count($map['nodes']) >= 3, '应至少解析出洪洞、苏州、南京 3 处节点，实际 ' . count($map['nodes']));
    check(count($map['routes']) >= 2, '应串联至少 2 段迁徙路线');
    check_contains($map['svg'], '<svg', '应生成离线 SVG 迁徙图');
    check_contains($map['svg'], '洪洞', 'SVG 应标注祖籍洪洞');
    $mapPage = http('GET', '/families/' . $famId . '/migration-map');
    check($mapPage['status'] === 200 && str_contains($mapPage['body'], '迁徙足迹与祖籍图'), '迁徙图页面应正常渲染');

    login($outEmail, $pass);
    check(http('GET', '/families/' . $famId . '/search?q=' . rawurlencode('苏州'))['status'] === 404, '局外人访问私密家族检索应返回 404');
    check(http('GET', '/families/' . $famId . '/migration-map')['status'] === 404, '局外人访问私密家族迁徙图应返回 404');
});

test('v2.3.0-4：GEDCOM 5.5.1 双向导入导出与 CSV 批量导入预览/入库', function (): void {
    $email = 'v230-ged-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'V230Pass1234';
    $uid = User::create($email, $pass, '修谱人');
    $user = User::find($uid);
    check($user !== null, '应找到修谱人');

    $famId = FamilyService::create($user, 'GEDCOM 测试族', 'ged-fam-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $pA = FamilyPersonService::create($user, $famId, ['name' => '周先祖', 'gender' => 'male', 'birth_date' => '1920-01-15', 'death_date' => '1995-08-20', 'is_deceased' => 1, 'privacy' => 'family']);
    $pB = FamilyPersonService::create($user, $famId, ['name' => '周长子', 'gender' => 'male', 'birth_date' => '1950-05-01', 'privacy' => 'private']);
    $relId = GenealogyService::submit($user, $famId, $pA, $pB, 'parent');
    GenealogyService::review($user, $famId, $relId, 'confirmed');

    // 导出 GEDCOM
    login($email, $pass);
    $gedResp = http('GET', '/families/' . $famId . '/genealogy/export.ged');
    check($gedResp['status'] === 200, '导出 GEDCOM 应返回 200');
    check_contains($gedResp['body'], '0 HEAD', 'GEDCOM 应包含 HEAD');
    check_contains($gedResp['body'], '1 NAME 周先祖', 'GEDCOM 应包含人物姓名');
    check_contains($gedResp['body'], '0 @F1@ FAM', 'GEDCOM 应包含已确认关系 FAM 块');
    check_contains($gedResp['body'], '0 TRLR', 'GEDCOM 应以 TRLR 结尾');

    // GEDCOM 导入预览（重名提示且不落库）与正式导入到新家族
    $fam2 = FamilyService::create($user, 'GEDCOM 导入目标族', 'ged-fam2-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $dry = GenealogyTransferService::importGedcom($user, $fam2, $gedResp['body'], true);
    check($dry['dry_run'] === true && (int) $dry['person_count'] === 2 && (int) $dry['imported_persons'] === 0, 'GEDCOM 预览不应落库');

    $imp = GenealogyTransferService::importGedcom($user, $fam2, $gedResp['body'], false);
    check((int) $imp['imported_persons'] === 2 && (int) $imp['imported_relations'] === 1, 'GEDCOM 应导入 2 位人物与 1 条待审核关系');

    // CSV 批量导入（含父子、配偶与在世私密强制）
    $csv = "姓名,性别,出生日期,逝世日期,出生地,是否在世,父亲姓名,母亲姓名,配偶姓名,简介\n"
        . "林祖父,男,1918-02-01,1992-03-04,福建福州,否,,,,教书先生\n"
        . "林祖母,女,1921-06-12,2001-09-10,福建福州,否,,,林祖父,贤惠持家\n"
        . "林小孙,男,1998-07-08,,福建厦门,是,林祖父,林祖母,,在世晚辈\n";
    $csvDry = GenealogyTransferService::importCsv($user, $fam2, $csv, true);
    check((int) $csvDry['person_count'] === 3 && (int) $csvDry['imported_persons'] === 0, 'CSV 预览应解析 3 行且不落库');

    $csvCommit = GenealogyTransferService::importCsv($user, $fam2, $csv, false);
    check((int) $csvCommit['imported_persons'] === 3 && (int) $csvCommit['imported_relations'] >= 2, 'CSV 导入应写入人物并提交关系');
    $livingRow = Db::fetch('SELECT privacy FROM family_persons WHERE family_id = ? AND name = ? LIMIT 1', [$fam2, '林小孙']);
    check($livingRow !== null && (string) $livingRow['privacy'] === 'private', 'CSV 导入的在世人物必须强制设为 private');
});

test('v2.3.0-5&6&7：器物馆、时间胶囊封存解封与沉浸式口令展馆', function (): void {
    $email = 'v230-hce-' . bin2hex(random_bytes(4)) . '@example.com';
    $member2Email = 'v230-hce-m2-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'V230Pass1234';
    $uid = User::create($email, $pass, '策展馆主');
    $uid2 = User::create($member2Email, $pass, '家族成员乙');
    $user = User::find($uid);
    $user2 = User::find($uid2);
    check($user !== null && $user2 !== null, '应找到测试用户');

    $famId = FamilyService::create($user, '传承测试族', 'hce-fam-' . bin2hex(random_bytes(4)), ['privacy' => 'public']);
    Db::insert('family_members', ['family_id' => $famId, 'user_id' => $uid2, 'role' => 'member', 'status' => 'active']);

    // 5. 传家宝器物馆
    login($email, $pass);
    $hTok = csrf_token('/families/' . $famId . '/heirlooms');
    $hResp = http('POST', '/families/' . $famId . '/heirlooms', [
        '_token' => $hTok,
        'name' => '1958 年机械怀表',
        'era_label' => '1950年代',
        'material' => '精钢',
        'current_custodian' => '二叔',
        'story' => '外公工作三十年的纪念品',
    ], [], false);
    check($hResp['status'] === 302, '登记传家宝应重定向');
    $hList = HeirloomService::listForFamily($user, $famId);
    check(count($hList) === 1 && $hList[0]['name'] === '1958 年机械怀表', '应查到新增的传家宝');

    // 6. 时间胶囊：未到期绝不泄露正文，到期后自动拆封，非发信人禁止撤回
    $secretCapsuleBody = '这是十年后才可见的私密嘱托-' . bin2hex(random_bytes(4));
    $capId = TimeCapsuleService::create($user, $famId, [
        'title' => '给未来家人的信',
        'recipient_label' => '全体后辈',
        'content' => $secretCapsuleBody,
        'unlock_date' => date('Y-m-d', strtotime('+365 days')),
    ]);

    $capPage = http('GET', '/families/' . $famId . '/capsules');
    check($capPage['status'] === 200 && str_contains($capPage['body'], '给未来家人的信'), '时间胶囊页应展示标题');
    check_not_contains($capPage['body'], $secretCapsuleBody, '未到期的时间胶囊绝不得在页面吐出正文');

    // 其他成员不能撤回他人胶囊
    $revokeBlocked = false;
    try {
        TimeCapsuleService::revoke($user2, $famId, $capId);
    } catch (HttpException $e) {
        $revokeBlocked = $e->getStatusCode() === 403;
    }
    check($revokeBlocked, '非发信人禁止撤回他人时间胶囊');

    // 模拟到达开启日后自动解封
    $unlockedList = TimeCapsuleService::listForFamily($user2, $famId, date('Y-m-d H:i:s', strtotime('+400 days')));
    check(count($unlockedList) === 1 && $unlockedList[0]['status'] === 'unlocked' && $unlockedList[0]['content'] === $secretCapsuleBody, '到期后应自动解封并向家族成员展示正文');

    // 7. 沉浸式章节展馆 + 口令分享 + 原生二维码展签
    $exhId = ExhibitionService::create($user, $famId, [
        'title' => '铁路岁月五十年',
        'description' => '专题回顾展',
        'privacy' => 'public',
    ]);
    $chapterSecret = '第一章独有叙事内容-' . bin2hex(random_bytes(4));
    ExhibitionService::addChapter($user, $exhId, [
        'title' => '北上启程',
        'subtitle' => '1958 — 1970',
        'body' => $chapterSecret,
        'narration' => '欢迎收听第一章导览。',
    ]);
    ExhibitionService::publish($user, $exhId);
    $share = ExhibitionService::createShareLink($user, $exhId, 'family2026');
    check($share['has_passcode'] === true && strlen($share['token']) === 48, '应生成带口令的分享链接');

    reset_session();
    $lockedView = http('GET', '/exhibitions/share/' . $share['token']);
    check($lockedView['status'] === 200 && str_contains($lockedView['body'], '本展馆设有观展口令'), '带口令的展馆未解锁前应显示口令门禁');
    check_not_contains($lockedView['body'], $chapterSecret, '未输入口令绝不得泄露展馆章节内容');

    $unlockTok = csrf_token('/exhibitions/share/' . $share['token']);
    $unlockResp = http('POST', '/exhibitions/share/' . $share['token'] . '/unlock', [
        '_token' => $unlockTok,
        'passcode' => 'family2026',
    ]);
    check($unlockResp['status'] === 200 && str_contains($unlockResp['body'], $chapterSecret), '输入正确口令后应解锁展示完整章节');

    $qrResp = http('GET', '/exhibitions/share/' . $share['token'] . '/qr.svg');
    check($qrResp['status'] === 200 && str_contains($qrResp['body'], '<svg'), '展馆二维码展签应返回原生 SVG');
});

test('v2.3.0-8&9&10：证件水印与脱敏清理、高敏操作双人共审及异地加密备份同步', function (): void {
    // 8. 证件水印与定时脱敏
    $tmpPng = sys_get_temp_dir() . '/yxt-proof-' . bin2hex(random_bytes(4)) . '.png';
    $im = imagecreatetruecolor(320, 180);
    $bg = imagecolorallocate($im, 245, 240, 230);
    imagefilledrectangle($im, 0, 0, 319, 179, $bg);
    imagepng($im, $tmpPng);
    imagedestroy($im);

    $beforeSha = (string) hash_file('sha256', $tmpPng);
    $wmOk = VerificationSecurityService::applyWatermark($tmpPng, 'image/png');
    $afterSha = (string) hash_file('sha256', $tmpPng);
    check($wmOk && $beforeSha !== $afterSha, '防挪用水印应成功修改核验图并保持合法 PNG');

    // 将水印后的测试证件放入 storage/verifications 并模拟 45 天前已结案
    $relProof = 'test-purge-' . bin2hex(random_bytes(4)) . '.png';
    $destProof = Storage::verificationPath($relProof);
    @mkdir(dirname($destProof), 0750, true);
    copy($tmpPng, $destProof);
    @unlink($tmpPng);

    $ownerEmail = 'v230-sec-owner-' . bin2hex(random_bytes(4)) . '@example.com';
    $admin2Email = 'v230-sec-adm2-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'V230Pass1234';
    $uid1 = User::create($ownerEmail, $pass, '家族负责人');
    $uid2 = User::create($admin2Email, $pass, '第二管理员');
    $u1 = User::find($uid1);
    $u2 = User::find($uid2);
    check($u1 !== null && $u2 !== null, '应找到测试用户');

    $memId = MemorialService::create([
        'full_name' => '证件脱敏测试先人',
        'gender' => 'male',
        'birth_date' => '1930-01-01',
        'death_date' => '2015-01-01',
        'birth_place' => '', 'death_place' => '', 'bio' => '',
        'title' => '纪念脱敏测试先人', 'summary' => '', 'visibility' => 'private',
        'slug' => 'purge-m-' . bin2hex(random_bytes(4)),
    ], $uid1);
    $vid = Verification::create([
        'memorial_id' => $memId,
        'submitted_by' => $uid1,
        'method' => 'death_certificate',
        'statement' => '直系亲属提交核验材料用于测试满期自动脱敏清理流程。',
        'document_path' => $relProof,
        'document_name' => 'proof.png',
        'document_mime' => 'image/png',
        'document_size' => (int) filesize($destProof),
    ]);
    Db::update('memorial_verifications', [
        'status' => 'approved',
        'reviewed_at' => date('Y-m-d H:i:s', time() - 45 * 86400),
        'watermarked' => 1,
    ], 'id = ?', [$vid]);

    $purgeRes = VerificationSecurityService::purgeExpiredProofs(30, false);
    check($purgeRes['purged'] >= 1 && !is_file($destProof), '超过 30 天的已结案核验证件原图应被清理');
    $vRow = Db::fetch('SELECT document_path, proof_sha256, proof_purged_at FROM memorial_verifications WHERE id = ?', [$vid]);
    check($vRow !== null && $vRow['document_path'] === null && strlen((string) $vRow['proof_sha256']) === 64 && !empty($vRow['proof_purged_at']), '清理后应保留 proof_sha256 与 proof_purged_at');

    // 9. 高敏操作双人共审护栏
    $famId = FamilyService::create($u1, '双人共审测试族', 'dual-fam-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    Db::insert('family_members', ['family_id' => $famId, 'user_id' => $uid2, 'role' => 'admin', 'status' => 'active']);
    DualApprovalService::setEnabled($u1, $famId, true);

    $apId = DualApprovalService::propose($u1, $famId, 'family.privacy_change', 'family', $famId, ['privacy' => 'public'], '经家族商议转为公开家族');

    // 发起人自审必须 403
    $selfBlocked = false;
    try {
        DualApprovalService::review($u1, $famId, $apId, true, '试图自己通过');
    } catch (HttpException $e) {
        $selfBlocked = $e->getStatusCode() === 403;
    }
    check($selfBlocked, '发起人绝不能审批自己的高敏操作提案');

    // 第二管理员复核通过 -> 原子执行变更
    $rev = DualApprovalService::review($u2, $famId, $apId, true, '已核对同意');
    check($rev['status'] === 'executed', '第二管理员同意后应标记为 executed');
    $famAfter = FamilyService::find($famId);
    check($famAfter !== null && (string) $famAfter['privacy'] === 'public', '高敏变更应在双人共审通过后生效');

    // 10. 异地加密备份同步（AWS SigV4 + AES-256-GCM + dry-run 日志）
    $headers = S3SyncClient::buildSignedHeaders('PUT', 's3.example.com', '/bucket/test.tar.gz', hash('sha256', 'abc'), 'AKTEST', 'SKTEST', 'cn-hangzhou');
    check(str_starts_with($headers['Authorization'], 'AWS4-HMAC-SHA256 Credential=AKTEST/'), '应生成合规 AWS SigV4 签名头');

    $tmpBak = sys_get_temp_dir() . '/yxt-bak-' . bin2hex(random_bytes(4)) . '.tar.gz';
    $bakContent = 'YUNXUTAI-BACKUP-PAYLOAD-' . bin2hex(random_bytes(16));
    file_put_contents($tmpBak, $bakContent);
    $prep = S3SyncClient::preparePayload($tmpBak, 'strong-test-backup-key-2026');
    check($prep['encrypted'] === true && is_file($prep['path']), '配置密钥时应输出 AES-256-GCM 密文');
    $decrypted = S3SyncClient::decryptPayload((string) file_get_contents($prep['path']), 'strong-test-backup-key-2026');
    @unlink($prep['path']);
    check($decrypted === $bakContent, 'AES-256-GCM 密文应可无损还原');

    $syncRes = S3SyncClient::syncFile($tmpBak, ['encryption_key' => 'strong-test-backup-key-2026'], true);
    @unlink($tmpBak);
    check($syncRes['status'] === 'dry_run' && $syncRes['encrypted'] === true && (int) $syncRes['log_id'] > 0, '异地备份同步演练应落盘 backup_sync_logs');
});

test('v2.3.0-11：/api/v1 移动端与微信小程序全量接口对齐验证', function (): void {
    $email = 'v230-api-' . bin2hex(random_bytes(4)) . '@example.com';
    $otherEmail = 'v230-api-o-' . bin2hex(random_bytes(4)) . '@example.com';
    $pass = 'V230Pass1234';
    $uid = User::create($email, $pass, '小程序用户');
    User::create($otherEmail, $pass, '其他小程序用户');
    $user = User::find($uid);
    check($user !== null, '应找到小程序用户');

    $famId = FamilyService::create($user, '小程序测试族', 'mp-fam-' . bin2hex(random_bytes(4)), ['origin_place' => '浙江杭州', 'privacy' => 'private']);
    $p1 = FamilyPersonService::create($user, $famId, ['name' => '陈父', 'gender' => 'male', 'birth_place' => '浙江杭州', 'is_deceased' => 1, 'privacy' => 'family']);
    $p2 = FamilyPersonService::create($user, $famId, ['name' => '陈子', 'gender' => 'male', 'birth_place' => '上海', 'privacy' => 'private']);
    $rid = GenealogyService::submit($user, $famId, $p1, $p2, 'parent');
    GenealogyService::review($user, $famId, $rid, 'confirmed');
    $archId = ArchiveService::create($user, $famId, ['title' => '杭州西湖旧影', 'archive_type' => 'photo', 'privacy' => 'family']);

    $slug = 'mp-mem-' . bin2hex(random_bytes(4));
    $memId = MemorialService::create([
        'full_name' => '小程序先人', 'gender' => 'male', 'birth_date' => '1935-01-01', 'death_date' => '2020-04-05',
        'birth_place' => '', 'death_place' => '', 'bio' => '生平', 'title' => '纪念小程序先人', 'summary' => '',
        'visibility' => 'public', 'slug' => $slug,
    ], $uid);
    Memorial::update($memId, ['status' => 'active', 'visibility' => 'public', 'verification_status' => 'verified']);

    $tokResp = api('POST', '/api/v1/auth/token', ['email' => $email, 'password' => $pass]);
    $token = api_token_of($tokResp);
    check($token !== '', '应签发 Bearer token');

    $tokOther = api_token_of(api('POST', '/api/v1/auth/token', ['email' => $otherEmail, 'password' => $pass]));
    check($tokOther !== '', '应签发第二用户 Bearer token');

    // 1. 农历/公历纪念日 API
    $anniv = api('GET', '/api/v1/anniversaries/upcoming?days=30', null, $token);
    check($anniv['status'] === 200 && is_array($anniv['data']['data']['items'] ?? null), '纪念日 API 应返回 200');

    // 2. 亲属称谓 API
    $kin = api('GET', '/api/v1/families/' . $famId . '/kinship?focus=' . $p2, null, $token);
    check($kin['status'] === 200 && ($kin['data']['data']['kinship'][(string) $p1]['term'] ?? '') === '父亲', '称谓 API 应返回正确中文称谓');

    // 3. 家族检索与迁徙足迹 API
    $srch = api('GET', '/api/v1/families/' . $famId . '/search?q=' . rawurlencode('杭州'), null, $token);
    check($srch['status'] === 200 && (int) ($srch['data']['data']['total'] ?? 0) >= 2, '检索 API 应命中人物与档案');
    $mig = api('GET', '/api/v1/families/' . $famId . '/migration-map', null, $token);
    check($mig['status'] === 200 && count($mig['data']['data']['nodes'] ?? []) >= 2, '迁徙图 API 应返回杭州与上海节点');

    // 4. 传家宝与时间胶囊 API
    $ch = api('POST', '/api/v1/families/' . $famId . '/heirlooms', ['name' => '旧钢笔', 'era_label' => '1980s'], $token);
    check($ch['status'] === 201, '创建传家宝 API 应返回 201');
    $lh = api('GET', '/api/v1/families/' . $famId . '/heirlooms', null, $token);
    check($lh['status'] === 200 && count($lh['data']['data']['items'] ?? []) === 1, '查询传家宝 API 应返回 1 条');

    $cc = api('POST', '/api/v1/families/' . $famId . '/capsules', [
        'title' => '给未来', 'recipient_label' => '家人', 'content' => '保密正文', 'unlock_date' => date('Y-m-d', strtotime('+100 days')),
    ], $token);
    check($cc['status'] === 201, '封存时间胶囊 API 应返回 201');
    $lc = api('GET', '/api/v1/families/' . $famId . '/capsules', null, $token);
    $firstCap = $lc['data']['data']['items'][0] ?? [];
    check($lc['status'] === 200 && array_key_exists('content', $firstCap) && $firstCap['content'] === null, '时间胶囊 API 未到期不得返回正文');

    // 5. 老照片语音旁白 API
    $vn = api('POST', '/api/v1/archives/' . $archId . '/voice-notes', ['speaker_name' => '母亲', 'transcript' => '当年游西湖留念'], $token);
    check($vn['status'] === 201, '语音旁白 API 应返回 201');
    $lvn = api('GET', '/api/v1/archives/' . $archId . '/voice-notes', null, $token);
    check($lvn['status'] === 200 && count($lvn['data']['data']['items'] ?? []) === 1, '查询语音旁白 API 应返回 1 条');

    // 6. 私密家书 API（含跨用户隔离）
    $pl = api('POST', '/api/v1/memorials/' . $slug . '/private-letters', ['content' => '只写给先人的悄悄话'], $token);
    check($pl['status'] === 201, '发送私密家书 API 应返回 201');
    $myPl = api('GET', '/api/v1/memorials/' . $slug . '/private-letters', null, $token);
    check($myPl['status'] === 200 && count($myPl['data']['data']['items'] ?? []) === 1, '馆主/作者应可见私密家书');
    $otherPl = api('GET', '/api/v1/memorials/' . $slug . '/private-letters', null, $tokOther);
    check($otherPl['status'] === 200 && count($otherPl['data']['data']['items'] ?? []) === 0, '其他用户绝不可见他人私密家书');
});
