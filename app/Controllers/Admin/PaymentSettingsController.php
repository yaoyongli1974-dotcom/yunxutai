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
use App\Services\WechatPayService;

/**
 * 管理后台 · 支付接口设置（商业化开关 + 微信支付 v3 Native）。
 *
 * 敏感 APIv3 密钥只写不回显；生产未完成真实渠道配置时不得开启商业化。
 */
final class PaymentSettingsController
{
    private const MAX_PATH = 500;

    public function index(Request $request): Response
    {
        $this->guard();

        return View::render('admin/payment-settings', array_merge($this->viewData(), [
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

        $commerceEnabled = isset($post['commerce_enabled']) && (string) $post['commerce_enabled'] === '1';
        $driver = strtolower(trim((string) ($post['payment_driver'] ?? config('payment.driver', 'demo'))));
        if (!in_array($driver, ['demo', 'wechat'], true)) {
            $errors['payment_driver'] = '当前仅支持 demo（本地测试）或 wechat（微信支付 v3 Native）。';
        }

        $wechat = [
            'appid' => trim((string) ($post['wechat_appid'] ?? config('payment.wechat.appid', ''))),
            'mchid' => trim((string) ($post['wechat_mchid'] ?? config('payment.wechat.mchid', ''))),
            'merchant_serial' => trim((string) ($post['wechat_merchant_serial'] ?? config('payment.wechat.merchant_serial', ''))),
            'private_key_path' => trim((string) ($post['wechat_private_key_path'] ?? config('payment.wechat.private_key_path', ''))),
            'platform_serial' => trim((string) ($post['wechat_platform_serial'] ?? config('payment.wechat.platform_serial', ''))),
            'platform_public_key_path' => trim((string) ($post['wechat_platform_public_key_path'] ?? config('payment.wechat.platform_public_key_path', ''))),
            'platform_cert_path' => trim((string) ($post['wechat_platform_cert_path'] ?? config('payment.wechat.platform_cert_path', ''))),
            'notify_url' => trim((string) ($post['wechat_notify_url'] ?? config('payment.wechat.notify_url', ''))),
            'api_base' => trim((string) ($post['wechat_api_base'] ?? config('payment.wechat.api_base', 'https://api.mch.weixin.qq.com'))),
            'timeout_seconds' => trim((string) ($post['wechat_timeout_seconds'] ?? (string) config('payment.wechat.timeout_seconds', 15))),
        ];
        if ($wechat['notify_url'] === '') {
            $base = rtrim((string) config('app.url', ''), '/');
            $wechat['notify_url'] = $base !== '' ? $base . '/payments/notify/wechat' : '';
        }
        if ($wechat['api_base'] === '') {
            $wechat['api_base'] = 'https://api.mch.weixin.qq.com';
        }

        if ($wechat['appid'] !== '' && (mb_strlen($wechat['appid']) > 64 || preg_match('/^[A-Za-z0-9_-]+$/', $wechat['appid']) !== 1)) {
            $errors['wechat_appid'] = '微信支付 AppID 只能包含字母、数字、下划线和短横线，且不超过 64 字符。';
        }
        if ($wechat['mchid'] !== '' && preg_match('/^\d{6,20}$/', $wechat['mchid']) !== 1) {
            $errors['wechat_mchid'] = '微信支付商户号应为 6–20 位数字。';
        }
        if ($wechat['merchant_serial'] !== '' && (mb_strlen($wechat['merchant_serial']) > 64 || preg_match('/^[A-Za-z0-9]+$/', $wechat['merchant_serial']) !== 1)) {
            $errors['wechat_merchant_serial'] = '商户证书序列号应为字母数字，不超过 64 字符。';
        }
        if ($wechat['platform_serial'] !== '' && (mb_strlen($wechat['platform_serial']) > 64 || preg_match('/^[A-Za-z0-9]+$/', $wechat['platform_serial']) !== 1)) {
            $errors['wechat_platform_serial'] = '平台证书序列号应为字母数字，不超过 64 字符。';
        }
        foreach (['private_key_path' => 'wechat_private_key_path', 'platform_public_key_path' => 'wechat_platform_public_key_path', 'platform_cert_path' => 'wechat_platform_cert_path'] as $field => $postKey) {
            $p = $wechat[$field];
            if (mb_strlen($p) > self::MAX_PATH || preg_match('/[\r\n\0]/', $p) === 1) {
                $errors[$postKey] = '文件路径长度不能超过 500 字符，且不能包含换行或空字节。';
            }
        }
        if ($wechat['notify_url'] !== '') {
            if (filter_var($wechat['notify_url'], FILTER_VALIDATE_URL) === false) {
                $errors['wechat_notify_url'] = '回调地址必须是合法 URL。';
            } elseif ((string) config('app.env', '') === 'production' && !str_starts_with($wechat['notify_url'], 'https://')) {
                $errors['wechat_notify_url'] = '生产环境微信支付回调地址必须使用 HTTPS。';
            } elseif (!preg_match('#^https?://#i', $wechat['notify_url'])) {
                $errors['wechat_notify_url'] = '回调地址必须以 http(s) 开头。';
            }
        }
        if (filter_var($wechat['api_base'], FILTER_VALIDATE_URL) === false || preg_match('#^https?://#i', $wechat['api_base']) !== 1) {
            $errors['wechat_api_base'] = '微信支付 API 地址必须是合法 http(s) URL。';
        } elseif ((string) config('app.env', '') === 'production' && !str_starts_with($wechat['api_base'], 'https://')) {
            $errors['wechat_api_base'] = '生产环境微信支付 API 地址必须使用 HTTPS。';
        }
        $timeoutOk = preg_match('/^\d+$/', $wechat['timeout_seconds']) === 1 && (int) $wechat['timeout_seconds'] >= 3 && (int) $wechat['timeout_seconds'] <= 60;
        if (!$timeoutOk) {
            $errors['wechat_timeout_seconds'] = '超时时间须为 3–60 秒。';
        } else {
            $wechat['timeout_seconds'] = (string) (int) $wechat['timeout_seconds'];
        }

        $newApiV3Key = trim((string) ($post['wechat_api_v3_key'] ?? ''));
        if ($newApiV3Key !== '' && strlen($newApiV3Key) !== 32) {
            $errors['wechat_api_v3_key'] = '微信支付 APIv3 密钥必须为 32 字节。';
        }
        $clearApiV3Key = isset($post['clear_wechat_api_v3_key']) && (string) $post['clear_wechat_api_v3_key'] === '1';
        $existingKey = trim((string) config('payment.wechat.api_v3_key', ''));
        $envKey = trim((string) (getenv('WECHAT_PAY_API_V3_KEY') ?: ''));
        $effectiveKey = $clearApiV3Key ? $envKey : ($newApiV3Key !== '' ? $newApiV3Key : $existingKey);

        $appEnv = (string) config('app.env', 'local');
        if ($commerceEnabled && $driver === 'demo' && $appEnv === 'production') {
            $errors['payment_driver'] = '生产环境不得开启演示支付（demo）；请配置微信支付商户参数并切换为 wechat，或关闭商业化入口。';
        }
        if ($commerceEnabled && $driver === 'wechat') {
            if ($wechat['appid'] === '') {
                $errors['wechat_appid'] = '开启商业化且使用微信支付时必须填写 AppID。';
            }
            if ($wechat['mchid'] === '') {
                $errors['wechat_mchid'] = '开启商业化且使用微信支付时必须填写商户号。';
            }
            if ($wechat['merchant_serial'] === '') {
                $errors['wechat_merchant_serial'] = '开启商业化且使用微信支付时必须填写商户证书序列号。';
            }
            if ($effectiveKey === '') {
                $errors['wechat_api_v3_key'] = '开启商业化且使用微信支付时必须填写 APIv3 密钥。';
            } elseif (strlen($effectiveKey) !== 32) {
                $errors['wechat_api_v3_key'] = '微信支付 APIv3 密钥必须为 32 字节。';
            }
            if ($wechat['private_key_path'] === '' || !is_readable($wechat['private_key_path'])) {
                $errors['wechat_private_key_path'] = '商户私钥文件路径不存在或不可读。';
            }
            $platformKeyReadable = $wechat['platform_public_key_path'] !== '' && is_readable($wechat['platform_public_key_path']);
            $platformCertReadable = $wechat['platform_cert_path'] !== '' && is_readable($wechat['platform_cert_path']);
            if (!$platformKeyReadable && !$platformCertReadable) {
                $errors['wechat_platform_public_key_path'] = '需配置可读的微信支付平台公钥或平台证书路径。';
            }
            if ($wechat['notify_url'] === '') {
                $errors['wechat_notify_url'] = '开启微信支付时必须填写回调地址。';
            }
        }

        if ($errors !== []) {
            $old = $post;
            unset($old['wechat_api_v3_key']);
            return View::render('admin/payment-settings', array_merge($this->viewData(), [
                'errors' => $errors,
                'old' => $old,
            ]), 'layout', 422);
        }

        Settings::set('payment.wechat.appid', $wechat['appid']);
        Settings::set('payment.wechat.mchid', $wechat['mchid']);
        Settings::set('payment.wechat.merchant_serial', $wechat['merchant_serial']);
        Settings::set('payment.wechat.private_key_path', $wechat['private_key_path']);
        Settings::set('payment.wechat.platform_serial', $wechat['platform_serial']);
        Settings::set('payment.wechat.platform_public_key_path', $wechat['platform_public_key_path']);
        Settings::set('payment.wechat.platform_cert_path', $wechat['platform_cert_path']);
        Settings::set('payment.wechat.notify_url', $wechat['notify_url']);
        Settings::set('payment.wechat.api_base', $wechat['api_base']);
        Settings::set('payment.wechat.timeout_seconds', $wechat['timeout_seconds']);
        $secretChanged = 'unchanged';
        if ($clearApiV3Key) {
            Settings::set('payment.wechat.api_v3_key', null);
            $secretChanged = 'cleared';
        } elseif ($newApiV3Key !== '') {
            Settings::set('payment.wechat.api_v3_key', $newApiV3Key);
            $secretChanged = 'updated';
        }
        Settings::set('payment.driver', $driver);
        Settings::set('payment.commerce_enabled', $commerceEnabled ? '1' : '0');

        Audit::log('admin.payment_settings_updated', 'platform_settings', null, [
            'commerce_enabled' => $commerceEnabled,
            'driver' => $driver,
            'wechat_appid' => $wechat['appid'],
            'wechat_mchid' => $wechat['mchid'],
            'wechat_notify_url' => $wechat['notify_url'],
            'api_v3_key_changed' => $secretChanged,
        ]);
        Flash::success('支付接口设置已保存。');
        return Response::redirect('/admin/payment-settings');
    }

    /** @return array<string,mixed> */
    private function viewData(): array
    {
        $cfg = (array) config('payment.wechat', []);
        $apiKey = trim((string) ($cfg['api_v3_key'] ?? ''));
        $missing = WechatPayService::missingConfig();
        $baseUrl = rtrim((string) config('app.url', ''), '/');
        $notifyDefault = $baseUrl !== '' ? $baseUrl . '/payments/notify/wechat' : '';

        return [
            'title' => '支付接口设置 · 管理后台',
            'noindex' => true,
            'active' => 'payment-settings',
            'cfg' => [
                'commerce_enabled' => (bool) config('payment.commerce_enabled', true),
                'driver' => (string) config('payment.driver', 'demo'),
                'appid' => (string) ($cfg['appid'] ?? ''),
                'mchid' => (string) ($cfg['mchid'] ?? ''),
                'merchant_serial' => (string) ($cfg['merchant_serial'] ?? ''),
                'private_key_path' => (string) ($cfg['private_key_path'] ?? ''),
                'platform_serial' => (string) ($cfg['platform_serial'] ?? ''),
                'platform_public_key_path' => (string) ($cfg['platform_public_key_path'] ?? ''),
                'platform_cert_path' => (string) ($cfg['platform_cert_path'] ?? ''),
                'notify_url' => (string) ($cfg['notify_url'] ?? $notifyDefault),
                'api_base' => (string) ($cfg['api_base'] ?? 'https://api.mch.weixin.qq.com'),
                'timeout_seconds' => (int) ($cfg['timeout_seconds'] ?? 15),
                'api_v3_key_set' => $apiKey !== '',
                'api_v3_key_tail' => $apiKey !== '' ? substr($apiKey, -4) : '',
                'api_v3_key_from' => Settings::get('payment.wechat.api_v3_key') !== null ? '后台设置' : '环境变量',
                'wechat_configured' => $missing === [],
                'missing' => $missing,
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
