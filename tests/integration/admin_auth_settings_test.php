<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Notify;
use App\Core\Settings;
use App\Core\Sms;
use App\Models\User;

/**
 * 管理员后台「注册与登录设置」集成测试：
 * 1. 非管理员禁止访问 /admin/auth-settings；管理员可正常读取四大模块设置
 * 2. 校验拦截：同时关闭全部登录方式、非法驱动/超限数值、SMTP 缺 host 返回 422
 * 3. 保存持久化与密钥脱敏（回显 ****xxxx、留空不变、勾选 clear_* 清除）
 * 4. 开关联动（关闭邮箱注册、关闭普通用户邮箱登录并保留管理员通道、强制邮箱验证、关闭手机登录/自动注册、关闭微信扫码）
 * 5. 测试邮件与测试短信发送（log 驱动）
 */

$cleanupAuthSettings = static function (): void {
    Db::query(
        "DELETE FROM platform_settings
         WHERE name LIKE 'auth.%'
            OR name LIKE 'mail.%'
            OR name LIKE 'sms.%'
            OR name LIKE 'wechat.%'"
    );
    Settings::reset();
    Notify::reset();
    Sms::reset();
};

test('auth-settings-1：权限校验与后台设置页渲染', function () use ($cleanupAuthSettings): void {
    try {
        login('demo@example.com', 'Demo@123456');
        $forbidden = http('GET', '/admin/auth-settings', null, [], false);
        check($forbidden['status'] === 403, '普通用户访问 /admin/auth-settings 应返回 403，实际 ' . $forbidden['status']);

        login('admin@example.com', 'TestAdmin@123');
        $page = http('GET', '/admin/auth-settings');
        check($page['status'] === 200, '管理员访问 /admin/auth-settings 应返回 200，实际 ' . $page['status']);
        check_contains($page['body'], '注册与登录设置', '应展示页面主标题');
        check_contains($page['body'], '一、账号注册与安全策略', '应展示账号安全分组');
        check_contains($page['body'], '二、邮箱注册、登录与发信设置', '应展示邮箱设置分组');
        check_contains($page['body'], '三、手机短信验证码登录与网关设置', '应展示手机短信分组');
        check_contains($page['body'], '四、微信登录与订阅消息设置', '应展示微信设置分组');
        check_contains($page['body'], '发送测试邮件', '应展示测试邮件入口');
        check_contains($page['body'], '发送测试短信', '应展示测试短信入口');
    } finally {
        $cleanupAuthSettings();
        logout();
    }
});

test('auth-settings-2：参数校验、防锁死保护与密钥掩码读写', function () use ($cleanupAuthSettings): void {
    try {
        login('admin@example.com', 'TestAdmin@123');
        $token = csrf_token('/admin/auth-settings');

        // 1. 同时关闭邮箱/手机/微信三种登录方式 + SMTP 缺 host + password_min 越界 -> 422
        $bad = http('POST', '/admin/auth-settings', [
            '_token' => $token,
            'allow_register' => '1',
            'email_login_enabled' => '0',
            'phone_login_enabled' => '0',
            'wechat_login_enabled' => '0',
            'password_min' => '4',
            'login_max_attempts' => '5',
            'mail_driver' => 'smtp',
            'mail_from_name' => '云叙台',
            'mail_from_address' => 'no-reply@example.com',
            'mail_smtp_host' => '',
            'mail_smtp_port' => '587',
            'mail_smtp_encryption' => 'starttls',
            'mail_smtp_timeout' => '10',
            'sms_driver' => 'log',
            'sms_sign_name' => '云叙台',
            'wechat_subscribe_driver' => 'log',
        ]);
        check($bad['status'] === 422, '非法参数与全关登录方式应返回 422，实际 ' . $bad['status']);
        check_contains($bad['body'], '至少保留一项开启', '应提示防锁死校验错误');
        check_contains($bad['body'], '密码最小长度需在 8–32 位之间', '应提示密码长度错误');
        check_contains($bad['body'], 'SMTP 服务器地址', '应提示 SMTP 服务器必填');

        // 2. 合法保存全部设置 + 密钥写入
        $ok = http('POST', '/admin/auth-settings', [
            '_token' => $token,
            'allow_register' => '1',
            'email_login_enabled' => '1',
            'email_register_enabled' => '1',
            'require_email_verify' => '0',
            'password_reset_enabled' => '1',
            'password_min' => '12',
            'login_max_attempts' => '6',
            'mail_driver' => 'log',
            'mail_from_name' => '云叙台测试站',
            'mail_from_address' => 'mailer@example.com',
            'mail_smtp_host' => 'smtp.example.com',
            'mail_smtp_port' => '465',
            'mail_smtp_username' => 'mailer@example.com',
            'mail_smtp_password' => 'smtp-secret-9876',
            'mail_smtp_encryption' => 'ssl',
            'mail_smtp_timeout' => '15',
            'phone_login_enabled' => '1',
            'phone_auto_register' => '1',
            'sms_driver' => 'log',
            'sms_sign_name' => '云叙台短信',
            'sms_webhook_url' => 'https://sms.example.com/hook',
            'sms_webhook_token' => 'sms-token-4321',
            'wechat_login_enabled' => '1',
            'wechat_qr_enabled' => '1',
            'wechat_miniapp_enabled' => '1',
            'wechat_auto_register' => '1',
            'wechat_appid' => 'wx_mini_test_123',
            'wechat_secret' => 'wx_mini_sec_6789',
            'wechat_web_appid' => 'wx_web_test_456',
            'wechat_web_secret' => 'wx_web_sec_2468',
            'wechat_web_redirect_uri' => 'https://yxt.example.com/login/wechat/callback',
            'wechat_subscribe_driver' => 'log',
            'wechat_subscribe_template_id' => 'tpl_memorial_99',
        ], [], false);
        check($ok['status'] === 302, '保存设置应重定向，实际 ' . $ok['status']);

        check(Db::value("SELECT value FROM platform_settings WHERE name = 'auth.password_min'") === '12', 'password_min 未落库');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'mail.smtp_password'") === 'smtp-secret-9876', 'SMTP 密码未落库');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'sms.webhook_token'") === 'sms-token-4321', '短信 Token 未落库');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'wechat.secret'") === 'wx_mini_sec_6789', '小程序密钥未落库');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'wechat.web_secret'") === 'wx_web_sec_2468', '开放平台密钥未落库');

        $page = http('GET', '/admin/auth-settings');
        check($page['status'] === 200, '重新打开设置页应返回 200');
        check_not_contains($page['body'], 'smtp-secret-9876', 'SMTP 密码明文不得回传页面');
        check_not_contains($page['body'], 'sms-token-4321', '短信 Token 明文不得回传页面');
        check_not_contains($page['body'], 'wx_mini_sec_6789', '微信密钥明文不得回传页面');
        check_not_contains($page['body'], 'wx_web_sec_2468', '网站应用密钥明文不得回传页面');
        check_contains($page['body'], '****9876', '应展示 SMTP 密码掩码尾号');
        check_contains($page['body'], '****4321', '应展示短信 Token 掩码尾号');
        check_contains($page['body'], '****6789', '应展示小程序密钥掩码尾号');
        check_contains($page['body'], '****2468', '应展示开放平台密钥掩码尾号');

        // 3. 留空密钥再提交保持不变；勾选清空则删除设置
        $token2 = csrf_token('/admin/auth-settings');
        $keep = http('POST', '/admin/auth-settings', [
            '_token' => $token2,
            'allow_register' => '1',
            'email_login_enabled' => '1',
            'email_register_enabled' => '1',
            'require_email_verify' => '0',
            'password_reset_enabled' => '1',
            'password_min' => '12',
            'login_max_attempts' => '6',
            'mail_driver' => 'log',
            'mail_from_name' => '云叙台测试站',
            'mail_from_address' => 'mailer@example.com',
            'mail_smtp_host' => 'smtp.example.com',
            'mail_smtp_port' => '465',
            'mail_smtp_username' => 'mailer@example.com',
            'mail_smtp_encryption' => 'ssl',
            'mail_smtp_timeout' => '15',
            'phone_login_enabled' => '1',
            'phone_auto_register' => '1',
            'sms_driver' => 'log',
            'sms_sign_name' => '云叙台短信',
            'wechat_login_enabled' => '1',
            'wechat_qr_enabled' => '1',
            'wechat_miniapp_enabled' => '1',
            'wechat_auto_register' => '1',
            'wechat_subscribe_driver' => 'log',
            'clear_mail_smtp_password' => '1',
        ], [], false);
        check($keep['status'] === 302, '部分清空密钥保存应重定向');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'mail.smtp_password'") === null, '勾选清空后应删除 SMTP 密码');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'sms.webhook_token'") === 'sms-token-4321', '留空应保留已有短信 Token');

        // 4. 测试邮件与测试短信通道
        $token3 = csrf_token('/admin/auth-settings');
        $mailRes = http('POST', '/admin/auth-settings/test-mail', [
            '_token' => $token3,
            'test_email' => 'admin@example.com',
        ]);
        check($mailRes['status'] === 200, '发送测试邮件应成功跳转回设置页');
        check_contains($mailRes['body'], '测试邮件已写入本地邮件日志', '应提示测试邮件写入成功');

        $token4 = csrf_token('/admin/auth-settings');
        $smsRes = http('POST', '/admin/auth-settings/test-sms', [
            '_token' => $token4,
            'test_phone' => '13900008888',
        ]);
        check($smsRes['status'] === 200, '发送测试短信应成功跳转回设置页');
        check_contains($smsRes['body'], '测试短信已写入本地短信日志', '应提示测试短信写入成功');
    } finally {
        $cleanupAuthSettings();
        logout();
    }
});

test('auth-settings-3：联动控制邮箱注册/登录/验证、手机登录及微信扫码', function () use ($cleanupAuthSettings): void {
    try {
        // 准备未验证邮箱的临时测试账号
        $unverifiedEmail = 'unverified-' . bin2hex(random_bytes(4)) . '@example.com';
        $unverifiedId = User::create($unverifiedEmail, 'TestPass12345', '未验证用户');
        check($unverifiedId > 0, '创建测试账号失败');

        // 关闭邮箱注册、关闭普通用户邮箱登录、关闭手机自动注册、关闭微信扫码，并开启强制邮箱验证
        login('admin@example.com', 'TestAdmin@123');
        $token = csrf_token('/admin/auth-settings');
        $save = http('POST', '/admin/auth-settings', [
            '_token' => $token,
            'allow_register' => '1',
            'email_login_enabled' => '0',
            'email_register_enabled' => '0',
            'require_email_verify' => '1',
            'password_reset_enabled' => '0',
            'password_min' => '10',
            'login_max_attempts' => '5',
            'mail_driver' => 'log',
            'mail_from_name' => '云叙台',
            'mail_from_address' => 'no-reply@example.com',
            'mail_smtp_port' => '587',
            'mail_smtp_encryption' => 'starttls',
            'mail_smtp_timeout' => '10',
            'phone_login_enabled' => '1',
            'phone_auto_register' => '0',
            'sms_driver' => 'log',
            'sms_sign_name' => '云叙台',
            'wechat_login_enabled' => '1',
            'wechat_qr_enabled' => '0',
            'wechat_miniapp_enabled' => '0',
            'wechat_auto_register' => '0',
            'wechat_subscribe_driver' => 'log',
        ], [], false);
        check($save['status'] === 302, '联动设置保存应成功');
        logout();

        // A. 邮箱注册关闭：GET /register 显示暂停提示，POST /register 返回 403
        reset_session();
        $guestCsrf = csrf_token('/login');
        $regPage = http('GET', '/register');
        check($regPage['status'] === 200, '关闭注册时 GET /register 应返回 200');
        check_contains($regPage['body'], '暂停开放邮箱新用户注册', '关闭注册页应展示暂停说明');
        $regPost = http('POST', '/register', [
            '_token' => $guestCsrf,
            'display_name' => '禁止用户',
            'email' => 'blocked-reg@example.com',
            'password' => 'TestPass12345',
            'password_confirmation' => 'TestPass12345',
            'captcha' => '2',
            'terms' => '1',
        ], [], false);
        check($regPost['status'] === 403, '关闭邮箱注册后 POST /register 应返回 403，实际 ' . $regPost['status']);

        // B. 找回密码关闭
        $forgotPage = http('GET', '/forgot-password');
        check($forgotPage['status'] === 200 && str_contains($forgotPage['body'], '关闭自助找回密码'), '找回密码页应提示已关闭');

        // C. 普通用户邮箱登录被拦截，但管理员仍可登录（防锁死）
        $loginPage = http('GET', '/login');
        check($loginPage['status'] === 200, '/login 应可访问');
        check_contains($loginPage['body'], '管理员仍可通过此表单登录后台', '关闭邮箱登录时应提示管理员仍可登录');
        check_not_contains($loginPage['body'], '/login/wechat', '关闭微信扫码后 /login 应隐藏微信入口');
        check_not_contains($loginPage['body'], '还没有账号？', '关闭注册后 /login 登录卡片应隐藏注册入口');

        $loginToken = csrf_token('/login');
        $blockedDemo = http('POST', '/login', [
            '_token' => $loginToken,
            'email' => 'demo@example.com',
            'password' => 'Demo@123456',
        ], [], false);
        check($blockedDemo['status'] === 403, '关闭邮箱登录后普通用户登录应返回 403，实际 ' . $blockedDemo['status']);

        $apiBlocked = api('POST', '/api/v1/auth/token', ['email' => 'demo@example.com', 'password' => 'Demo@123456']);
        check($apiBlocked['status'] === 403, '关闭邮箱登录后 API /auth/token 应返回 403，实际 ' . $apiBlocked['status']);

        // 管理员仍可登录
        $adminPass = http('POST', '/login', [
            '_token' => csrf_token('/login'),
            'email' => 'admin@example.com',
            'password' => 'TestAdmin@123',
        ], [], false);
        check($adminPass['status'] === 302 && str_contains($adminPass['location'], '/dashboard'), '关闭普通用户邮箱登录后管理员仍应登录成功');
        logout();

        // D. 打开邮箱登录但保持 require_email_verify=1 -> 未验证邮箱账号被拦截
        login('admin@example.com', 'TestAdmin@123');
        $save2 = http('POST', '/admin/auth-settings', [
            '_token' => csrf_token('/admin/auth-settings'),
            'allow_register' => '1',
            'email_login_enabled' => '1',
            'email_register_enabled' => '1',
            'require_email_verify' => '1',
            'password_reset_enabled' => '1',
            'password_min' => '10',
            'login_max_attempts' => '5',
            'mail_driver' => 'log',
            'mail_from_name' => '云叙台',
            'mail_from_address' => 'no-reply@example.com',
            'mail_smtp_port' => '587',
            'mail_smtp_encryption' => 'starttls',
            'mail_smtp_timeout' => '10',
            'phone_login_enabled' => '1',
            'phone_auto_register' => '0',
            'sms_driver' => 'log',
            'sms_sign_name' => '云叙台',
            'wechat_login_enabled' => '1',
            'wechat_qr_enabled' => '0',
            'wechat_miniapp_enabled' => '0',
            'wechat_auto_register' => '0',
            'wechat_subscribe_driver' => 'log',
        ], [], false);
        check($save2['status'] === 302, '开启 email_login_enabled 保存失败');
        logout();

        reset_session();
        $unverifiedLogin = http('POST', '/login', [
            '_token' => csrf_token('/login'),
            'email' => $unverifiedEmail,
            'password' => 'TestPass12345',
        ], [], false);
        check($unverifiedLogin['status'] === 403 && str_contains($unverifiedLogin['body'], '邮箱尚未验证'), '未验证邮箱账号开启强制验证后应返回 403');

        // E. 微信扫码关闭与小程序关闭
        $wxQrPage = http('GET', '/login/wechat');
        check($wxQrPage['status'] === 200 && str_contains($wxQrPage['body'], '已关闭微信扫码登录'), '关闭微信扫码时页面应提示已关闭');
        $wxQrCreate = http('POST', '/login/wechat/create', ['_token' => csrf_token('/login')], [], false);
        check($wxQrCreate['status'] === 403, '关闭微信扫码后创建会话应返回 403');
        $miniappRes = api('POST', '/api/v1/auth/wechat', ['code' => 'dummy_code']);
        check($miniappRes['status'] === 403, '关闭小程序登录后 /api/v1/auth/wechat 应返回 403，实际 ' . $miniappRes['status']);

        // F. 手机自动注册关闭：新手机号发送验证码后校验登录返回 403
        $newPhone = '137' . str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $sendPhone = api('POST', '/api/v1/auth/phone/send', ['phone' => $newPhone]);
        check($sendPhone['status'] === 200, '开启手机登录时发送验证码应成功');
        $debugCode = (string) ($sendPhone['data']['data']['debug_code'] ?? '');
        check(strlen($debugCode) === 6, '测试环境应返回 6 位调试验证码');
        $verifyBlocked = api('POST', '/api/v1/auth/phone/login', ['phone' => $newPhone, 'code' => $debugCode]);
        check($verifyBlocked['status'] === 403, '关闭手机自动注册后新手机号登录应返回 403，实际 ' . $verifyBlocked['status']);

        // G. 关闭手机号登录 -> 发送验证码直接 403
        login('admin@example.com', 'TestAdmin@123');
        $save3 = http('POST', '/admin/auth-settings', [
            '_token' => csrf_token('/admin/auth-settings'),
            'allow_register' => '1',
            'email_login_enabled' => '1',
            'email_register_enabled' => '1',
            'require_email_verify' => '0',
            'password_reset_enabled' => '1',
            'password_min' => '10',
            'login_max_attempts' => '5',
            'mail_driver' => 'log',
            'mail_from_name' => '云叙台',
            'mail_from_address' => 'no-reply@example.com',
            'mail_smtp_port' => '587',
            'mail_smtp_encryption' => 'starttls',
            'mail_smtp_timeout' => '10',
            'phone_login_enabled' => '0',
            'phone_auto_register' => '0',
            'sms_driver' => 'log',
            'sms_sign_name' => '云叙台',
            'wechat_login_enabled' => '1',
            'wechat_qr_enabled' => '1',
            'wechat_miniapp_enabled' => '1',
            'wechat_auto_register' => '1',
            'wechat_subscribe_driver' => 'log',
        ], [], false);
        check($save3['status'] === 302, '关闭手机号登录保存失败');
        logout();

        $phoneDisabled = api('POST', '/api/v1/auth/phone/send', ['phone' => '13800001234']);
        check($phoneDisabled['status'] === 403, '关闭手机号登录后发送验证码应返回 403，实际 ' . $phoneDisabled['status']);
    } finally {
        $cleanupAuthSettings();
        if (isset($unverifiedId) && $unverifiedId > 0) {
            Db::query('DELETE FROM users WHERE id = ?', [$unverifiedId]);
        }
        logout();
    }
});
