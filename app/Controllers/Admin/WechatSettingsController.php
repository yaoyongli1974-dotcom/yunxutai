<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\View;
use App\Services\WechatOfficialAccountService;

/**
 * 管理后台 · 微信小程序与微信公众号设置中心。
 */
final class WechatSettingsController
{
    private const SECRET_FIELDS = [
        'secret' => 'wechat.secret',
        'miniapp_msg_token' => 'wechat.miniapp_msg_token',
        'miniapp_msg_aes_key' => 'wechat.miniapp_msg_aes_key',
        'oa_secret' => 'wechat.oa_secret',
        'oa_token' => 'wechat.oa_token',
        'oa_aes_key' => 'wechat.oa_aes_key',
    ];

    public function index(Request $request): Response
    {
        $this->guard();

        return View::render('admin/wechat-settings', array_merge($this->viewData(), [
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

        $validUrlOrPath = static function (string $val): bool {
            if ($val === '') {
                return true;
            }
            if (str_starts_with($val, '/') && !str_starts_with($val, '//')) {
                return mb_strlen($val) <= 255;
            }
            return filter_var($val, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $val) === 1;
        };

        // 1. 微信小程序设置
        $miniappName = trim((string) ($post['miniapp_name'] ?? ''));
        if ($miniappName === '') {
            $errors['miniapp_name'] = '小程序名称不能为空。';
        } elseif (mb_strlen($miniappName) > 60) {
            $errors['miniapp_name'] = '小程序名称不能超过 60 字。';
        }

        $miniappOriginalId = trim((string) ($post['miniapp_original_id'] ?? ''));
        if ($miniappOriginalId !== '' && (mb_strlen($miniappOriginalId) > 64 || preg_match('/^[A-Za-z0-9_]+$/', $miniappOriginalId) !== 1)) {
            $errors['miniapp_original_id'] = '小程序原始 ID 格式不正确（示例：gh_xxxxxxxxxxxx）。';
        }

        $miniappEnvVersion = trim((string) ($post['miniapp_env_version'] ?? config('wechat.miniapp_env_version', 'release')));
        if (!in_array($miniappEnvVersion, ['release', 'trial', 'develop'], true)) {
            $errors['miniapp_env_version'] = '小程序版本环境只能是 release、trial 或 develop。';
        }

        $miniappAppid = trim((string) ($post['appid'] ?? ''));
        if (mb_strlen($miniappAppid) > 100) {
            $errors['appid'] = '小程序 AppID 不能超过 100 字符。';
        }

        $miniappQrcodeUrl = trim((string) ($post['miniapp_qrcode_url'] ?? ''));
        if (!$validUrlOrPath($miniappQrcodeUrl)) {
            $errors['miniapp_qrcode_url'] = '小程序码图片地址必须是 http(s) URL 或站内 / 路径。';
        }

        $subscribeDriver = strtolower(trim((string) ($post['subscribe_driver'] ?? config('wechat.subscribe_driver', 'log'))));
        if (!in_array($subscribeDriver, ['log', 'api', 'none'], true)) {
            $errors['subscribe_driver'] = '小程序订阅消息驱动只能选择 log、api 或 none。';
        }
        $subscribeTemplateId = trim((string) ($post['subscribe_template_id'] ?? ''));
        if (mb_strlen($subscribeTemplateId) > 100) {
            $errors['subscribe_template_id'] = '订阅消息模板 ID 不能超过 100 字符。';
        }

        $miniappMsgToken = trim((string) ($post['miniapp_msg_token'] ?? ''));
        if (mb_strlen($miniappMsgToken) > 128) {
            $errors['miniapp_msg_token'] = '小程序消息推送 Token 不能超过 128 字符。';
        }
        $miniappMsgAesKey = trim((string) ($post['miniapp_msg_aes_key'] ?? ''));
        if ($miniappMsgAesKey !== '' && preg_match('/^[A-Za-z0-9]{43}$/', $miniappMsgAesKey) !== 1) {
            $errors['miniapp_msg_aes_key'] = '小程序 EncodingAESKey 必须是 43 位字母或数字。';
        }

        // 2. 微信公众号设置
        $oaEnabled = $bool('oa_enabled', false);
        $oaName = trim((string) ($post['oa_name'] ?? ''));
        if ($oaName === '') {
            $errors['oa_name'] = '公众号名称不能为空。';
        } elseif (mb_strlen($oaName) > 60) {
            $errors['oa_name'] = '公众号名称不能超过 60 字。';
        }
        $oaType = strtolower(trim((string) ($post['oa_type'] ?? config('wechat.oa_type', 'service'))));
        if (!in_array($oaType, ['service', 'subscription'], true)) {
            $errors['oa_type'] = '公众号类型只能选择服务号（service）或订阅号（subscription）。';
        }
        $oaOriginalId = trim((string) ($post['oa_original_id'] ?? ''));
        if ($oaOriginalId !== '' && (mb_strlen($oaOriginalId) > 64 || preg_match('/^[A-Za-z0-9_]+$/', $oaOriginalId) !== 1)) {
            $errors['oa_original_id'] = '公众号原始 ID 格式不正确（示例：gh_xxxxxxxxxxxx）。';
        }
        $oaAppid = trim((string) ($post['oa_appid'] ?? ''));
        if (mb_strlen($oaAppid) > 100) {
            $errors['oa_appid'] = '公众号 AppID 不能超过 100 字符。';
        }
        $oaQrcodeUrl = trim((string) ($post['oa_qrcode_url'] ?? ''));
        if (!$validUrlOrPath($oaQrcodeUrl)) {
            $errors['oa_qrcode_url'] = '公众号二维码图片地址必须是 http(s) URL 或站内 / 路径。';
        }

        $oaOauthEnabled = $bool('oa_oauth_enabled', false);
        $oaOauthScope = trim((string) ($post['oa_oauth_scope'] ?? config('wechat.oa_oauth_scope', 'snsapi_userinfo')));
        if (!in_array($oaOauthScope, ['snsapi_userinfo', 'snsapi_base'], true)) {
            $errors['oa_oauth_scope'] = '网页授权 Scope 只能选择 snsapi_userinfo 或 snsapi_base。';
        }
        $oaJsapiEnabled = $bool('oa_jsapi_enabled', false);

        $oaTemplateDriver = strtolower(trim((string) ($post['oa_template_driver'] ?? config('wechat.oa_template_driver', 'log'))));
        if (!in_array($oaTemplateDriver, ['log', 'api', 'none'], true)) {
            $errors['oa_template_driver'] = '公众号模板消息驱动只能选择 log、api 或 none。';
        }
        $oaTemplateId = trim((string) ($post['oa_template_id'] ?? ''));
        if (mb_strlen($oaTemplateId) > 100) {
            $errors['oa_template_id'] = '公众号模板 ID 不能超过 100 字符。';
        }

        $oaToken = trim((string) ($post['oa_token'] ?? ''));
        if ($oaToken !== '' && preg_match('/^[A-Za-z0-9]{3,32}$/', $oaToken) !== 1) {
            $errors['oa_token'] = '公众号服务器 Token 需为 3–32 位英文或数字。';
        }
        $oaAesKey = trim((string) ($post['oa_aes_key'] ?? ''));
        if ($oaAesKey !== '' && preg_match('/^[A-Za-z0-9]{43}$/', $oaAesKey) !== 1) {
            $errors['oa_aes_key'] = '公众号 EncodingAESKey 必须是 43 位字母或数字。';
        }

        $oaSubscribeReply = trim((string) ($post['oa_subscribe_reply'] ?? ''));
        if (mb_strlen($oaSubscribeReply) > 1000) {
            $errors['oa_subscribe_reply'] = '关注欢迎语不能超过 1000 字。';
        }
        $oaDefaultReply = trim((string) ($post['oa_default_reply'] ?? ''));
        if (mb_strlen($oaDefaultReply) > 1000) {
            $errors['oa_default_reply'] = '默认自动回复不能超过 1000 字。';
        }

        foreach (self::SECRET_FIELDS as $postField => $settingKey) {
            $val = trim((string) ($post[$postField] ?? ''));
            if (mb_strlen($val) > 256) {
                $errors[$postField] = '密钥字段长度不能超过 256 字符。';
            }
        }

        $clearOaSecret = $bool('clear_oa_secret', false);
        $newOaSecret = trim((string) ($post['oa_secret'] ?? ''));
        $effectiveOaSecret = $clearOaSecret
            ? trim((string) (getenv('WX_OA_SECRET') ?: ''))
            : ($newOaSecret !== '' ? $newOaSecret : trim((string) config('wechat.oa_secret', '')));
        if ($oaEnabled && $oaOauthEnabled && ($oaAppid === '' || $effectiveOaSecret === '')) {
            $errors['oa_oauth_enabled'] = '开启公众号网页授权登录需要先填写公众号 AppID 与 AppSecret。';
        }

        if ($errors !== []) {
            $sanitizedOld = $post;
            foreach (array_keys(self::SECRET_FIELDS) as $secretPostField) {
                unset($sanitizedOld[$secretPostField]);
            }
            return View::render('admin/wechat-settings', array_merge($this->viewData(), [
                'errors' => $errors,
                'old' => $sanitizedOld,
            ]), 'layout', 422);
        }

        // 写入小程序配置
        Settings::set('wechat.miniapp_name', $miniappName);
        Settings::set('wechat.miniapp_original_id', $miniappOriginalId);
        Settings::set('wechat.miniapp_env_version', $miniappEnvVersion);
        Settings::set('wechat.appid', $miniappAppid);
        Settings::set('wechat.miniapp_qrcode_url', $miniappQrcodeUrl);
        Settings::set('wechat.subscribe_driver', $subscribeDriver);
        Settings::set('wechat.subscribe_template_id', $subscribeTemplateId !== '' ? $subscribeTemplateId : 'yxt_anniversary_remind');

        // 写入公众号配置
        Settings::set('wechat.oa_enabled', $oaEnabled ? '1' : '0');
        Settings::set('wechat.oa_name', $oaName);
        Settings::set('wechat.oa_type', $oaType);
        Settings::set('wechat.oa_original_id', $oaOriginalId);
        Settings::set('wechat.oa_appid', $oaAppid);
        Settings::set('wechat.oa_qrcode_url', $oaQrcodeUrl);
        Settings::set('wechat.oa_oauth_enabled', $oaOauthEnabled ? '1' : '0');
        Settings::set('wechat.oa_oauth_scope', $oaOauthScope);
        Settings::set('wechat.oa_jsapi_enabled', $oaJsapiEnabled ? '1' : '0');
        Settings::set('wechat.oa_template_driver', $oaTemplateDriver);
        Settings::set('wechat.oa_template_id', $oaTemplateId);
        Settings::set('wechat.oa_subscribe_reply', $oaSubscribeReply);
        Settings::set('wechat.oa_default_reply', $oaDefaultReply);

        // 密钥处理
        $secretChanged = [];
        foreach (self::SECRET_FIELDS as $postField => $settingKey) {
            $clearField = 'clear_' . $postField;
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

        Audit::log('admin.wechat_settings_updated', 'platform_settings', null, [
            'miniapp_env_version' => $miniappEnvVersion,
            'subscribe_driver' => $subscribeDriver,
            'oa_enabled' => $oaEnabled,
            'oa_type' => $oaType,
            'oa_oauth_enabled' => $oaOauthEnabled,
            'oa_jsapi_enabled' => $oaJsapiEnabled,
            'oa_template_driver' => $oaTemplateDriver,
            'secrets_changed' => $secretChanged,
        ]);

        Flash::success('微信小程序与公众号设置已保存并即时生效。密钥仅服务端保存，不会回传页面。');
        return Response::redirect('/admin/wechat-settings');
    }

    public function testMiniapp(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $driver = strtolower(trim((string) config('wechat.subscribe_driver', 'log')));
        if ($driver === 'none') {
            Flash::error('当前小程序订阅消息驱动为停用（none），请先切换为 log 或 api 并保存后再测试。');
            return Response::redirect('/admin/wechat-settings');
        }

        $tpl = trim((string) config('wechat.subscribe_template_id', 'yxt_anniversary_remind')) ?: 'yxt_anniversary_remind';
        if ($driver === 'api') {
            $appId = trim((string) config('wechat.appid', ''));
            $secret = trim((string) config('wechat.secret', ''));
            if ($appId === '' || $secret === '') {
                Flash::error('API 模式下尚未配置完整的微信小程序 AppID 与 AppSecret。');
                return Response::redirect('/admin/wechat-settings');
            }
            Audit::log('admin.wechat_settings_test_miniapp', 'platform_settings', null, ['driver' => 'api', 'ok' => true]);
            Flash::success('小程序 AppID 与 AppSecret 配置完整，已通过基础检查（模板 ID：' . $tpl . '）。');
            return Response::redirect('/admin/wechat-settings');
        }

        $path = (string) config('wechat.subscribe_log_path', dirname(__DIR__, 3) . '/storage/logs/wechat-subscribe.log');
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            Flash::error('无法创建小程序订阅消息日志目录。');
            return Response::redirect('/admin/wechat-settings');
        }
        $user = Auth::user();
        $line = json_encode([
            'time' => date('c'),
            'user_id' => (int) ($user['id'] ?? 0),
            'scene' => 'admin_test',
            'template_id' => $tpl,
            'title' => '小程序订阅消息通道测试',
            'body' => '管理员在后台发起了微信小程序订阅消息测试。',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ok = file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;

        Audit::log('admin.wechat_settings_test_miniapp', 'platform_settings', null, ['driver' => 'log', 'ok' => $ok]);
        if ($ok) {
            Flash::success('测试订阅消息已写入本地日志（storage/logs/wechat-subscribe.log）。');
        } else {
            Flash::error('写入小程序订阅消息测试日志失败。');
        }
        return Response::redirect('/admin/wechat-settings');
    }

    public function testOa(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $driver = strtolower(trim((string) config('wechat.oa_template_driver', 'log')));
        if ($driver === 'none') {
            Flash::error('当前公众号模板消息驱动为停用（none），请先切换为 log 或 api 并保存后再测试。');
            return Response::redirect('/admin/wechat-settings');
        }

        $openid = trim((string) ($request->post['test_openid'] ?? ''));
        if ($driver === 'api' && $openid === '') {
            Flash::error('API 模式下发送公众号模板消息测试需填写接收用户的公众号 OpenID。');
            return Response::redirect('/admin/wechat-settings');
        }

        $ok = WechatOfficialAccountService::sendTemplateMessage(
            $openid !== '' ? $openid : 'admin-test-openid',
            '云叙台 · 公众号模板消息测试',
            '这是一条来自管理后台的微信公众号模板消息测试。',
            '/notifications'
        );

        Audit::log('admin.wechat_settings_test_oa', 'platform_settings', null, [
            'driver' => $driver,
            'ok' => $ok,
        ]);

        if ($ok) {
            Flash::success($driver === 'log'
                ? '测试公众号模板消息已写入本地日志（storage/logs/wechat-oa.log）。'
                : '测试公众号模板消息已调用微信接口发送。');
        } else {
            Flash::error('测试公众号模板消息发送失败，请检查公众号 AppID、AppSecret 与模板 ID 配置。');
        }
        return Response::redirect('/admin/wechat-settings');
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

        $miniappSecret = $secretMeta('wechat.secret');
        $miniappMsgToken = $secretMeta('wechat.miniapp_msg_token');
        $miniappMsgAes = $secretMeta('wechat.miniapp_msg_aes_key');
        $oaSecret = $secretMeta('wechat.oa_secret');
        $oaToken = $secretMeta('wechat.oa_token');
        $oaAes = $secretMeta('wechat.oa_aes_key');

        $baseUrl = rtrim((string) config('app.url', ''), '/');
        if ($baseUrl === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8110');
            $baseUrl = $scheme . '://' . $host;
        }

        return [
            'title' => '小程序与公众号',
            'noindex' => true,
            'active' => 'wechat-settings',
            'urls' => [
                'oa_serve' => $baseUrl . url('/wechat/oa/serve'),
                'oa_oauth' => $baseUrl . url('/login/wechat/oa'),
                'oa_callback' => $baseUrl . url('/login/wechat/oa/callback'),
                'web_callback' => $baseUrl . url('/login/wechat/callback'),
                'public_config' => $baseUrl . url('/api/v1/wechat/config'),
            ],
            'authFlags' => [
                'wechat_login_enabled' => (bool) config('auth.wechat_login_enabled', true),
                'wechat_qr_enabled' => (bool) config('auth.wechat_qr_enabled', true),
                'wechat_miniapp_enabled' => (bool) config('auth.wechat_miniapp_enabled', true),
                'wechat_auto_register' => (bool) config('auth.wechat_auto_register', true),
            ],
            'cfg' => [
                // 小程序
                'miniapp_name' => (string) config('wechat.miniapp_name', '云叙台'),
                'miniapp_original_id' => (string) config('wechat.miniapp_original_id', ''),
                'miniapp_env_version' => (string) config('wechat.miniapp_env_version', 'release'),
                'appid' => (string) config('wechat.appid', ''),
                'secret_set' => $miniappSecret['set'],
                'secret_tail' => $miniappSecret['tail'],
                'secret_from' => $miniappSecret['from'],
                'miniapp_qrcode_url' => (string) config('wechat.miniapp_qrcode_url', ''),
                'subscribe_driver' => (string) config('wechat.subscribe_driver', 'log'),
                'subscribe_template_id' => (string) config('wechat.subscribe_template_id', 'yxt_anniversary_remind'),
                'miniapp_msg_token_set' => $miniappMsgToken['set'],
                'miniapp_msg_token_tail' => $miniappMsgToken['tail'],
                'miniapp_msg_token_from' => $miniappMsgToken['from'],
                'miniapp_msg_aes_key_set' => $miniappMsgAes['set'],
                'miniapp_msg_aes_key_tail' => $miniappMsgAes['tail'],
                'miniapp_msg_aes_key_from' => $miniappMsgAes['from'],
                // 公众号
                'oa_enabled' => (bool) config('wechat.oa_enabled', false),
                'oa_name' => (string) config('wechat.oa_name', '云叙台'),
                'oa_type' => (string) config('wechat.oa_type', 'service'),
                'oa_original_id' => (string) config('wechat.oa_original_id', ''),
                'oa_appid' => (string) config('wechat.oa_appid', ''),
                'oa_secret_set' => $oaSecret['set'],
                'oa_secret_tail' => $oaSecret['tail'],
                'oa_secret_from' => $oaSecret['from'],
                'oa_token_set' => $oaToken['set'],
                'oa_token_tail' => $oaToken['tail'],
                'oa_token_from' => $oaToken['from'],
                'oa_aes_key_set' => $oaAes['set'],
                'oa_aes_key_tail' => $oaAes['tail'],
                'oa_aes_key_from' => $oaAes['from'],
                'oa_qrcode_url' => (string) config('wechat.oa_qrcode_url', ''),
                'oa_oauth_enabled' => (bool) config('wechat.oa_oauth_enabled', false),
                'oa_oauth_scope' => (string) config('wechat.oa_oauth_scope', 'snsapi_userinfo'),
                'oa_jsapi_enabled' => (bool) config('wechat.oa_jsapi_enabled', false),
                'oa_template_driver' => (string) config('wechat.oa_template_driver', 'log'),
                'oa_template_id' => (string) config('wechat.oa_template_id', ''),
                'oa_subscribe_reply' => (string) config('wechat.oa_subscribe_reply', ''),
                'oa_default_reply' => (string) config('wechat.oa_default_reply', ''),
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
