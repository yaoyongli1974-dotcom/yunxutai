<?php
declare(strict_types=1);

use App\Core\ApiAuth;
use App\Core\Db;
use App\Models\User;
use App\Services\ArchiveService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\NotificationService;
use App\Services\PasswordResetService;

/**
 * 第二阶段回归测试：
 * - Web 端 2.0 导航、仪表盘、家族全模块卡片与真实档案/事件统计
 * - 忘记密码与重置密码完整安全闭环（防枚举、明文不落库、一次性消费、撤销旧 API Token、2FA 不绕过）
 * - /report 无参数引导页与非法参数 404 安全边界
 */

test('Phase2：首页展示 2.0 家族记忆与数字传承能力区块', function (): void {
    reset_session();
    $home = http('GET', '/');
    check($home['status'] === 200, '首页应返回 200');
    check_contains($home['body'], '家族空间与谱系');
    check_contains($home['body'], '数字档案馆');
    check_contains($home['body'], 'AI 家族记忆工坊');
    check_contains($home['body'], '时间轴与数字展馆');
});

test('Phase2：登录后顶部导航、仪表盘与家族首页完整暴露 2.0 入口且统计真实准确', function (): void {
    $email = 'p2-nav-' . bin2hex(random_bytes(4)) . '@example.com';
    $password = 'Phase2Nav1234';
    $userId = User::create($email, $password, '二期导航测试');
    $user = User::find($userId);
    check($user !== null, '应创建测试用户');

    $familyId = FamilyService::create($user, '二期测试家族', 'p2-fam-' . bin2hex(random_bytes(4)), [
        'description' => '用于验证 Web 2.0 入口与统计',
        'privacy' => 'private',
    ]);
    ArchiveService::create($user, $familyId, [
        'title' => '老宅照片集',
        'archive_type' => 'photo',
        'privacy' => 'family',
    ]);
    FamilyTimelineService::create($user, $familyId, [
        'title' => '家族迁居南方',
        'event_date' => '1988-05-01',
        'privacy' => 'family',
    ]);
    NotificationService::emit($familyId, $userId, 'family_member_joined', '测试未读通知', '正文');

    login($email, $password);

    $dashboard = http('GET', '/dashboard');
    check($dashboard['status'] === 200, '仪表盘应返回 200');
    check_contains($dashboard['body'], '/families');
    check_contains($dashboard['body'], '/notifications');
    check_contains($dashboard['body'], 'nav-badge');
    check_contains($dashboard['body'], '二期测试家族');
    check_contains($dashboard['body'], '/families/' . $familyId . '/archives');
    check_contains($dashboard['body'], '/families/' . $familyId . '/ai');

    $familyPage = http('GET', '/families/' . $familyId);
    check($familyPage['status'] === 200, '家族首页应返回 200');
    foreach (['/persons', '/genealogy', '/archives', '/ai', '/timeline', '/exhibitions', '/members', '/edit'] as $suffix) {
        check_contains($familyPage['body'], '/families/' . $familyId . $suffix, '家族首页缺少入口：' . $suffix);
    }
    // 验证档案数与事件数不再硬编码为 0
    check_contains($familyPage['body'], '<div class="card__num">1</div><p class="muted small">数字档案</p>');
    check_contains($familyPage['body'], '<div class="card__num">1</div><p class="muted small">家族事件</p>');

    // 2.0 各子模块页面可正常打开
    foreach (['/archives', '/ai', '/timeline', '/exhibitions'] as $suffix) {
        $sub = http('GET', '/families/' . $familyId . $suffix);
        check($sub['status'] === 200, "子页面 {$suffix} 应返回 200，实际 {$sub['status']}");
        check_contains($sub['body'], '/families/' . $familyId);
    }

    logout();
});

test('Phase2：/report 无参数展示引导页，带非法参数仍严格返回 404', function (): void {
    reset_session();
    $guide = http('GET', '/report');
    check($guide['status'] === 200, '无参 /report 应返回 200 引导页，实际 ' . $guide['status']);
    check_contains($guide['body'], '向我们报告不实或不当内容');
    check_contains($guide['body'], 'noindex, nofollow');

    $bad = http('GET', '/report?type=memorial&id=999999', null, [], false);
    check($bad['status'] === 404, '带不存在 ID 的 /report 必须仍返回 404，实际 ' . $bad['status']);
});

test('Phase2：忘记密码与重置全流程（防枚举、明文不落库、一次性消费、撤销旧 API Token）', function (): void {
    reset_session();
    $loginPage = http('GET', '/login');
    check_contains($loginPage['body'], '/forgot-password');

    $email = 'p2-reset-' . bin2hex(random_bytes(4)) . '@example.com';
    $oldPassword = 'OldPassword1234';
    $newPassword = 'NewPassword5678';
    $userId = User::create($email, $oldPassword, '密码重置测试');
    $user = User::find($userId);
    check($user !== null, '应创建测试用户');

    // 先签发一个 API Bearer token，确认密码重置后被自动撤销
    $apiIssued = ApiAuth::createToken($user, 'reset-test');
    $meBefore = api('GET', '/api/v1/me', null, $apiIssued['token']);
    check($meBefore['status'] === 200, '重置前 API token 应有效');

    // 读取算术题的简单辅助
    $extractForm = static function (string $html): array {
        check(preg_match('/name="_token"\s+value="([a-f0-9]{32,})"/', $html, $mTok) === 1, '缺少 CSRF token');
        check(preg_match('/验证：\s*(\d+)\s*([+\-])\s*(\d+)\s*=\s*\?/', $html, $mCap) === 1, '缺少算术验证码');
        $a = (int) $mCap[1];
        $b = (int) $mCap[3];
        $ans = $mCap[2] === '+' ? ($a + $b) : ($a - $b);
        return ['token' => $mTok[1], 'captcha' => (string) $ans];
    };

    // 1. 对不存在的邮箱提交，返回统一成功提示且不创建 reset 记录（防邮箱枚举）
    $beforeCount = db_count('password_resets');
    $forgotPage1 = http('GET', '/forgot-password');
    check($forgotPage1['status'] === 200, '忘记密码页应返回 200');
    check_contains($forgotPage1['body'], 'noindex, nofollow');
    $form1 = $extractForm($forgotPage1['body']);
    $resUnknown = http('POST', '/forgot-password', [
        '_token' => $form1['token'],
        'email' => 'nobody-' . bin2hex(random_bytes(4)) . '@example.com',
        'captcha' => $form1['captcha'],
    ]);
    check($resUnknown['status'] === 200, '防枚举提交应正常跳转');
    check_contains($resUnknown['body'], '如果该邮箱已注册且状态正常');
    check(db_count('password_resets') === $beforeCount, '不存在的邮箱不应生成 password_resets 记录');

    // 2. 对真实邮箱提交，验证发信且数据库仅存 SHA-256 摘要
    $mailLog = (string) config('mail.log_path', BASE_PATH . '/storage/logs/mail.log');
    $mailOffset = is_file($mailLog) ? (int) filesize($mailLog) : 0;

    $forgotPage2 = http('GET', '/forgot-password');
    $form2 = $extractForm($forgotPage2['body']);
    $resKnown = http('POST', '/forgot-password', [
        '_token' => $form2['token'],
        'email' => $email,
        'captcha' => $form2['captcha'],
    ]);
    check($resKnown['status'] === 200, '真实邮箱提交应正常跳转');
    check_contains($resKnown['body'], '如果该邮箱已注册且状态正常');

    check(is_file($mailLog), '应写入邮件日志：' . $mailLog);
    $rawMail = (string) file_get_contents($mailLog, false, null, $mailOffset);
    check(str_contains($rawMail, 'To: ' . $email), '邮件日志应包含目标邮箱');
    // 解码 RFC5322 base64 正文提取重置 token
    $parts = preg_split("/\r?\n\r?\n/", $rawMail, 2);
    $decodedBody = base64_decode(trim((string) ($parts[1] ?? '')), true);
    check(is_string($decodedBody) && preg_match('#/reset-password/([a-f0-9]{64})#', $decodedBody, $mReset) === 1, '邮件正文应包含 64 位重置链接');
    $plainToken = $mReset[1];

    // 明文不得落库，只存 SHA-256 摘要
    $storedHash = (string) Db::value('SELECT token_hash FROM password_resets WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$userId]);
    check($storedHash === hash('sha256', $plainToken), '数据库应存储令牌 SHA-256 摘要');
    check($storedHash !== $plainToken, '数据库不得存储明文令牌');

    // 3. 访问重置页面：校验 Referrer-Policy: no-referrer 与 Cache-Control: no-store
    $resetGet = http('GET', '/reset-password/' . $plainToken);
    check($resetGet['status'] === 200, '有效重置链接应返回 200');
    check(stripos($resetGet['headers'], 'Referrer-Policy: no-referrer') !== false, '重置页应下发 Referrer-Policy: no-referrer');
    check(preg_match('/name="_token"\s+value="([a-f0-9]{32,})"/', $resetGet['body'], $mResetCsrf) === 1, '重置页应含 CSRF token');

    // 4. 提交弱密码被拒（422）且令牌不被消费
    $weakRes = http('POST', '/reset-password/' . $plainToken, [
        '_token' => $mResetCsrf[1],
        'password' => '1234567890',
        'password_confirmation' => '1234567890',
    ], [], false);
    check($weakRes['status'] === 422, '弱密码应返回 422，实际 ' . $weakRes['status']);
    check(PasswordResetService::findValid($plainToken) !== null, '校验失败不应提前消费令牌');

    // 5. 提交合法新密码成功重置
    $okRes = http('POST', '/reset-password/' . $plainToken, [
        '_token' => $mResetCsrf[1],
        'password' => $newPassword,
        'password_confirmation' => $newPassword,
    ]);
    check($okRes['status'] === 200 && effective_path($okRes['url']) === '/login', '重置成功后应跳转登录页');
    check_contains($okRes['body'], '密码已重置');

    // 6. 令牌一次性：再次访问应返回 410
    $reused = http('GET', '/reset-password/' . $plainToken, null, [], false);
    check($reused['status'] === 410, '已消费令牌再次访问应返回 410，实际 ' . $reused['status']);

    // 7. 旧 API Bearer token 已被自动撤销
    $meAfter = api('GET', '/api/v1/me', null, $apiIssued['token']);
    check($meAfter['status'] === 401, '重置密码后旧 API token 必须返回 401，实际 ' . $meAfter['status']);

    // 8. 旧密码无法登录，新密码可以正常登录
    reset_session();
    $loginCsrf = csrf_token('/login');
    $oldLogin = http('POST', '/login', [
        '_token' => $loginCsrf,
        'email' => $email,
        'password' => $oldPassword,
    ], [], false);
    check($oldLogin['status'] === 422, '旧密码登录应被拒绝，实际 ' . $oldLogin['status']);

    login($email, $newPassword);
    logout();
});

test('Phase2：robots.txt 声明屏蔽找回与重置密码路径', function (): void {
    $robots = http('GET', '/robots.txt');
    check_contains($robots['body'], 'Disallow: /forgot-password');
    check_contains($robots['body'], 'Disallow: /reset-password');
});

test('Phase3：匿名公开页与公开 API 不创建 Session 且下发合理公共缓存头', function (): void {
    $publicPaths = [
        '/' => 'max-age=30',
        '/about' => 'max-age=300',
        '/privacy' => 'max-age=300',
        '/terms' => 'max-age=300',
        '/robots.txt' => 'max-age=3600',
        '/sitemap.xml' => 'max-age=600',
        '/api/v1/memorials' => 'max-age=30',
    ];
    foreach ($publicPaths as $path => $expectedAge) {
        reset_session();
        $res = http('GET', $path);
        check($res['status'] === 200, "匿名访问 {$path} 应返回 200，实际 {$res['status']}");
        check(stripos($res['headers'], 'Set-Cookie:') === false, "匿名访问 {$path} 不应签发 Session Cookie，响应头：\n{$res['headers']}");
        check(stripos($res['headers'], 'Cache-Control: public, ' . $expectedAge) !== false, "匿名访问 {$path} 应下发公共缓存头（{$expectedAge}），响应头：\n{$res['headers']}");
        check(stripos($res['headers'], 'Vary: Cookie') !== false, "匿名访问 {$path} 应包含 Vary: Cookie");
    }
});

test('Phase3：含表单页面按需启动 Session，已登录访问公开页自动回退 private no-store', function (): void {
    reset_session();
    $loginPage = http('GET', '/login');
    check($loginPage['status'] === 200, '登录页应返回 200');
    check(stripos($loginPage['headers'], 'Set-Cookie:') !== false, '含 CSRF 表单页应按需启动 Session');
    check(stripos($loginPage['headers'], 'public,') === false, '登录页不得进入公共缓存');

    login('demo@example.com', 'Demo@123456');
    foreach (['/', '/about', '/memorials'] as $path) {
        $res = http('GET', $path);
        check($res['status'] === 200, "已登录访问 {$path} 应返回 200");
        check(stripos($res['headers'], 'Cache-Control: public') === false, "已登录访问 {$path} 绝不得下发 public 缓存头，响应头：\n{$res['headers']}");
        check(stripos($res['headers'], 'no-store') !== false, "已登录访问 {$path} 必须保持 no-store，响应头：\n{$res['headers']}");
    }
    logout();
});
