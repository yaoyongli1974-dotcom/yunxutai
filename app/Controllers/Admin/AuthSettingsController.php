<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Notify;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Sms;
use App\Core\View;
use App\Services\PhoneAuthService;

/**
 * 管理后台 · 账号、邮箱、手机短信与微信注册登录设置。
 */
final class AuthSettingsController
{
    private const SECRET_FIELDS = [
        'mail_smtp_password' => 'mail.smtp_password',
        'sms_webhook_token' => 'sms.webhook_token',
        'wechat_secret' => 'wechat.secret',
        'wechat_web_secret' => 'wechat.web_secret',
    ];

    public function index(Request $request): Response
    {
        $this->guard();

        return View::render('admin/auth-settings', array_merge($this->viewData(), [
            'errors' => [],
            'old' => [],
        ]));
    }

    public function save(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $post = $request->post;
        $errors = [];

        $bool = static function (string $field, bool $default) use ($post): bool {
            if (!array_key_exists($field, $post)) {
                return $default;
            }
            return filter_var($post[$field], FILTER_VALIDATE_BOOL);
        };

        $allowRegister = $bool('allow_register', true);
        $emailLoginEnabled = $bool('email_login_enabled', true);
        $emailRegisterEnabled = $bool('email_register_enabled', true);
        $requireEmailVerify = $bool('require_email_verify', false);
        $passwordResetEnabled = $bool('password_reset_enabled', true);
        $phoneLoginEnabled = $bool('phone_login_enabled', true);
        $phoneAutoRegister = $bool('phone_auto_register', true);
        $wechatLoginEnabled = $bool('wechat_login_enabled', true);
        $wechatQrEnabled = $bool('wechat_qr_enabled', true);
        $wechatMiniappEnabled = $bool('wechat_miniapp_enabled', true);
        $wechatAutoRegister = $bool('wechat_auto_register', true);

        if (!$emailLoginEnabled && !$phoneLoginEnabled && !$wechatLoginEnabled) {
            $errors['email_login_enabled'] = '邮箱登录、手机号登录与微信登录至少保留一项开启，避免无法登录后台。';
        }

        $passwordMin = filter_var($post['password_min'] ?? config('auth.password_min', 10), FILTER_VALIDATE_INT);
        if ($passwordMin === false || $passwordMin < 8 || $passwordMin > 32) {
            $errors['password_min'] = '密码最小长度需在 8–32 位之间。';
        }
        $loginMaxAttempts = filter_var($post['login_max_attempts'] ?? config('auth.login_max_attempts', 5), FILTER_VALIDATE_INT);
        if ($loginMaxAttempts === false || $loginMaxAttempts < 3 || $loginMaxAttempts > 20) {
            $errors['login_max_attempts'] = '连续失败锁定次数需在 3–20 次之间。';
        }

        // 邮箱发信设置
        $mailDriver = strtolower(trim((string) ($post['mail_driver'] ?? config('mail.driver', 'log'))));
        if (!in_array($mailDriver, ['log', 'smtp', 'none'], true)) {
            $errors['mail_driver'] = '邮件驱动只能选择 log、smtp 或 none。';
        }
        $mailFromName = trim((string) ($post['mail_from_name'] ?? ''));
        if ($mailFromName === '') {
            $errors['mail_from_name'] = '发件人显示名称不能为空。';
        } elseif (mb_strlen($mailFromName) > 80) {
            $errors['mail_from_name'] = '发件人显示名称不能超过 80 字。';
        }
        $mailFromAddress = trim((string) ($post['mail_from_address'] ?? ''));
        if ($mailFromAddress === '' || filter_var($mailFromAddress, FILTER_VALIDATE_EMAIL) === false) {
            $errors['mail_from_address'] = '发件邮箱地址格式不正确。';
        }
        $mailSmtpHost = trim((string) ($post['mail_smtp_host'] ?? ''));
        if (mb_strlen($mailSmtpHost) > 190) {
            $errors['mail_smtp_host'] = 'SMTP 服务器地址过长。';
        }
        $mailSmtpPort = filter_var($post['mail_smtp_port'] ?? config('mail.smtp_port', 587), FILTER_VALIDATE_INT);
        if ($mailSmtpPort === false || $mailSmtpPort < 1 || $mailSmtpPort > 65535) {
            $errors['mail_smtp_port'] = 'SMTP 端口需在 1–65535 之间。';
        }
        $mailSmtpUsername = trim((string) ($post['mail_smtp_username'] ?? ''));
        if (mb_strlen($mailSmtpUsername) > 190) {
            $errors['mail_smtp_username'] = 'SMTP 用户名过长。';
        }
        $mailSmtpEncryption = strtolower(trim((string) ($post['mail_smtp_encryption'] ?? config('mail.smtp_encryption', 'starttls'))));
        if (!in_array($mailSmtpEncryption, ['starttls', 'ssl', 'none'], true)) {
            $errors['mail_smtp_encryption'] = 'SMTP 加密方式只能选择 starttls、ssl 或 none。';
        }
        $mailSmtpTimeout = filter_var($post['mail_smtp_timeout'] ?? config('mail.smtp_timeout', 10), FILTER_VALIDATE_INT);
        if ($mailSmtpTimeout === false || $mailSmtpTimeout < 3 || $mailSmtpTimeout > 60) {
            $errors['mail_smtp_timeout'] = 'SMTP 超时需在 3–60 秒之间。';
        }
        if ($mailDriver === 'smtp' && $mailSmtpHost === '') {
            $errors['mail_smtp_host'] = '选择 SMTP 发信时必须填写 SMTP 服务器地址。';
        }
        if ($mailDriver === 'smtp' && $mailSmtpEncryption === 'none' && $mailSmtpUsername !== '') {
            $errors['mail_smtp_encryption'] = 'SMTP 配置了认证用户名时必须使用 starttls 或 ssl 加密。';
        }

        // 手机短信设置
        $smsDriver = strtolower(trim((string) ($post['sms_driver'] ?? config('sms.driver', 'log'))));
        if (!in_array($smsDriver, ['log', 'webhook', 'none'], true)) {
            $errors['sms_driver'] = '短信通道只能选择 log、webhook 或 none。';
        }
        $smsSignName = trim((string) ($post['sms_sign_name'] ?? ''));
        if ($smsSignName === '') {
            $errors['sms_sign_name'] = '短信签名不能为空。';
        } elseif (mb_strlen($smsSignName) > 32) {
            $errors['sms_sign_name'] = '短信签名不能超过 32 字。';
        }
        $smsWebhookUrl = trim((string) ($post['sms_webhook_url'] ?? ''));
        if ($smsWebhookUrl !== '' && (filter_var($smsWebhookUrl, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $smsWebhookUrl))) {
            $errors['sms_webhook_url'] = '短信 Webhook 地址必须是合法的 http(s) URL。';
        }
        if ($smsDriver === 'webhook' && $smsWebhookUrl === '') {
            $errors['sms_webhook_url'] = '选择 Webhook 短信网关时必须填写接口地址。';
        }

        // 微信设置
        $wechatAppid = trim((string) ($post['wechat_appid'] ?? ''));
        $wechatWebAppid = trim((string) ($post['wechat_web_appid'] ?? ''));
        $wechatWebRedirectUri = trim((string) ($post['wechat_web_redirect_uri'] ?? ''));
        $wechatSubscribeDriver = strtolower(trim((string) ($post['wechat_subscribe_driver'] ?? config('wechat.subscribe_driver', 'log'))));
        $wechatSubscribeTpl = trim((string) ($post['wechat_subscribe_template_id'] ?? ''));

        if (mb_strlen($wechatAppid) > 100) {
            $errors['wechat_appid'] = '小程序 AppID 不能超过 100 字符。';
        }
        if (mb_strlen($wechatWebAppid) > 100) {
            $errors['wechat_web_appid'] = '开放平台网站应用 AppID 不能超过 100 字符。';
        }
        if ($wechatWebRedirectUri !== '' && (filter_var($wechatWebRedirectUri, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $wechatWebRedirectUri))) {
            $errors['wechat_web_redirect_uri'] = '网站应用回调地址必须是合法的 http(s) URL。';
        }
        if (!in_array($wechatSubscribeDriver, ['log', 'api', 'none'], true)) {
            $errors['wechat_subscribe_driver'] = '微信订阅消息驱动只能选择 log、api 或 none。';
        }
        if (mb_strlen($wechatSubscribeTpl) > 100) {
            $errors['wechat_subscribe_template_id'] = '订阅消息模板 ID 不能超过 100 字符。';
        }

        // 密钥字段长度检查（仅检查非空提交）
        foreach (self::SECRET_FIELDS as $postField => $settingKey) {
            $secretVal = trim((string) ($post[$postField] ?? ''));
            if (mb_strlen($secretVal) > 256) {
                $errors[$postField] = '密钥长度不能超过 256 字符。';
            }
        }

        if ($errors !== []) {
            $sanitizedOld = $post;
            foreach (array_keys(self::SECRET_FIELDS) as $secretPostField) {
                unset($sanitizedOld[$secretPostField]);
            }
            return View::render('admin/auth-settings', array_merge($this->viewData(), [
                'errors' => $errors,
                'old' => $sanitizedOld,
            ]), 'layout', 422);
        }

        // 写入账号安全与开关
        Settings::set('auth.allow_register', $allowRegister ? '1' : '0');
        Settings::set('auth.email_login_enabled', $emailLoginEnabled ? '1' : '0');
        Settings::set('auth.email_register_enabled', $emailRegisterEnabled ? '1' : '0');
        Settings::set('auth.require_email_verify', $requireEmailVerify ? '1' : '0');
        Settings::set('auth.password_reset_enabled', $passwordResetEnabled ? '1' : '0');
        Settings::set('auth.password_min', (string) $passwordMin);
        Settings::set('auth.login_max_attempts', (string) $loginMaxAttempts);
        Settings::set('auth.phone_login_enabled', $phoneLoginEnabled ? '1' : '0');
        Settings::set('auth.phone_auto_register', $phoneAutoRegister ? '1' : '0');
        Settings::set('auth.wechat_login_enabled', $wechatLoginEnabled ? '1' : '0');
        Settings::set('auth.wechat_qr_enabled', $wechatQrEnabled ? '1' : '0');
        Settings::set('auth.wechat_miniapp_enabled', $wechatMiniappEnabled ? '1' : '0');
        Settings::set('auth.wechat_auto_register', $wechatAutoRegister ? '1' : '0');

        // 写入邮箱设置
        Settings::set('mail.driver', $mailDriver);
        Settings::set('mail.from_name', $mailFromName);
        Settings::set('mail.from_address', $mailFromAddress);
        Settings::set('mail.smtp_host', $mailSmtpHost);
        Settings::set('mail.smtp_port', (string) $mailSmtpPort);
        Settings::set('mail.smtp_username', $mailSmtpUsername);
        Settings::set('mail.smtp_encryption', $mailSmtpEncryption);
        Settings::set('mail.smtp_timeout', (string) $mailSmtpTimeout);

        // 写入短信设置
        Settings::set('sms.driver', $smsDriver);
        Settings::set('sms.sign_name', $smsSignName);
        Settings::set('sms.webhook_url', $smsWebhookUrl);

        // 写入微信设置
        Settings::set('wechat.appid', $wechatAppid);
        Settings::set('wechat.web_appid', $wechatWebAppid);
        Settings::set('wechat.web_redirect_uri', $wechatWebRedirectUri);
        Settings::set('wechat.subscribe_driver', $wechatSubscribeDriver);
        Settings::set('wechat.subscribe_template_id', $wechatSubscribeTpl !== '' ? $wechatSubscribeTpl : 'yxt_anniversary_remind');

        // 密钥处理：勾选清空回退 .env；非空输入覆盖；留空保持不变
        $secretChanged = [];
        $clearMap = [
            'mail_smtp_password' => 'clear_mail_smtp_password',
            'sms_webhook_token' => 'clear_sms_webhook_token',
            'wechat_secret' => 'clear_wechat_secret',
            'wechat_web_secret' => 'clear_wechat_web_secret',
        ];
        foreach (self::SECRET_FIELDS as $postField => $settingKey) {
            $clearField = $clearMap[$postField];
            $shouldClear = $bool($clearField, false);
            $newVal = trim((string) ($post[$postField] ?? ''));
            if ($shouldClear) {
                Settings::set($settingKey, null);
                $secretChanged[] = $settingKey . ':cleared';
            } elseif ($newVal !== '') {
                Settings::set($settingKey, $newVal);
                $secretChanged[] = $settingKey . ':updated';
            }
        }

        Audit::log('admin.auth_settings_updated', 'platform_settings', null, [
            'allow_register' => $allowRegister,
            'email_login_enabled' => $emailLoginEnabled,
            'email_register_enabled' => $emailRegisterEnabled,
            'require_email_verify' => $requireEmailVerify,
            'password_reset_enabled' => $passwordResetEnabled,
            'password_min' => (int) $passwordMin,
            'login_max_attempts' => (int) $loginMaxAttempts,
            'phone_login_enabled' => $phoneLoginEnabled,
            'phone_auto_register' => $phoneAutoRegister,
            'wechat_login_enabled' => $wechatLoginEnabled,
            'wechat_qr_enabled' => $wechatQrEnabled,
            'wechat_miniapp_enabled' => $wechatMiniappEnabled,
            'wechat_auto_register' => $wechatAutoRegister,
            'mail_driver' => $mailDriver,
            'sms_driver' => $smsDriver,
            'wechat_subscribe_driver' => $wechatSubscribeDriver,
            'secrets_changed' => $secretChanged,
        ]);

        Flash::success('账号、邮箱、短信与微信注册登录设置已保存并即时生效。密钥仅服务端存储，不会在页面与日志中回传。');
        return Response::redirect('/admin/auth-settings');
    }

    public function testMail(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $to = mb_strtolower(trim((string) ($request->post['test_email'] ?? '')));
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            Flash::error('请填写有效的测试收件邮箱地址。');
            return Response::redirect('/admin/auth-settings');
        }

        $driver = strtolower(trim((string) config('mail.driver', 'log')));
        if ($driver === 'none') {
            Flash::error('当前邮件驱动已设为停用（none），请先切换为 log 或 smtp 并保存设置后再测试。');
            return Response::redirect('/admin/auth-settings');
        }

        $ok = Notify::send(
            $to,
            '云叙台 · 邮件通道测试',
            "你好：\n\n这是一封来自云叙台管理后台的邮件通道测试邮件（当前驱动：{$driver}）。\n发送时间：" . date('Y-m-d H:i:s')
        );

        Audit::log('admin.auth_settings_test_mail', 'platform_settings', null, [
            'driver' => $driver,
            'ok' => $ok,
        ]);

        if ($ok) {
            Flash::success($driver === 'log'
                ? '测试邮件已写入本地邮件日志（storage/logs/mail.log）。'
                : '测试邮件已通过 SMTP 发送到 ' . $to . '。');
        } else {
            Flash::error('测试邮件发送失败，请检查邮件驱动与 SMTP 参数（详细原因见服务器错误日志）。');
        }
        return Response::redirect('/admin/auth-settings');
    }

    public function testSms(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $rawPhone = trim((string) ($request->post['test_phone'] ?? ''));
        try {
            $phone = PhoneAuthService::normalizePhone($rawPhone);
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
            return Response::redirect('/admin/auth-settings');
        }

        $driver = strtolower(trim((string) config('sms.driver', 'log')));
        if ($driver === 'none') {
            Flash::error('当前短信通道已设为停用（none），请先切换为 log 或 webhook 并保存设置后再测试。');
            return Response::redirect('/admin/auth-settings');
        }

        $ok = Sms::send($phone, '这是一条来自云叙台管理后台的短信通道测试消息。', 'admin_test');

        Audit::log('admin.auth_settings_test_sms', 'platform_settings', null, [
            'driver' => $driver,
            'phone_tail' => substr($phone, -4),
            'ok' => $ok,
        ]);

        if ($ok) {
            Flash::success($driver === 'log'
                ? '测试短信已写入本地短信日志（storage/logs/sms.log）。'
                : '测试短信已投递到 Webhook 网关。');
        } else {
            Flash::error('测试短信发送失败，请检查短信通道及 Webhook 地址配置。');
        }
        return Response::redirect('/admin/auth-settings');
    }

    /**
     * @return array<string,mixed>
     */
    private function viewData(): array
    {
        $secretMeta = static function (string $key): array {
            $val = trim((string) config($key, ''));
            return [
                'set' => $val !== '',
                'tail' => $val !== '' ? mb_substr($val, -4) : '',
                'from' => Settings::get($key) !== null ? '后台设置' : '环境变量',
            ];
        };

        $mailSmtpPwd = $secretMeta('mail.smtp_password');
        $smsToken = $secretMeta('sms.webhook_token');
        $wxSecret = $secretMeta('wechat.secret');
        $wxWebSecret = $secretMeta('wechat.web_secret');

        $admin = Auth::user();

        return [
            'title' => '注册与登录设置',
            'noindex' => true,
            'active' => 'auth-settings',
            'adminEmail' => (string) ($admin['email'] ?? ''),
            'cfg' => [
                // 账号策略
                'allow_register' => (bool) config('auth.allow_register', true),
                'email_login_enabled' => (bool) config('auth.email_login_enabled', true),
                'email_register_enabled' => (bool) config('auth.email_register_enabled', true),
                'require_email_verify' => (bool) config('auth.require_email_verify', false),
                'password_reset_enabled' => (bool) config('auth.password_reset_enabled', true),
                'password_min' => (int) config('auth.password_min', config('security.password_min', 10)),
                'login_max_attempts' => (int) config('auth.login_max_attempts', config('security.login_max_attempts', 5)),
                'phone_login_enabled' => (bool) config('auth.phone_login_enabled', true),
                'phone_auto_register' => (bool) config('auth.phone_auto_register', true),
                'wechat_login_enabled' => (bool) config('auth.wechat_login_enabled', true),
                'wechat_qr_enabled' => (bool) config('auth.wechat_qr_enabled', true),
                'wechat_miniapp_enabled' => (bool) config('auth.wechat_miniapp_enabled', true),
                'wechat_auto_register' => (bool) config('auth.wechat_auto_register', true),
                // 邮箱
                'mail_driver' => (string) config('mail.driver', 'log'),
                'mail_from_name' => (string) config('mail.from_name', '云叙台'),
                'mail_from_address' => (string) config('mail.from_address', 'no-reply@example.com'),
                'mail_smtp_host' => (string) config('mail.smtp_host', ''),
                'mail_smtp_port' => (int) config('mail.smtp_port', 587),
                'mail_smtp_username' => (string) config('mail.smtp_username', ''),
                'mail_smtp_encryption' => (string) config('mail.smtp_encryption', 'starttls'),
                'mail_smtp_timeout' => (int) config('mail.smtp_timeout', 10),
                'mail_smtp_password_set' => $mailSmtpPwd['set'],
                'mail_smtp_password_tail' => $mailSmtpPwd['tail'],
                'mail_smtp_password_from' => $mailSmtpPwd['from'],
                // 短信
                'sms_driver' => (string) config('sms.driver', 'log'),
                'sms_sign_name' => (string) config('sms.sign_name', '云叙台'),
                'sms_webhook_url' => (string) config('sms.webhook_url', ''),
                'sms_webhook_token_set' => $smsToken['set'],
                'sms_webhook_token_tail' => $smsToken['tail'],
                'sms_webhook_token_from' => $smsToken['from'],
                // 微信
                'wechat_appid' => (string) config('wechat.appid', ''),
                'wechat_secret_set' => $wxSecret['set'],
                'wechat_secret_tail' => $wxSecret['tail'],
                'wechat_secret_from' => $wxSecret['from'],
                'wechat_web_appid' => (string) config('wechat.web_appid', ''),
                'wechat_web_secret_set' => $wxWebSecret['set'],
                'wechat_web_secret_tail' => $wxWebSecret['tail'],
                'wechat_web_secret_from' => $wxWebSecret['from'],
                'wechat_web_redirect_uri' => (string) config('wechat.web_redirect_uri', ''),
                'wechat_subscribe_driver' => (string) config('wechat.subscribe_driver', 'log'),
                'wechat_subscribe_template_id' => (string) config('wechat.subscribe_template_id', 'yxt_anniversary_remind'),
            ],
        ];
    }

    private function guard(): void
    {
        if (!Auth::isAdmin()) {
            throw new HttpException(403, '无权访问');
        }
    }
}
