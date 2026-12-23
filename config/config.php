<?php
declare(strict_types=1);

$appEnv = getenv('APP_ENV') ?: '';
$appKey = getenv('APP_KEY');
$appKey = $appKey === false ? '' : $appKey;
// 允许阈值显式配置为 0（不能用 ?:，否则 "0" 会被当作未设置）。
$envNum = static function (string $name, float|int|string $default): float|int|string {
    $value = getenv($name);
    return ($value !== false && $value !== '') ? $value : $default;
};

// APP_KEY 是媒体签名 URL 的唯一 HMAC 密钥：只有显式声明 local/testing 环境才允许占位符。
// APP_ENV 未设置时按未知环境处理，避免生产漏配环境变量后仍使用可伪造的开发密钥。
if (($appKey === '' || $appKey === 'dev-only-key-change-before-production')
    && !in_array($appEnv, ['local', 'testing'], true)) {
    throw new RuntimeException('APP_KEY 未配置或仍为开发占位符，非本地/测试环境禁止启动；请设置强随机 APP_KEY。');
}
if ($appKey === '' || $appKey === 'dev-only-key-change-before-production') {
    $appKey = 'dev-only-key-change-before-production';
}

// 调试模式默认关闭：本地/测试可显式开启；生产环境开启会泄露堆栈与内部信息，直接拒绝启动。
$appDebug = filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOL);
if ($appEnv === 'production' && $appDebug) {
    throw new RuntimeException('生产环境禁止开启 APP_DEBUG（调试模式）；请将 APP_DEBUG 设为 false 后再启动。');
}
// 真实支付渠道未接入：生产环境不得以 demo 驱动启动，避免把演示支付误认为真实收款/权益履约。
// 生产若明确关闭商业化入口（COMMERCE_ENABLED=false），可不接入支付启动；此时所有付费/收银台入口显式不可用。
$commerceEnabled = filter_var(getenv('COMMERCE_ENABLED') ?: 'true', FILTER_VALIDATE_BOOL);
if ($appEnv === 'production' && $commerceEnabled && (getenv('PAYMENT_DRIVER') ?: 'demo') === 'demo') {
    throw new RuntimeException('生产环境未接入真实支付渠道：PAYMENT_DRIVER=demo 仅用于本地/测试流程验证，禁止在生产启用；如需关闭商业化入口请配置 COMMERCE_ENABLED=false。');
}

/** 整数配置：缺省/非法值回退默认值，并强制上下限，避免无限执行或负数。 */
$aiInt = static function (string $name, int $default, int $min, int $max): int {
    $value = filter_var(getenv($name), FILTER_VALIDATE_INT);
    if ($value === false) {
        return $default;
    }
    return max($min, min($max, (int) $value));
};
$providerTimeout = $aiInt('AI_PROVIDER_TIMEOUT_SECONDS', (int) (getenv('AI_TIMEOUT') ?: 120), 5, 600);
// v2.1.4：连接 / 读取 / 总超时分离；总超时不得超过单步骤预算，避免 Provider 等待越过工作流 deadline。
$stepTimeoutSeconds = $aiInt('AI_WORKFLOW_STEP_TIMEOUT_SECONDS', 300, 5, 3600);
$providerConnectTimeout = $aiInt('AI_PROVIDER_CONNECT_TIMEOUT_SECONDS', 10, 1, 60);
$providerReadTimeout = $aiInt('AI_PROVIDER_READ_TIMEOUT_SECONDS', 60, 1, 600);
$providerTotalTimeout = min($aiInt('AI_PROVIDER_TOTAL_TIMEOUT_SECONDS', $providerTimeout, 5, 600), $stepTimeoutSeconds);
// v2.1.5：移除从未参与执行的 Provider 请求级重试参数。
// 收费请求的结果不确定时不得自动重发；重试统一由工作流步骤级预算（max_retries）约束，
// 避免 Provider 重试与工作流重试相乘造成重复收费。

return [
    'app' => [
        'name'        => getenv('APP_NAME') ?: '云叙台',
        // 默认与 APP_VERSION 常量/.env.example 一致；环境变量覆盖行为由 bin/release-gate.php 强校验，
        // 部署环境显式设置不同版本不会在这里被静默接受为发布版本。
        'version'     => getenv('APP_VERSION') ?: 'v3.2.4',
        'tagline'     => '记取来时路，安放未尽言',
        'url'         => rtrim((string) (getenv('APP_URL') ?: ''), '/'),
        'env'         => $appEnv,
        'debug'       => $appDebug,
        'timezone'    => getenv('APP_TIMEZONE') ?: 'Asia/Shanghai',
        'key'         => $appKey,
        // 仅可信反向代理后的 X-Forwarded-Proto 才用于判定 cookie secure。
        'trusted_proxy' => filter_var(getenv('APP_TRUSTED_PROXY') ?: 'false', FILTER_VALIDATE_BOOL),
        'admin_email' => getenv('ADMIN_EMAIL') ?: 'admin@example.com',
        'support_email' => getenv('SUPPORT_EMAIL') ?: 'support@example.com',
        'icp_number'  => trim((string) (getenv('ICP_NUMBER') ?: '')),
        'psb_number'  => trim((string) (getenv('PSB_NUMBER') ?: '')),
        'psb_code'    => trim((string) (getenv('PSB_CODE') ?: '')),
    ],
    // 站点外观：后台「站点基础信息 → 外观模板」按 platform_settings 覆盖；此处仅为未设置时的默认值。
    'site' => [
        'theme'       => 'paper',
        'home_layout' => 'classic',
        // 首页首屏文案：后台可改，留空则按下方默认值渲染（标题必填）。
        'hero_eyebrow' => '网络纪念 · 家族记忆',
        'hero_title'   => "记取来时路，\n安放未尽言。",
        'hero_lead'    => '为逝去的亲人留一座安静的纪念馆。把生平片段、老照片和亲友的回忆，小心地整理在一起；在思念来时，献一束花、写几句话，都安静地放在那里，随时可以回来看看。',
    ],
    'mail' => [
        // log=追加邮件文本到日志（默认，开发/兜底）；smtp=真实发信；none=停用。
        'driver'          => getenv('MAIL_DRIVER') ?: 'log',
        'log_path'        => getenv('MAIL_LOG_PATH') ?: BASE_PATH . '/storage/logs/mail.log',
        'from_name'       => getenv('MAIL_FROM_NAME') ?: '云叙台',
        'from_address'    => getenv('MAIL_FROM_ADDRESS') ?: 'no-reply@example.com',
        'smtp_host'       => getenv('MAIL_SMTP_HOST') ?: '',
        'smtp_port'       => (int) (getenv('MAIL_SMTP_PORT') ?: 587),
        'smtp_username'   => getenv('MAIL_SMTP_USERNAME') ?: '',
        'smtp_password'   => getenv('MAIL_SMTP_PASSWORD') ?: '',
        'smtp_encryption' => getenv('MAIL_SMTP_ENCRYPTION') ?: 'starttls',
        'smtp_timeout'    => (int) (getenv('MAIL_SMTP_TIMEOUT') ?: 10),
    ],
    'db' => [
        'host'     => getenv('DB_HOST') ?: '127.0.0.1',
        'port'     => (int) (getenv('DB_PORT') ?: 3306),
        'database' => getenv('DB_DATABASE') ?: 'jidian',
        'username' => getenv('DB_USERNAME') ?: 'root',
        'password' => getenv('DB_PASSWORD') ?: '',
        'charset'  => 'utf8mb4',
    ],
    'kv' => [
        // 留空 = MySQL throttle 表 + PHP 文件会话（单机默认）；配置后启用 Redis 限流与共享会话。
        'redis_url'   => trim((string) (getenv('REDIS_URL') ?: '')),
        'rate_driver' => getenv('RATE_DRIVER') ?: 'mysql',
    ],
    'security' => [
        'session_name'       => 'jingsi_session',
        'login_max_attempts' => 5,
        'login_window'       => 900,
        'register_window'    => 3600,
        'post_window'        => 600,
        'captcha_ttl'        => 600,
        'password_min'       => 10,
        // v2.1.6：统一出站安全策略审计（默认关闭；开启后只记录 host/port/scheme/类别，不含凭证与正文）。
        'outbound_audit_enabled' => (getenv('OUTBOUND_AUDIT_ENABLED') === '1'),
        'outbound_audit_log'     => dirname(__DIR__) . '/storage/logs/outbound-audit.log',
    ],
    'auth' => [
        'allow_register'         => filter_var(getenv('AUTH_ALLOW_REGISTER') ?: 'true', FILTER_VALIDATE_BOOL),
        'email_login_enabled'    => filter_var(getenv('AUTH_EMAIL_LOGIN_ENABLED') ?: 'true', FILTER_VALIDATE_BOOL),
        'email_register_enabled' => filter_var(getenv('AUTH_EMAIL_REGISTER_ENABLED') ?: 'true', FILTER_VALIDATE_BOOL),
        'require_email_verify'   => filter_var(getenv('AUTH_REQUIRE_EMAIL_VERIFY') ?: 'false', FILTER_VALIDATE_BOOL),
        'password_reset_enabled' => filter_var(getenv('AUTH_PASSWORD_RESET_ENABLED') ?: 'true', FILTER_VALIDATE_BOOL),
        'password_min'           => $aiInt('AUTH_PASSWORD_MIN', 10, 8, 32),
        'login_max_attempts'     => $aiInt('AUTH_LOGIN_MAX_ATTEMPTS', 5, 3, 20),
        'phone_login_enabled'    => filter_var(getenv('AUTH_PHONE_LOGIN_ENABLED') ?: 'true', FILTER_VALIDATE_BOOL),
        'phone_auto_register'    => filter_var(getenv('AUTH_PHONE_AUTO_REGISTER') ?: 'true', FILTER_VALIDATE_BOOL),
        'wechat_login_enabled'   => filter_var(getenv('AUTH_WECHAT_LOGIN_ENABLED') ?: 'true', FILTER_VALIDATE_BOOL),
        'wechat_qr_enabled'      => filter_var(getenv('AUTH_WECHAT_QR_ENABLED') ?: 'true', FILTER_VALIDATE_BOOL),
        'wechat_miniapp_enabled' => filter_var(getenv('AUTH_WECHAT_MINIAPP_ENABLED') ?: 'true', FILTER_VALIDATE_BOOL),
        'wechat_auto_register'   => filter_var(getenv('AUTH_WECHAT_AUTO_REGISTER') ?: 'true', FILTER_VALIDATE_BOOL),
    ],
    'uploads' => [
        'max_bytes' => 20 * 1024 * 1024,
        'video_max_bytes' => 50 * 1024 * 1024,
        'chunk_max_bytes' => 200 * 1024 * 1024,
        'allowed' => [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
            'video/mp4'  => 'mp4',
            'audio/mpeg' => 'mp3',
            'audio/mp4'  => 'm4a',
            'application/pdf' => 'pdf',
        ],
    ],
    'sms' => [
        'driver' => getenv('SMS_DRIVER') ?: 'log', // log | webhook | none
        'log_path' => getenv('SMS_LOG_PATH') ?: dirname(__DIR__) . '/storage/logs/sms.log',
        'webhook_url' => trim((string) (getenv('SMS_WEBHOOK_URL') ?: '')),
        'webhook_token' => (string) (getenv('SMS_WEBHOOK_TOKEN') ?: ''),
        'sign_name' => getenv('SMS_SIGN_NAME') ?: '云叙台',
    ],
    'wechat' => [
        'appid' => trim((string) (getenv('WX_APPID') ?: '')),
        'secret' => (string) (getenv('WX_SECRET') ?: ''),
        'miniapp_name' => getenv('WX_MINIAPP_NAME') ?: '云叙台',
        'miniapp_original_id' => trim((string) (getenv('WX_MINIAPP_ORIGINAL_ID') ?: '')),
        'miniapp_env_version' => trim((string) (getenv('WX_MINIAPP_ENV_VERSION') ?: 'release')), // release | trial | develop
        'miniapp_qrcode_url' => trim((string) (getenv('WX_MINIAPP_QRCODE_URL') ?: '')),
        'miniapp_msg_token' => (string) (getenv('WX_MINIAPP_MSG_TOKEN') ?: ''),
        'miniapp_msg_aes_key' => (string) (getenv('WX_MINIAPP_MSG_AES_KEY') ?: ''),
        'web_appid' => trim((string) (getenv('WX_WEB_APPID') ?: '')),
        'web_secret' => (string) (getenv('WX_WEB_SECRET') ?: ''),
        'web_redirect_uri' => trim((string) (getenv('WX_WEB_REDIRECT_URI') ?: '')),
        'subscribe_driver' => getenv('WX_SUBSCRIBE_DRIVER') ?: 'log', // log | api | none
        'subscribe_log_path' => getenv('WX_SUBSCRIBE_LOG_PATH') ?: dirname(__DIR__) . '/storage/logs/wechat-subscribe.log',
        'subscribe_template_id' => trim((string) (getenv('WX_SUBSCRIBE_TEMPLATE_ID') ?: 'yxt_anniversary_remind')),
        'oa_enabled' => filter_var(getenv('WX_OA_ENABLED') ?: 'false', FILTER_VALIDATE_BOOL),
        'oa_name' => getenv('WX_OA_NAME') ?: '云叙台',
        'oa_type' => trim((string) (getenv('WX_OA_TYPE') ?: 'service')), // service | subscription
        'oa_original_id' => trim((string) (getenv('WX_OA_ORIGINAL_ID') ?: '')),
        'oa_appid' => trim((string) (getenv('WX_OA_APPID') ?: '')),
        'oa_secret' => (string) (getenv('WX_OA_SECRET') ?: ''),
        'oa_token' => (string) (getenv('WX_OA_TOKEN') ?: ''),
        'oa_aes_key' => (string) (getenv('WX_OA_AES_KEY') ?: ''),
        'oa_qrcode_url' => trim((string) (getenv('WX_OA_QRCODE_URL') ?: '')),
        'oa_oauth_enabled' => filter_var(getenv('WX_OA_OAUTH_ENABLED') ?: 'false', FILTER_VALIDATE_BOOL),
        'oa_oauth_scope' => trim((string) (getenv('WX_OA_OAUTH_SCOPE') ?: 'snsapi_userinfo')), // snsapi_userinfo | snsapi_base
        'oa_jsapi_enabled' => filter_var(getenv('WX_OA_JSAPI_ENABLED') ?: 'false', FILTER_VALIDATE_BOOL),
        'oa_template_driver' => trim((string) (getenv('WX_OA_TEMPLATE_DRIVER') ?: 'log')), // log | api | none
        'oa_template_id' => trim((string) (getenv('WX_OA_TEMPLATE_ID') ?: '')),
        'oa_log_path' => getenv('WX_OA_LOG_PATH') ?: dirname(__DIR__) . '/storage/logs/wechat-oa.log',
        'oa_subscribe_reply' => (string) (getenv('WX_OA_SUBSCRIBE_REPLY') ?: '欢迎关注云叙台。在这里为逝去的亲人建立安静的纪念馆，记取来时路，安放未尽言。'),
        'oa_default_reply' => (string) (getenv('WX_OA_DEFAULT_REPLY') ?: ''),
    ],
    'search' => [
        // v3.1 U2：全局检索全文索引开关；false 时完全回到 LIKE 路径（与旧版一致）。
        'fulltext_enabled' => filter_var(getenv('SEARCH_FULLTEXT_ENABLED') ?: 'true', FILTER_VALIDATE_BOOLEAN),
    ],
    'payment' => [
        // v3.1 U4：真实支付渠道尚未接入时仅保留本地演示支付。
        // 生产未接入真实支付时，须显式配置 COMMERCE_ENABLED=false 关闭商业化入口。
        'driver' => (string) (getenv('PAYMENT_DRIVER') ?: 'demo'),
        'webhook_secret' => (string) (getenv('PAYMENT_WEBHOOK_SECRET') ?: ''),
        'commerce_enabled' => $commerceEnabled,
        'wechat' => [
            'appid' => (string) (getenv('WECHAT_PAY_APPID') ?: ''),
            'mchid' => (string) (getenv('WECHAT_PAY_MCHID') ?: ''),
            'api_v3_key' => (string) (getenv('WECHAT_PAY_API_V3_KEY') ?: ''),
            'merchant_serial' => (string) (getenv('WECHAT_PAY_MERCHANT_SERIAL') ?: ''),
            'private_key_path' => (string) (getenv('WECHAT_PAY_PRIVATE_KEY_PATH') ?: ''),
            'platform_serial' => (string) (getenv('WECHAT_PAY_PLATFORM_SERIAL') ?: ''),
            'platform_public_key_path' => (string) (getenv('WECHAT_PAY_PLATFORM_PUBLIC_KEY_PATH') ?: ''),
            'platform_cert_path' => (string) (getenv('WECHAT_PAY_PLATFORM_CERT_PATH') ?: ''),
            'notify_url' => (string) (getenv('WECHAT_PAY_NOTIFY_URL') ?: ''),
            'api_base' => rtrim((string) (getenv('WECHAT_PAY_API_BASE') ?: 'https://api.mch.weixin.qq.com'), '/'),
            'timeout_seconds' => (int) $envNum('WECHAT_PAY_TIMEOUT_SECONDS', 15),
        ],
    ],
    'quota' => [
        'default_user_bytes' => (int) ($envNum('QUOTA_DEFAULT_USER_BYTES', 524288000)),
        'default_family_bytes' => (int) ($envNum('QUOTA_DEFAULT_FAMILY_BYTES', 2147483648)),
        'plans' => [
            'free' => [
                'name' => '基础纪念空间',
                'quota_bytes' => 524288000,
                'family_quota_bytes' => 2147483648,
                'price_cents' => 0,
                'duration_days' => 0,
                'summary' => '个人 500 MB / 家族 2 GB，免费永久创建基础纪念馆',
            ],
            'family_plus' => [
                'name' => '家族记忆扩展包',
                'quota_bytes' => 5368709120,
                'family_quota_bytes' => 10737418240,
                'price_cents' => 6800,
                'duration_days' => 365,
                'summary' => '个人 5 GB / 家族 10 GB（年付），适合高清老照片与口述录音保存',
            ],
            'heritage_pro' => [
                'name' => '家族数字传世档案库',
                'quota_bytes' => 21474836480,
                'family_quota_bytes' => 53687091200,
                'price_cents' => 19800,
                'duration_days' => 365,
                'summary' => '个人 20 GB / 家族 50 GB（年付），包含大文件分片上传与长期归档保障',
            ],
        ],
    ],
    'moderation' => [
        'article_review' => true,
    ],
    'ai' => [
        'enabled' => filter_var(getenv('AI_ENABLED') ?: 'false', FILTER_VALIDATE_BOOL),
        'provider' => getenv('AI_PROVIDER') ?: 'demo',
        'base_url' => rtrim((string) (getenv('AI_BASE_URL') ?: 'https://api.openai.com/v1'), '/'),
        'api_key' => (string) (getenv('AI_API_KEY') ?: ''),
        'text_model' => getenv('AI_TEXT_MODEL') ?: 'gpt-4.1-mini',
        'image_model' => getenv('AI_IMAGE_MODEL') ?: 'gpt-image-1',
        // 预留：AI 直出视频模型（当前纪念短片由 ffmpeg 本地合成）
        'video_model' => (string) (getenv('AI_VIDEO_MODEL') ?: ''),
        'timeout' => $providerTimeout,
        'provider_timeout_seconds' => $providerTimeout,
        // v2.1.4 统一 Provider 超时：connect / read / total 同时作用于文本与 OCR/转写链路。
        'provider_connect_timeout_seconds' => $providerConnectTimeout,
        'provider_read_timeout_seconds' => $providerReadTimeout,
        'provider_total_timeout_seconds' => $providerTotalTimeout,
        'workflow_timeout_seconds' => $aiInt('AI_WORKFLOW_TIMEOUT_SECONDS', 1800, 60, 86400),
        'step_timeout_seconds' => $stepTimeoutSeconds,
        'worker_lease_seconds' => $aiInt('AI_WORKER_LEASE_SECONDS', 900, 60, 7200),
        'max_retries' => $aiInt('AI_WORKFLOW_MAX_RETRIES', 3, 0, 10),
        'retry_backoff_seconds' => $aiInt('AI_WORKFLOW_RETRY_BACKOFF_SECONDS', 60, 1, 3600),
        'daily_limit' => (int) (getenv('AI_DAILY_LIMIT') ?: 10),
        'sync' => filter_var(getenv('AI_SYNC') ?: 'true', FILTER_VALIDATE_BOOL),
        'charging' => filter_var(getenv('AI_CHARGING') ?: 'false', FILTER_VALIDATE_BOOL),
        'ffmpeg' => getenv('FFMPEG_BIN') ?: '/usr/bin/ffmpeg',
    ],
    // v3.2.0 Phase 2（COS 生产化）：COS_* 优先，兼容旧 S3_* 变量；密钥只从环境/后台设置读取。
    'storage' => (static function (): array {
        $pick = static function (string $cosKey, string $s3Key, string $default = ''): string {
            $cos = getenv($cosKey);
            if ($cos !== false && $cos !== '') {
                return (string) $cos;
            }
            $s3 = getenv($s3Key);
            return ($s3 !== false && $s3 !== '') ? (string) $s3 : $default;
        };
        $cosEnabledRaw = getenv('COS_ENABLED');
        $cosEnabled = ($cosEnabledRaw !== false && $cosEnabledRaw !== '')
            ? filter_var($cosEnabledRaw, FILTER_VALIDATE_BOOL)
            : null;
        $driverRaw = strtolower(trim((string) (getenv('STORAGE_DRIVER') ?: '')));
        if ($cosEnabled === true) {
            $driver = 's3';
        } elseif ($cosEnabled === false) {
            $driver = 'local';
        } elseif ($driverRaw === 'cos') {
            $driver = 's3';
        } else {
            $driver = $driverRaw !== '' ? $driverRaw : 'local';
        }
        $numPick = static function (string $cosKey, string $s3Key, int $default, int $min, int $max) use ($pick): int {
            $raw = trim($pick($cosKey, $s3Key, ''));
            if ($raw === '') {
                return $default;
            }
            $value = filter_var($raw, FILTER_VALIDATE_INT);
            return $value === false ? $default : max($min, min($max, (int) $value));
        };
        $connectTimeout = $numPick('COS_CONNECT_TIMEOUT', 'S3_CONNECT_TIMEOUT', 10, 1, 120);
        $readTimeout = $numPick('COS_READ_TIMEOUT', 'S3_READ_TIMEOUT', 120, 5, 3600);
        $retryLimit = $numPick('COS_RETRY_LIMIT', 'S3_RETRY_LIMIT', 0, 0, 10);
        $retryBudgetMs = $numPick('COS_RETRY_BUDGET_MS', 'S3_RETRY_BUDGET_MS', 5000, 100, 60000);
        $uploadTimeout = $numPick('COS_UPLOAD_TIMEOUT', 'S3_UPLOAD_TIMEOUT', $readTimeout, 5, 3600);
        $downloadTimeout = $numPick('COS_DOWNLOAD_TIMEOUT', 'S3_DOWNLOAD_TIMEOUT', $readTimeout, 5, 3600);
        $headTimeout = $numPick('COS_HEAD_TIMEOUT', 'S3_HEAD_TIMEOUT', min($readTimeout, 30), 5, 3600);
        $deleteTimeout = $numPick('COS_DELETE_TIMEOUT', 'S3_DELETE_TIMEOUT', min($readTimeout, 20), 5, 3600);
        $listTimeout = $numPick('COS_LIST_TIMEOUT', 'S3_LIST_TIMEOUT', min($readTimeout, 30), 5, 3600);
        return [
            'driver' => $driver, // local | s3（兼容值 cos 归一为 s3）
            'path' => BASE_PATH . '/storage',
            'uploads_path' => BASE_PATH . '/storage/uploads',
            'verification_path' => BASE_PATH . '/storage/verifications',
            'operation_log_path' => getenv('STORAGE_OPERATION_LOG') ?: dirname(__DIR__) . '/storage/logs/storage-operations.jsonl',
            'multipart' => [
                'part_size' => max(1048576, min(536870912, (int) (getenv('COS_MULTIPART_PART_SIZE') ?: 8388608))),
                'min_part_size' => 1048576,
                'max_part_size' => 536870912,
                'max_parts' => 10000,
                'ttl_seconds' => max(300, min(604800, (int) (getenv('COS_MULTIPART_TTL_SECONDS') ?: 86400))),
            ],
            's3' => [
                'endpoint' => rtrim($pick('COS_ENDPOINT', 'S3_ENDPOINT', ''), '/'),
                'bucket' => trim($pick('COS_BUCKET', 'S3_BUCKET', '')),
                'region' => trim($pick('COS_REGION', 'S3_REGION', 'us-east-1')),
                'access_key' => trim($pick('COS_ACCESS_KEY', 'S3_ACCESS_KEY', '')),
                'secret_key' => $pick('COS_SECRET_KEY', 'S3_SECRET_KEY', ''),
                'prefix' => trim($pick('COS_PREFIX', 'S3_PREFIX', 'media'), '/'),
                'public_cdn_base' => rtrim($pick('COS_PUBLIC_CDN_BASE', 'S3_PUBLIC_CDN_BASE', ''), '/'),
                'presign_ttl' => max(30, min(3600, (int) $pick('COS_PRESIGN_TTL', 'S3_PRESIGN_TTL', '300'))),
                'connect_timeout' => $connectTimeout,
                'read_timeout' => $readTimeout,
                'retry_limit' => $retryLimit,
                'retry_budget_ms' => $retryBudgetMs,
                'upload_timeout' => $uploadTimeout,
                'download_timeout' => $downloadTimeout,
                'head_timeout' => $headTimeout,
                'delete_timeout' => $deleteTimeout,
                'list_timeout' => $listTimeout,
            ],
        ];
    })(),
    // v2.1.3：监控告警阈值与通道全部配置化，业务代码中不写死地址、密钥或阈值。
    'monitoring' => [
        'channel' => getenv('ALERT_CHANNEL') ?: 'log', // log | webhook | none
        'webhook_url' => (string) (getenv('ALERT_WEBHOOK_URL') ?: ''),
        'webhook_secret' => (string) (getenv('ALERT_WEBHOOK_SECRET') ?: ''),
        'state_file' => getenv('ALERT_STATE_FILE') ?: dirname(__DIR__) . '/storage/cache/alert-state.json',
        'log_file' => getenv('ALERT_LOG_FILE') ?: dirname(__DIR__) . '/storage/logs/alerts.jsonl',
        'max_retries' => (int) ($envNum('ALERT_MAX_RETRIES', 3)),
        'thresholds' => [
            'queue_depth' => (int) ($envNum('ALERT_QUEUE_DEPTH', 100)),
            'queue_depth_minutes' => (int) ($envNum('ALERT_QUEUE_DEPTH_MINUTES', 5)),
            'worker_heartbeat_minutes' => (int) ($envNum('ALERT_WORKER_HEARTBEAT_MINUTES', 5)),
            'lease_expired_minutes' => (int) ($envNum('ALERT_LEASE_EXPIRED_MINUTES', 5)),
            'failure_rate' => (float) ($envNum('ALERT_FAILURE_RATE', 0.10)),
            'failure_rate_minutes' => (int) ($envNum('ALERT_FAILURE_RATE_MINUTES', 10)),
            'provider_consecutive_failures' => (int) ($envNum('ALERT_PROVIDER_CONSECUTIVE_FAILURES', 5)),
            'provider_timeout_rate' => (float) ($envNum('ALERT_PROVIDER_TIMEOUT_RATE', 0.05)),
            'processing_stalled_seconds' => (int) ($envNum('ALERT_PROCESSING_STALLED_SECONDS', 900)),
            'deadlock_total' => (int) ($envNum('ALERT_DEADLOCK_TOTAL', 0)),
            'disk_free_percent' => (float) ($envNum('ALERT_DISK_FREE_PERCENT', 10)),
            'backup_stale_hours' => (float) ($envNum('ALERT_BACKUP_STALE_HOURS', 26)),
            'consistency_anomalies' => (int) ($envNum('ALERT_CONSISTENCY_ANOMALIES', 0)),
            'accounting_anomalies' => (int) ($envNum('ALERT_ACCOUNTING_ANOMALIES', 0)),
            'storage_failure_threshold' => (int) ($envNum('ALERT_STORAGE_FAILURE_THRESHOLD', 5)),
            'storage_retry_exhausted_threshold' => (int) ($envNum('ALERT_STORAGE_RETRY_EXHAUSTED_THRESHOLD', 3)),
        ],
    ],
];
