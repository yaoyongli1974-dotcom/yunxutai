<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Policy;
use App\Services\AiWorkflowService;
use App\Services\ArchiveService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;

/**
 * v3.2.0 阶段 5：Web / API / 小程序业务一致性与跨端回归。
 */

test('v3.2 阶段5 小程序页面四件套、API 映射与脚本语法', function (): void {
    $app = json_decode((string) file_get_contents(BASE_PATH . '/miniprogram/app.json'), true);
    check(is_array($app) && isset($app['pages']) && is_array($app['pages']), 'app.json 应可解析');
    foreach ($app['pages'] as $page) {
        foreach (['js', 'json', 'wxml', 'wxss'] as $ext) {
            $file = BASE_PATH . '/miniprogram/' . $page . '.' . $ext;
            check(is_file($file), '缺少小程序页面文件：' . $page . '.' . $ext);
        }
    }
    foreach (['pages/workspace/index', 'pages/my-archives/index', 'pages/ai-work/index', 'pages/contributions/index'] as $page) {
        check(in_array($page, $app['pages'], true), '个人记忆中心页面未注册：' . $page);
    }
    $apiJs = (string) file_get_contents(BASE_PATH . '/miniprogram/utils/api.js');
    foreach (['getOverview', 'getMyMemory', 'getMyArchives', 'getMyAiTasks', 'getMyContributions', 'disputeFact'] as $fn) {
        check(str_contains($apiJs, 'function ' . $fn), 'api.js 缺少方法：' . $fn);
    }
    check(str_contains($apiJs, "config.BASE_URL") && str_contains($apiJs, "config.API_PREFIX"), '小程序上传地址应使用 BASE_URL + API_PREFIX');
    $authJs = (string) file_get_contents(BASE_PATH . '/miniprogram/utils/auth.js');
    check(str_contains($authJs, 'getToken: request.getToken'), 'auth.js 应导出 getToken 供录音上传使用');
    $voiceJs = (string) file_get_contents(BASE_PATH . '/miniprogram/pages/voice-note/record.js');
    check(str_contains($voiceJs, 'auth.getToken'), '录音上传应读取 auth.getToken');

    exec('command -v node', $nodeOut, $nodeCode);
    if ($nodeCode === 0) {
        $files = glob(BASE_PATH . '/miniprogram/**/*.js') ?: [];
        $recursive = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BASE_PATH . '/miniprogram'));
        $files = [];
        foreach ($recursive as $file) {
            if ($file->isFile() && $file->getExtension() === 'js') {
                $files[] = $file->getPathname();
            }
        }
        foreach ($files as $file) {
            $out = [];
            $code = 0;
            exec('node --check ' . escapeshellarg($file) . ' 2>&1', $out, $code);
            check($code === 0, '小程序 JS 语法检查失败：' . basename($file) . ' ' . implode(' ', $out));
        }
    }
});

test('v3.2 阶段5 Web 创建人物、API 更新与跨端展示同步', function (): void {
    $owner = make_family_user('v32-cross-sync');
    $familyId = FamilyService::create($owner, 'v3.2 跨端家族', 'v32-sync-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    login((string) $owner['email'], 'FamilyTest@123');
    $csrf = csrf_token('/families/' . $familyId . '/persons/new');
    $created = http('POST', '/families/' . $familyId . '/persons', [
        '_token' => $csrf,
        'name' => '跨端人物',
        'gender' => 'male',
        'birth_date' => '1950-01-02',
        'death_date' => '2020-03-04',
        'birth_place' => '江苏',
        'biography' => 'Web 创建人物',
        'privacy' => 'family',
        'is_deceased' => '1',
    ], [], false);
    check($created['status'] === 302, 'Web 创建人物应重定向，实际 ' . $created['status']);
    $personId = (int) Db::value('SELECT id FROM family_persons WHERE family_id = ? AND name = ? LIMIT 1', [$familyId, '跨端人物']);
    check($personId > 0, 'Web 创建人物应落库');

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $apiList = api('GET', '/api/v1/families/' . $familyId . '/persons', null, $token);
    check($apiList['status'] === 200, 'API 人物列表应 200');
    $found = false;
    foreach (($apiList['data']['data']['items'] ?? []) as $row) {
        if ((int) $row['id'] === $personId && $row['name'] === '跨端人物') {
            $found = true;
        }
    }
    check($found, 'API 应能看到 Web 创建的人物');
    $apiPerson = api('GET', '/api/v1/persons/' . $personId, null, $token);
    check($apiPerson['status'] === 200 && isset($apiPerson['data']['data']['person']), 'API 人物详情应可读');

    $updated = api('POST', '/api/v1/persons/' . $personId . '/edit', [
        'name' => '跨端人物已更新', 'gender' => 'male',
        'birth_date' => '1950-01-02', 'death_date' => '2020-03-04',
        'birth_place' => '江苏', 'death_place' => '', 'biography' => 'API 更新人物',
        'privacy' => 'family',
    ], $token);
    check($updated['status'] === 200, 'API 更新人物应 200');
    login((string) $owner['email'], 'FamilyTest@123');
    $webPerson = http('GET', '/families/' . $familyId . '/persons/' . $personId);
    check($webPerson['status'] === 200, 'Web 人物详情应 200');
    check_contains($webPerson['body'], '跨端人物已更新');
    check_contains($webPerson['body'], 'API 更新人物');
});

test('v3.2 阶段5 小程序接口上传档案后 Web 可展示', function (): void {
    global $baseUrl;
    $owner = make_family_user('v32-cross-upload');
    $familyId = FamilyService::create($owner, 'v3.2 跨端上传家族', 'v32-upload-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $archiveId = ArchiveService::create($owner, $familyId, ['title' => '跨端上传档案', 'privacy' => 'family']);
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $content = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    $tmp = sys_get_temp_dir() . '/v32-mp-upload-' . bin2hex(random_bytes(4)) . '.png';
    file_put_contents($tmp, $content);
    try {
        $tokenRes = api('POST', '/api/v1/archives/' . $archiveId . '/upload-token', ['size' => strlen($content)], $token);
        check($tokenRes['status'] === 200, '上传令牌应 200');
        $uploadKey = (string) ($tokenRes['data']['data']['upload_key'] ?? '');
        check($uploadKey !== '', '上传令牌应返回 upload_key');
        $cmd = ['curl', '-sS', '--max-time', '25', '-H', 'Accept: application/json',
            '-H', 'Authorization: Bearer ' . $token, '-F', 'file=@' . $tmp,
            '-F', 'upload_key=' . $uploadKey, '-w', '\n__STATUS__%{http_code}',
            $baseUrl . '/api/v1/archives/' . $archiveId . '/files'];
        $out = [];
        $code = 0;
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $code);
        $raw = implode("\n", $out);
        preg_match('/__STATUS__(\d+)\s*$/', $raw, $m);
        check((int) ($m[1] ?? 0) === 201, '小程序 API 上传应 201，实际 ' . $raw);
    } finally {
        @unlink($tmp);
    }
    login((string) $owner['email'], 'FamilyTest@123');
    $web = http('GET', '/archives/' . $archiveId);
    check($web['status'] === 200, 'Web 档案详情应 200');
    check_contains($web['body'], '跨端上传档案');
    check_contains($web['body'], '.png');
});

test('v3.2 阶段5 Web 审核 AI 结果、小程序 API 状态同步', function (): void {
    $owner = make_family_user('v32-cross-ai');
    $familyId = FamilyService::create($owner, 'v3.2 跨端 AI 家族', 'v32-ai-sync-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $personId = FamilyPersonService::create($owner, $familyId, ['name' => '跨端 AI 人物', 'is_deceased' => 1, 'privacy' => 'family']);
    $factId = (int) Db::insert('memory_facts', [
        'family_id' => $familyId, 'person_id' => $personId, 'fact_type' => 'event',
        'fact_content' => '跨端 AI 事实', 'source_type' => 'user_input',
        'submitted_by' => (int) $owner['id'], 'verification_status' => 'pending', 'review_status' => 'pending',
    ]);
    login((string) $owner['email'], 'FamilyTest@123');
    $csrf = csrf_token('/families/' . $familyId . '/ai');
    $review = http('POST', '/ai/facts/' . $factId . '/review', [
        '_token' => $csrf, 'status' => 'confirmed',
    ], [], false);
    check($review['status'] === 302, 'Web 审核 AI 事实应重定向');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $apiPerson = api('GET', '/api/v1/persons/' . $personId, null, $token);
    check($apiPerson['status'] === 200, 'API 人物详情应 200');
    $fact = $apiPerson['data']['data']['facts'][0] ?? [];
    check(($fact['verification_status'] ?? '') === 'confirmed' && ($fact['review_status'] ?? '') === 'approved', '小程序 API 应同步到 Web 审核后的状态');
});

test('v3.2 阶段5 Web 接受家族邀请、退出家族两端权限同步', function (): void {
    $owner = make_family_user('v32-cross-invite-owner');
    $invitee = make_family_user('v32-cross-invite-user');
    $familyId = FamilyService::create($owner, 'v3.2 跨端邀请家族', 'v32-invite-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $invite = FamilyService::invite($owner, $familyId, (string) $invitee['email'], 'member');
    login((string) $invitee['email'], 'FamilyTest@123');
    $csrf = csrf_token('/invitations/' . $invite['token']);
    $accept = http('POST', '/invitations/' . $invite['token'], ['_token' => $csrf], [], false);
    check($accept['status'] === 302, 'Web 接受家族邀请应重定向');
    check(Policy::familyRole($familyId, (int) $invitee['id']) === 'member', 'Web 接受邀请后应成为家族成员');

    $token = v29_api_login((string) $invitee['email'], 'FamilyTest@123');
    $apiFamilies = api('GET', '/api/v1/families', null, $token);
    $hasFamily = false;
    foreach (($apiFamilies['data']['data']['items'] ?? []) as $f) {
        if ((int) $f['id'] === $familyId) {
            $hasFamily = true;
        }
    }
    check($hasFamily, '小程序 API 应同步看到已加入的家族');
    $todos = api('GET', '/api/v1/me/todos', null, $token);
    $pendingInviteCount = (int) (($todos['data']['data']['counts'] ?? [])['pending_invitations'] ?? 0);
    check($pendingInviteCount === 0, '接受邀请后待办不应再显示该邀请');

    // 退出家族后两端都无法继续访问受限家族
    Db::update('family_members', ['status' => 'left'], 'family_id = ? AND user_id = ?', [$familyId, (int) $invitee['id']]);
    Policy::clearCache();
    $apiAfter = api('GET', '/api/v1/families/' . $familyId, null, $token);
    check($apiAfter['status'] === 404, '退出家族后 API 访问应 404');
    login((string) $invitee['email'], 'FamilyTest@123');
    $webAfter = http('GET', '/families/' . $familyId);
    check($webAfter['status'] === 404, '退出家族后 Web 访问应 404');
});
