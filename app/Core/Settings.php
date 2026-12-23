<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 后台平台设置：DB 键值（platform_settings）按白名单合并到 $GLOBALS['config']。
 *
 * 语义：后台设置覆盖 .env 默认值；未写过的键保持 env 原值。
 * 支持 AI（ai.*）、账号认证策略（auth.*）、邮件（mail.*）、短信（sms.*）、微信（wechat.*）
 * 与站点基础信息（site.*）。
 */
final class Settings
{
    /** @var array<string,string> 支持后台覆盖的 config key 白名单 */
    private const AI_DOMAIN_FIELDS = ['enabled', 'provider', 'base_url', 'api_key', 'model'];
    /** 双凭证：主组（provider/base_url/api_key/text_model/image_model）服务文本+图像；视频独立一组，未写=继承主组。 */
    private const AI_DOMAINS = ['video', 'ocr', 'asr'];
    private const AI_MASTER_KEYS = [
        'ai.enabled',
        'ai.provider',
        'ai.base_url',
        'ai.api_key',
        'ai.text_model',
        'ai.image_model',
        'ai.video_model',
        'ai.timeout',
        'ai.daily_limit',
        'ai.sync',
        'ai.charging',
        'ai.ffmpeg',
    ];

    private const AUTH_BOOL_KEYS = [
        'auth.allow_register',
        'auth.email_login_enabled',
        'auth.email_register_enabled',
        'auth.require_email_verify',
        'auth.password_reset_enabled',
        'auth.phone_login_enabled',
        'auth.phone_auto_register',
        'auth.wechat_login_enabled',
        'auth.wechat_qr_enabled',
        'auth.wechat_miniapp_enabled',
        'auth.wechat_auto_register',
    ];

    private const AUTH_KEYS = [
        'auth.allow_register',
        'auth.email_login_enabled',
        'auth.email_register_enabled',
        'auth.require_email_verify',
        'auth.password_reset_enabled',
        'auth.password_min',
        'auth.login_max_attempts',
        'auth.phone_login_enabled',
        'auth.phone_auto_register',
        'auth.wechat_login_enabled',
        'auth.wechat_qr_enabled',
        'auth.wechat_miniapp_enabled',
        'auth.wechat_auto_register',
    ];

    private const MAIL_KEYS = [
        'mail.driver',
        'mail.from_name',
        'mail.from_address',
        'mail.smtp_host',
        'mail.smtp_port',
        'mail.smtp_username',
        'mail.smtp_password',
        'mail.smtp_encryption',
        'mail.smtp_timeout',
    ];

    private const SMS_KEYS = [
        'sms.driver',
        'sms.sign_name',
        'sms.webhook_url',
        'sms.webhook_token',
    ];

    private const WECHAT_BOOL_KEYS = [
        'wechat.oa_enabled',
        'wechat.oa_oauth_enabled',
        'wechat.oa_jsapi_enabled',
    ];

    /** 空间容量：基础免费额度由后台统一维护，覆盖 .env 默认值。 */
    private const QUOTA_BASE_KEYS = [
        'quota.default_user_bytes',
        'quota.default_family_bytes',
    ];

    /** 媒体对象存储（S3 / 阿里云 OSS / COS / R2 / MinIO）：后台配置覆盖 .env。 */
    private const STORAGE_KEYS = [
        'storage.driver',
        'storage.s3.endpoint',
        'storage.s3.bucket',
        'storage.s3.region',
        'storage.s3.access_key',
        'storage.s3.secret_key',
        'storage.s3.prefix',
        'storage.s3.public_cdn_base',
        'storage.s3.presign_ttl',
    ];

    /** 在线商业化与微信支付 v3 Native 配置：后台覆盖 .env。 */
    private const PAYMENT_KEYS = [
        'payment.commerce_enabled',
        'payment.driver',
        'payment.wechat.appid',
        'payment.wechat.mchid',
        'payment.wechat.api_v3_key',
        'payment.wechat.merchant_serial',
        'payment.wechat.private_key_path',
        'payment.wechat.platform_serial',
        'payment.wechat.platform_public_key_path',
        'payment.wechat.platform_cert_path',
        'payment.wechat.notify_url',
        'payment.wechat.api_base',
        'payment.wechat.timeout_seconds',
    ];

    private const SITE_KEYS = [
        'site.name',
        'site.tagline',
        'site.logo_path',
        'site.logo_mime',
        'site.icp_number',
        'site.psb_number',
        'site.psb_code',
        'site.contact_name',
        'site.contact_email',
        'site.contact_phone',
        'site.service_wechat',
        'site.service_hours',
        'site.operator_name',
        'site.operator_address',
        'site.operation_note',
        'site.copyright',
        'site.theme',
        'site.home_layout',
        'site.hero_eyebrow',
        'site.hero_title',
        'site.hero_lead',
    ];

    private const WECHAT_KEYS = [
        'wechat.appid',
        'wechat.secret',
        'wechat.miniapp_name',
        'wechat.miniapp_original_id',
        'wechat.miniapp_env_version',
        'wechat.miniapp_qrcode_url',
        'wechat.miniapp_msg_token',
        'wechat.miniapp_msg_aes_key',
        'wechat.web_appid',
        'wechat.web_secret',
        'wechat.web_redirect_uri',
        'wechat.subscribe_driver',
        'wechat.subscribe_template_id',
        'wechat.oa_enabled',
        'wechat.oa_name',
        'wechat.oa_type',
        'wechat.oa_original_id',
        'wechat.oa_appid',
        'wechat.oa_secret',
        'wechat.oa_token',
        'wechat.oa_aes_key',
        'wechat.oa_qrcode_url',
        'wechat.oa_oauth_enabled',
        'wechat.oa_oauth_scope',
        'wechat.oa_jsapi_enabled',
        'wechat.oa_template_driver',
        'wechat.oa_template_id',
        'wechat.oa_subscribe_reply',
        'wechat.oa_default_reply',
    ];

    /** @return list<string> */
    private static function aiKeys(): array
    {
        $keys = self::AI_MASTER_KEYS;
        foreach (self::AI_DOMAINS as $domain) {
            foreach (self::AI_DOMAIN_FIELDS as $field) {
                $keys[] = "ai.{$domain}.{$field}";
            }
        }
        return $keys;
    }

    /** @return list<string> */
    private static function quotaKeys(): array
    {
        $keys = self::QUOTA_BASE_KEYS;
        $plans = $GLOBALS['config']['quota']['plans'] ?? [];
        if (!is_array($plans)) {
            return $keys;
        }
        foreach (array_keys($plans) as $slug) {
            $keys[] = 'quota.plans.' . $slug . '.quota_bytes';
            $keys[] = 'quota.plans.' . $slug . '.family_quota_bytes';
        }
        return $keys;
    }

    /** @return list<string> */
    private static function allowedKeys(): array
    {
        return array_merge(
            self::aiKeys(),
            self::AUTH_KEYS,
            self::MAIL_KEYS,
            self::SMS_KEYS,
            self::WECHAT_KEYS,
            self::SITE_KEYS,
            self::STORAGE_KEYS,
            self::PAYMENT_KEYS,
            self::quotaKeys()
        );
    }

    /** @var array<string,mixed>|null 缓存：name => raw value（null=未缓存） */
    private static ?array $cache = null;

    /** @var array<string,string> 测试注入覆盖（优先于 DB） */
    private static array $overrides = [];

    /** 是否已经把 DB 值合并进 $GLOBALS['config'] */
    private static bool $loaded = false;

    public static function load(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;
        try {
            $rows = Db::fetchAll('SELECT name, value FROM platform_settings');
        } catch (\Throwable) {
            $rows = [];
        }
        $values = [];
        foreach ($rows as $row) {
            $values[(string) $row['name']] = (string) $row['value'];
        }
        foreach (self::$overrides as $name => $value) {
            if ($value !== null) {
                $values[$name] = $value;
            } else {
                unset($values[$name]);
            }
        }
        self::$cache = array_filter($values, static fn ($v) => $v !== null);
        self::applyToConfig($values);
    }

    private static function applyToConfig(array $values): void
    {
        $config = $GLOBALS['config'] ?? null;
        if (!is_array($config)) {
            return;
        }

        if (isset($config['ai']) && is_array($config['ai'])) {
            foreach (self::aiKeys() as $key) {
                $raw = $values[$key] ?? null;
                if ($raw === null) {
                    continue;
                }
                $segments = explode('.', $key);
                if (count($segments) === 3 && in_array($segments[1], self::AI_DOMAINS, true)) {
                    if (!isset($config['ai'][$segments[1]]) || !is_array($config['ai'][$segments[1]])) {
                        $config['ai'][$segments[1]] = [];
                    }
                    $config['ai'][$segments[1]][$segments[2]] = $raw;
                    continue;
                }
                [, $field] = explode('.', $key, 2);
                switch ($field) {
                    case 'enabled':
                    case 'sync':
                    case 'charging':
                        $config['ai'][$field] = filter_var($raw, FILTER_VALIDATE_BOOL);
                        break;
                    case 'timeout':
                    case 'daily_limit':
                        $config['ai'][$field] = (int) $raw;
                        break;
                    default:
                        $config['ai'][$field] = $raw;
                }
            }
        }

        if (isset($config['auth']) && is_array($config['auth'])) {
            foreach (self::AUTH_KEYS as $key) {
                $raw = $values[$key] ?? null;
                if ($raw === null) {
                    continue;
                }
                [, $field] = explode('.', $key, 2);
                if (in_array($key, self::AUTH_BOOL_KEYS, true)) {
                    $config['auth'][$field] = filter_var($raw, FILTER_VALIDATE_BOOL);
                } elseif ($field === 'password_min') {
                    $min = max(8, min(32, (int) $raw));
                    $config['auth']['password_min'] = $min;
                    if (isset($config['security']) && is_array($config['security'])) {
                        $config['security']['password_min'] = $min;
                    }
                } elseif ($field === 'login_max_attempts') {
                    $max = max(3, min(20, (int) $raw));
                    $config['auth']['login_max_attempts'] = $max;
                    if (isset($config['security']) && is_array($config['security'])) {
                        $config['security']['login_max_attempts'] = $max;
                    }
                }
            }
        }

        $mailTouched = false;
        if (isset($config['mail']) && is_array($config['mail'])) {
            foreach (self::MAIL_KEYS as $key) {
                $raw = $values[$key] ?? null;
                if ($raw === null) {
                    continue;
                }
                $mailTouched = true;
                [, $field] = explode('.', $key, 2);
                if ($field === 'smtp_port' || $field === 'smtp_timeout') {
                    $config['mail'][$field] = (int) $raw;
                } else {
                    $config['mail'][$field] = $raw;
                }
            }
        }

        if (isset($config['sms']) && is_array($config['sms'])) {
            foreach (self::SMS_KEYS as $key) {
                $raw = $values[$key] ?? null;
                if ($raw === null) {
                    continue;
                }
                [, $field] = explode('.', $key, 2);
                $config['sms'][$field] = $raw;
            }
        }

        if (isset($config['wechat']) && is_array($config['wechat'])) {
            foreach (self::WECHAT_KEYS as $key) {
                $raw = $values[$key] ?? null;
                if ($raw === null) {
                    continue;
                }
                [, $field] = explode('.', $key, 2);
                if (in_array($key, self::WECHAT_BOOL_KEYS, true)) {
                    $config['wechat'][$field] = filter_var($raw, FILTER_VALIDATE_BOOL);
                } else {
                    $config['wechat'][$field] = $raw;
                }
            }
        }

        if (!isset($config['site']) || !is_array($config['site'])) {
            $config['site'] = [];
        }
        foreach (self::SITE_KEYS as $key) {
            $raw = $values[$key] ?? null;
            if ($raw === null) {
                continue;
            }
            [, $field] = explode('.', $key, 2);
            $config['site'][$field] = $raw;
        }
        // 品牌与备案继续复用既有 app.* 读取点，后台设置后全站即时生效。
        if (isset($config['app']) && is_array($config['app'])) {
            $siteAppMap = [
                'name' => 'name',
                'tagline' => 'tagline',
                'icp_number' => 'icp_number',
                'psb_number' => 'psb_number',
                'psb_code' => 'psb_code',
                'contact_email' => 'support_email',
            ];
            foreach ($siteAppMap as $siteField => $appField) {
                $key = 'site.' . $siteField;
                if (array_key_exists($key, $values)) {
                    $config['app'][$appField] = $values[$key];
                }
            }
        }

        if (!isset($config['quota']) || !is_array($config['quota'])) {
            $config['quota'] = [];
        }
        foreach (self::QUOTA_BASE_KEYS as $key) {
            $raw = $values[$key] ?? null;
            if ($raw === null) {
                continue;
            }
            [, $field] = explode('.', $key, 2);
            $config['quota'][$field] = max(1, (int) $raw);
        }
        if (isset($config['quota']['plans']) && is_array($config['quota']['plans'])) {
            foreach ($config['quota']['plans'] as $slug => $plan) {
                if (!is_array($plan)) {
                    continue;
                }
                foreach (['quota_bytes', 'family_quota_bytes'] as $field) {
                    $key = 'quota.plans.' . $slug . '.' . $field;
                    $raw = $values[$key] ?? null;
                    if ($raw === null) {
                        continue;
                    }
                    $config['quota']['plans'][$slug][$field] = max(1, (int) $raw);
                }
            }
        }

        if (isset($config['storage']) && is_array($config['storage'])) {
            foreach (self::STORAGE_KEYS as $key) {
                $raw = $values[$key] ?? null;
                if ($raw === null) {
                    continue;
                }
                $raw = self::decodeSensitive($key, (string) $raw);
                $segments = explode('.', $key);
                if ($segments[1] === 's3') {
                    if (!isset($config['storage']['s3']) || !is_array($config['storage']['s3'])) {
                        $config['storage']['s3'] = [];
                    }
                    $field = $segments[2];
                    $config['storage']['s3'][$field] = $field === 'presign_ttl'
                        ? max(30, min(3600, (int) $raw))
                        : $raw;
                } else {
                    $config['storage'][$segments[1]] = $raw;
                }
            }
        }

        if (isset($config['payment']) && is_array($config['payment'])) {
            foreach (self::PAYMENT_KEYS as $key) {
                $raw = $values[$key] ?? null;
                if ($raw === null) {
                    continue;
                }
                $raw = self::decodeSensitive($key, (string) $raw);
                if ($key === 'payment.commerce_enabled') {
                    $config['payment']['commerce_enabled'] = filter_var($raw, FILTER_VALIDATE_BOOL);
                } elseif ($key === 'payment.driver') {
                    $config['payment']['driver'] = $raw;
                } elseif (str_starts_with($key, 'payment.wechat.')) {
                    $field = substr($key, strlen('payment.wechat.'));
                    if (!isset($config['payment']['wechat']) || !is_array($config['payment']['wechat'])) {
                        $config['payment']['wechat'] = [];
                    }
                    $config['payment']['wechat'][$field] = $field === 'timeout_seconds'
                        ? max(3, min(60, (int) $raw))
                        : $raw;
                }
            }
        }

        $GLOBALS['config'] = $config;
        if ($mailTouched && class_exists(Notify::class)) {
            Notify::clearConfigCache();
        }
    }

    /**
     * 读取 DB 值（缓存；含 overrides）。未配置返回 $default。
     */
    public static function get(string $name, mixed $default = null): mixed
    {
        self::load();
        if (array_key_exists($name, self::$overrides)) {
            $raw = self::$overrides[$name];
        } else {
            $raw = self::$cache !== null ? (self::$cache[$name] ?? null) : null;
        }
        if ($raw === null) {
            return $default;
        }
        return SecretBox::isSensitive($name) ? self::decodeSensitive($name, (string) $raw) : $raw;
    }

    /**
     * 写入或删除（$value=null）。命名必须命中白名单；成功返回 true。
     * 对象存储凭据在落库前强制加密，数据库中不出现明文 Secret。
     */
    public static function set(string $name, ?string $value): bool
    {
        if (!in_array($name, self::allowedKeys(), true)) {
            return false;
        }
        if ($value !== null && SecretBox::isSensitive($name) && $value !== '') {
            $value = SecretBox::encrypt($value);
        }
        if ($value === null) {
            Db::query('DELETE FROM platform_settings WHERE name = ?', [$name]);
        } else {
            Db::query(
                'INSERT INTO platform_settings (name, value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE value = VALUES(value)',
                [$name, $value]
            );
        }
        if ($value === null) {
            unset(self::$overrides[$name]);
            if (self::$cache !== null) {
                unset(self::$cache[$name]);
            }
        } else {
            self::$overrides[$name] = $value;
            if (self::$cache !== null) {
                self::$cache[$name] = $value;
            }
        }
        self::applyToConfig(array_merge(self::$cache ?? [], self::$overrides));
        return true;
    }

    public static function all(): array
    {
        self::load();
        $values = self::$cache ?? [];
        foreach (SecretBox::SENSITIVE_KEYS as $key) {
            if (isset($values[$key]) && $values[$key] !== '') {
                $values[$key] = self::decodeSensitive($key, (string) $values[$key]);
            }
        }
        return $values;
    }

    /**
     * 解密敏感配置；生产环境拒绝继续使用历史明文值，避免静默降级。
     */
    private static function decodeSensitive(string $name, string $raw): string
    {
        if (!SecretBox::isSensitive($name) || $raw === '') {
            return $raw;
        }
        if (SecretBox::isEncrypted($raw)) {
            return SecretBox::decrypt($raw);
        }
        $env = (string) (getenv('APP_ENV') ?: (config('app.env', 'production')));
        if ($env === 'production') {
            throw new \RuntimeException(
                'E_SECRET_PLAINTEXT：' . $name . ' 仍以明文保存，已拒绝启动；请配置 SETTINGS_ENCRYPTION_KEY 并运行 php bin/settings-reencrypt.php'
            );
        }
        return $raw;
    }

    /** 重置缓存与覆盖（测试用）；调用方随后可自行注入 overrides。 */
    public static function reset(array $overrides = []): void
    {
        self::$cache = null;
        self::$overrides = $overrides;
        self::$loaded = false;
    }
}
