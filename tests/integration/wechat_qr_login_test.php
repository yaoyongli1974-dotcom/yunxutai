<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Models\User;
use App\Services\WechatQrLoginService;

/**
 * v2.4.1 微信扫码登录端到端集成测试：
 * 1. /login 入口与 /login/wechat 二维码页面渲染（SVG 二维码 + 轮询/确认元素）
 * 2. 小程序/移动端扫码状态推进：create -> pending -> API scan -> API confirm -> Web consume 登录成功 -> 一次性消费防重放
 * 3. 手机端取消扫码（cancelled）与过期二维码拒绝消费
 * 4. 开放平台 OAuth2 URL 构造、防 CSRF state 校验与 unionid 跨端账号打通 / 新号自动创建
 */

test('v2.4.1-1：登录页暴露微信扫码入口且扫码页输出原生 SVG 二维码', function (): void {
    reset_session();
    $loginPage = http('GET', '/login');
    check($loginPage['status'] === 200, '/login 应返回 200');
    check_contains($loginPage['body'], '/login/wechat', '登录页应包含微信扫码登录入口');

    $qrPage = http('GET', '/login/wechat');
    check($qrPage['status'] === 200, '/login/wechat 应返回 200');
    check_contains($qrPage['body'], 'data-wechat-qr-box', '扫码页应包含 QR 状态容器');
    check_contains($qrPage['body'], '<svg', '扫码页应直接内嵌原生 SVG 二维码');
    check_contains($qrPage['body'], 'wechat-qr.js', '扫码页应加载 CSP 合规轮询脚本');
});

test('v2.4.1-2：QR 会话全闭环（小程序扫码确认 -> Web 原子消费登录 -> 一次性防重放）', function (): void {
    reset_session();
    $qrPage = http('GET', '/login/wechat');
    check(preg_match('#data-status-url="[^"]*/login/wechat/status/([a-f0-9]+)"#', $qrPage['body'], $m) === 1, '应输出二维码令牌');
    check(preg_match('/data-csrf="([a-f0-9]{32,})"/', $qrPage['body'], $c) === 1, '应输出 CSRF token');
    $token = $m[1];
    $csrf = $c[1];

    // 1. 初始状态 pending
    $st1 = http('GET', '/login/wechat/status/' . $token);
    $d1 = json_decode($st1['body'], true);
    check(($d1['status'] ?? '') === 'pending', '初始状态应为 pending');

    // 2. 获取 demo 账号 API Bearer token，模拟小程序扫码并确认
    $apiLogin = api('POST', '/api/v1/auth/token', ['email' => 'demo@example.com', 'password' => 'Demo@123456']);
    check($apiLogin['status'] === 200, 'API 登录应成功');
    $bearer = api_token_of($apiLogin);

    $scan = api('POST', '/api/v1/auth/wechat/qr/scan', ['token' => $token], $bearer);
    check($scan['status'] === 200 && ($scan['data']['data']['status'] ?? '') === 'scanned', '小程序扫码应将状态置为 scanned');

    $confirm = api('POST', '/api/v1/auth/wechat/qr/confirm', ['token' => $token, 'action' => 'confirm'], $bearer);
    check($confirm['status'] === 200 && ($confirm['data']['data']['status'] ?? '') === 'confirmed', '小程序确认应将状态置为 confirmed');

    $st2 = http('GET', '/login/wechat/status/' . $token);
    $d2 = json_decode($st2['body'], true);
    check(($d2['status'] ?? '') === 'confirmed', '状态查询应返回 confirmed');

    // 3. PC 端 consume 换取登录会话（携带 CSRF，模拟前端 fetch）
    $consumeResp = http('POST', '/login/wechat/consume/' . $token, ['_token' => $csrf]);
    check($consumeResp['status'] === 200, 'consume 后跳转仪表盘应返回 200');
    check(effective_path($consumeResp['url']) === '/dashboard', '登录后应进入 /dashboard，实际：' . effective_path($consumeResp['url']));

    // 4. 二次消费同一令牌必须失败（不可重放）
    $reused = false;
    try {
        WechatQrLoginService::consume($token);
    } catch (HttpException $e) {
        $reused = $e->getStatusCode() === 409;
    }
    check($reused, '已消费的扫码令牌不可重复登录');
});

test('v2.4.1-3：手机端取消扫码与过期会话不可登录', function (): void {
    $sess = WechatQrLoginService::createSession('127.0.0.1');
    $user = User::findByEmail('demo@example.com');
    check($user !== null, '演示用户不存在');

    $res = WechatQrLoginService::confirmByUser($sess['token'], $user, 'cancel');
    check($res === 'cancelled', '取消动作应更新状态为 cancelled');
    check(WechatQrLoginService::getStatus($sess['token'])['status'] === 'cancelled', '状态查询应返回 cancelled');

    $blocked = false;
    try {
        WechatQrLoginService::consume($sess['token']);
    } catch (HttpException $e) {
        $blocked = $e->getStatusCode() === 409;
    }
    check($blocked, '已取消的会话不得被消费登录');

    // 过期会话测试
    $expSess = WechatQrLoginService::createSession('127.0.0.1');
    Db::update('wechat_qr_sessions', ['expires_at' => date('Y-m-d H:i:s', time() - 60)], 'scene_token_hash = ?', [hash('sha256', $expSess['token'])]);
    check(WechatQrLoginService::getStatus($expSess['token'])['status'] === 'expired', '超时会话应返回 expired');
    $expiredBlocked = false;
    try {
        WechatQrLoginService::consume($expSess['token']);
    } catch (HttpException $e) {
        $expiredBlocked = $e->getStatusCode() === 410;
    }
    check($expiredBlocked, '过期会话必须返回 410 拒绝消费');
});

test('v2.4.1-4：开放平台 OAuth state 保护与 unionid 跨端账号打通', function (): void {
    // 伪造 state 回调必须被安全拒绝
    reset_session();
    $badCallback = http('GET', '/login/wechat/callback?code=FAKE&state=FORGED_STATE');
    check(effective_path($badCallback['url']) === '/login/wechat', '非法 OAuth state 必须退回 /login/wechat');
    check_contains($badCallback['body'], '校验失败', '应提示状态校验失败');

    // 测试 unionid 复用既有小程序账号与新 openid 自动建号
    $miniOpenid = 'mini_openid_' . bin2hex(random_bytes(4));
    $sharedUnion = 'union_shared_' . bin2hex(random_bytes(4));
    $miniUid = \App\Api\WechatLogin::ensureIdentity($miniOpenid, $sharedUnion);

    $webOpenid = 'web_openid_' . bin2hex(random_bytes(4));
    $resolvedUser = WechatQrLoginService::resolveOrCreateWebUser($webOpenid, $sharedUnion, '网站扫码测试');
    check((int) $resolvedUser['id'] === $miniUid, '相同 unionid 的网站扫码应自动关联已有小程序用户');

    $brandNewOpenid = 'web_new_' . bin2hex(random_bytes(4));
    $newUser = WechatQrLoginService::resolveOrCreateWebUser($brandNewOpenid, '', '新扫码用户');
    check((int) $newUser['id'] !== $miniUid && (string) $newUser['display_name'] === '新扫码用户', '全新微信扫码应自动建号并保留昵称');
});
