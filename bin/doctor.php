#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 上线前自检：php bin/doctor.php
 * 退出码 0 表示无阻断项；1 表示存在必须修复的问题。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Services\WechatPayService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$errors = [];
$warnings = [];
$oks = [];

function ok(string $message): void
{
    global $oks;
    $oks[] = $message;
}

function warn(string $message): void
{
    global $warnings;
    $warnings[] = $message;
}

function fail(string $message): void
{
    global $errors;
    $errors[] = $message;
}

echo "云叙台 · 上线自检\n\n";

if (version_compare(PHP_VERSION, '8.4.0', '>=')) {
    ok('PHP 版本 ' . PHP_VERSION);
} else {
    fail('PHP 版本过低：' . PHP_VERSION . '，需要 8.4+');
}

foreach (['pdo_mysql', 'mbstring', 'fileinfo', 'gd', 'openssl'] as $extension) {
    if (extension_loaded($extension)) {
        ok('扩展 ' . $extension);
    } else {
        fail('缺少 PHP 扩展：' . $extension);
    }
}

if (config('app.debug')) {
    warn('APP_DEBUG 仍为 true；生产环境应设为 false');
} else {
    ok('APP_DEBUG 已关闭');
}

if (config('app.env') === 'production') {
    ok('APP_ENV=production');
} else {
    warn('APP_ENV 不是 production（当前：' . config('app.env') . '）');
}

$appKey = (string) config('app.key');
if ($appKey === '' || $appKey === 'dev-only-key-change-before-production' || strlen($appKey) < 32) {
    fail('APP_KEY 未设置或仍为默认值，IP 哈希与签名不安全');
} else {
    ok('APP_KEY 已配置');
}

$appUrl = (string) config('app.url');
if ($appUrl === '') {
    warn('APP_URL 为空；邮件/分享链接可能不正确');
} elseif (!str_starts_with($appUrl, 'https://') && config('app.env') === 'production') {
    fail('生产环境 APP_URL 必须为 https://');
} else {
    ok('APP_URL：' . $appUrl);
}

$mailDriver = strtolower(trim((string) config('mail.driver', 'log')));
if ($mailDriver === 'smtp') {
    if (trim((string) config('mail.smtp_host', '')) === '') {
        warn('MAIL_DRIVER=smtp 但 MAIL_SMTP_HOST 为空；邮件通知会静默失败');
    } else {
        ok('邮件通知驱动：smtp（' . config('mail.smtp_host') . ':' . config('mail.smtp_port') . '）');
    }
} elseif ($mailDriver === 'log' || $mailDriver === 'none') {
    if (config('app.env') === 'production') {
        warn('邮件通知只写日志/停用（MAIL_DRIVER=' . $mailDriver . '），生产环境将不会真正发信');
    } else {
        ok('邮件通知驱动：' . $mailDriver . '（非生产环境不实际发信）');
    }
} else {
    warn('未知邮件驱动 MAIL_DRIVER=' . $mailDriver . '；邮件通知会静默失败');
}

$smsDriver = strtolower(trim((string) config('sms.driver', 'log')));
if ($smsDriver === 'log' && config('app.env') === 'production') {
    fail('生产环境 SMS_DRIVER=log：短信验证码将明文写入日志，请配置真实通道或 none');
}

$commerceEnabled = (bool) config('payment.commerce_enabled', true);
$paymentDriver = strtolower(trim((string) config('payment.driver', 'demo')));
if (!in_array($paymentDriver, ['demo', 'wechat'], true)) {
    if ($commerceEnabled) {
        fail('支付驱动配置不受支持：' . $paymentDriver);
    } else {
        warn('支付驱动配置不受支持：' . $paymentDriver . '（商业化已关闭）');
    }
} elseif ($commerceEnabled) {
    if ($paymentDriver === 'demo' && config('app.env') === 'production') {
        fail('生产环境已开启商业化但支付驱动为 demo：请切换为微信支付或关闭商业化入口');
    } elseif ($paymentDriver === 'wechat') {
        $missingWechat = WechatPayService::missingConfig();
        if ($missingWechat !== []) {
            fail('已开启商业化且使用微信支付，但商户配置不完整：缺少 ' . implode('、', $missingWechat));
        } else {
            ok('微信支付 v3 Native 配置完整');
        }
    }
}

foreach (['storage', 'storage/uploads', 'storage/logs', 'storage/cache', 'storage/backups', 'storage/verifications'] as $dir) {
    $path = BASE_PATH . '/' . $dir;
    if (!is_dir($path)) {
        @mkdir($path, 0775, true);
    }
    if (is_dir($path) && is_writable($path)) {
        ok('目录可写：' . $dir);
    } else {
        fail('目录不可写：' . $dir);
    }
}

try {
    Db::value('SELECT 1');
    ok('数据库连接正常（' . config('db.database') . '）');

    $required = [
        'users', 'memorials', 'memorial_members', 'memorial_verifications', 'tributes', 'messages', 'media', 'reports', 'audit_logs',
        'families', 'family_members', 'family_invitations', 'family_persons', 'person_relationships',
        'archives', 'archive_files', 'ai_workflows', 'ai_workflow_steps', 'memory_facts', 'oral_history_sessions',
        'schema_migrations',
        // v2.1.5：原子状态机依赖的必需表，缺失必须阻断发布。
        'ai_workflow_step_transitions', 'ai_workflow_status_history',
        // v3.2.0：人物主数据/全文检索/合并快照/跨域关联/贡献记录，迁移记录为 applied 但表缺失时也必须阻断。
        'persons', 'person_merge_candidates', 'person_merge_log', 'person_memorial_links',
        'archive_memorial_links', 'archive_event_links', 'oral_history_session_persons', 'family_contributions',
    ];
    $missing = [];
    foreach ($required as $table) {
        if (!Db::value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table])) {
            $missing[] = $table;
        }
    }
    if ($missing === []) {
        ok('核心数据表完整');
    } else {
        fail('缺少数据表：' . implode(', ', $missing) . '（请执行 php bin/install.php）');
    }

    $failedMigrations = (int) Db::value("SELECT COUNT(*) FROM schema_migrations WHERE status <> 'applied'");
    if ($failedMigrations > 0) {
        fail('存在未应用或失败的数据库迁移，请执行 php bin/migrate-v2.php');
    } else {
        ok('数据库迁移状态正常');
    }
    // v2.1.5：仅检查"无 failed 行"不足以证明迁移已执行，必须核对必需版本。
    $requiredVersions = ['20261127_027', '20261128_006', '20261128_007', '20261129_001'];
    $missingVersions = [];
    foreach ($requiredVersions as $version) {
        $applied = (int) Db::value("SELECT COUNT(*) FROM schema_migrations WHERE version = ? AND status = 'applied'", [$version]);
        if ($applied === 0) {
            $missingVersions[] = $version;
        }
    }
    if ($missingVersions === []) {
        ok('工作流原子状态机必需迁移已应用');
        // v3.2.0 迁移版本核对（不只看失败行，防止迁移记录 applied 但结构缺失）。
        foreach (['20261215_001', '20261216_001', '20261217_001', '20261217_002', '20261218_001'] as $v320Version) {
            if ((int) Db::value("SELECT COUNT(*) FROM schema_migrations WHERE version = ? AND status = 'applied'", [$v320Version]) === 0) {
                fail('缺少 v3.2.0 必需迁移：' . $v320Version . '（请执行 php bin/migrate-v2.php）');
            }
        }
    } else {
        fail('缺少必需数据库迁移：' . implode(', ', $missingVersions) . '（请执行 php bin/migrate-v2.php）');
    }
    $requiredColumns = [
        'ai_workflows' => ['lock_version', 'deadline_at'],
        'ai_workflow_steps' => ['execution_id', 'step_attempt', 'finished_at'],
    ];
    $missingColumns = [];
    foreach ($requiredColumns as $table => $columns) {
        foreach ($columns as $column) {
            $found = (int) Db::value(
                'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                [$table, $column]
            );
            if ($found === 0) {
                $missingColumns[] = $table . '.' . $column;
            }
        }
    }
    if ($missingColumns === []) {
        ok('工作流并发与终态校验所需字段完整');
    } else {
        fail('缺少工作流必需字段：' . implode(', ', $missingColumns) . '（请执行 php bin/migrate-v2.php）');
    }

    $admin = Db::value('SELECT COUNT(*) FROM users WHERE role = ? AND status = ?', ['admin', 'active']);
    if ((int) $admin > 0) {
        ok('存在启用的管理员账号');
    } else {
        fail('没有启用的管理员账号');
    }

    $publicMemorials = (int) Db::value("SELECT COUNT(*) FROM memorials WHERE status = 'active' AND visibility = 'public' AND verification_status = 'verified'");
    if ($publicMemorials === 0) {
        warn('尚无公开纪念馆；首页会显示空状态');
    } else {
        ok('公开纪念馆：' . $publicMemorials . ' 座');
    }
} catch (Throwable $e) {
    fail('数据库检查失败：' . $e->getMessage());
}

$uploadMax = ini_get('upload_max_filesize');
$postMax = ini_get('post_max_size');
if ((int) ini_get('file_uploads') === 1) {
    ok('允许文件上传（upload_max_filesize=' . $uploadMax . ', post_max_size=' . $postMax . '）');
    $toBytes = static function (string $value): int {
        $value = trim($value);
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;
        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    };
    if ($toBytes((string) $uploadMax) < 20 * 1024 * 1024) {
        warn('upload_max_filesize=' . $uploadMax . ' 小于应用允许的 20MB 照片上限；请调整 PHP/Nginx 配置');
    }
    if ($toBytes((string) $postMax) < 21 * 1024 * 1024) {
        warn('post_max_size=' . $postMax . ' 小于照片上传所需；请调整 PHP 配置');
    }
} else {
    fail('PHP file_uploads 已关闭，媒体上传不可用');
}

if (filter_var(ini_get('session.cookie_secure'), FILTER_VALIDATE_BOOL) === false && config('app.env') === 'production') {
    warn('session.cookie_secure 未开启；生产环境应启用 HTTPS 与 Secure Cookie');
}

if (config('ai.enabled')) {
    $provider = (string) config('ai.provider');
    ok('AI 工作室已启用（provider=' . $provider . '）');
    if ($provider === 'openai' && trim((string) config('ai.api_key')) === '') {
        warn('AI_PROVIDER=openai 但 AI_API_KEY 为空；远程生成会失败');
    }
    if (!is_file((string) config('ai.ffmpeg'))) {
        warn('ffmpeg 不存在：' . config('ai.ffmpeg') . '；纪念短片无法生成');
    }
    $video = (array) config('ai.video', []);
    $videoProvider = (string) ($video['provider'] ?? '');
    if ($videoProvider === '') {
        $videoProvider = $provider;
    }
    if ($videoProvider === 'openai') {
        $videoKey = trim((string) ($video['api_key'] ?? '')) !== ''
            ? trim((string) ($video['api_key'] ?? ''))
            : trim((string) config('ai.api_key', ''));
        if ($videoKey === '') {
            warn('视频组运行模式为 openai，但视频 Key 与主组 Key 均为空；AI 直出视频将失败（当前仍可用 ffmpeg 合成）');
        }
    }
    try {
        \App\Core\Db::value('SELECT COUNT(*) FROM ai_services');
    } catch (\Throwable $e) {
        warn('AI 数据表缺失，请执行 php bin/migrate.php');
    }
} else {
    warn('AI 工作室未启用（可选）：设置 AI_ENABLED=true 后可用');
}

$redisUrl = trim((string) config('kv.redis_url', ''));
if ($redisUrl !== '') {
    $redisClient = null;
    try {
        $redisClient = new \App\Core\Kv\RespClient($redisUrl);
        $pong = $redisClient->command('PING');
        if ($pong === 'PONG') {
            ok('Redis 连接正常（PING）');
        } else {
            warn('Redis PING 返回异常：' . var_export($pong, true));
        }
    } catch (\Throwable $e) {
        warn('Redis 连接失败：' . $e->getMessage() . '（限流与会话将不可用）');
    }

    if ($redisClient !== null) {
        $probeKey = 'jingsi:doctor:' . bin2hex(random_bytes(6));
        try {
            $redisClient->command('SETEX', $probeKey, '10', 'ok');
            $probeValue = $redisClient->command('GET', $probeKey);
            if ($probeValue === 'ok') {
                ok('Redis 键值读写正常');
            } else {
                warn('Redis 键值读写异常：SETEX/GET 结果不一致');
            }
        } catch (\Throwable $e) {
            warn('Redis 键值读写失败：' . $e->getMessage());
        } finally {
            try {
                $redisClient->command('DEL', $probeKey);
            } catch (\Throwable $e) {
                // 清理失败不追加警告，避免自检输出噪音。
            }
        }
    } else {
        warn('Redis 键值读写检查已跳过：连接不可用');
    }
}

// 运行健康指标（L-02，不输出任何敏感配置）
$uploadDir = BASE_PATH . '/storage/uploads';
if (is_dir($uploadDir) && is_writable($uploadDir)) {
    ok('上传目录可写');
} else {
    fail('上传目录不可写：' . $uploadDir);
}
$free = @disk_free_space(BASE_PATH);
if ($free !== false) {
    $gb = round($free / 1073741824, 2);
    if ($gb < 2) {
        warn('磁盘剩余空间不足 2GB（当前 ' . $gb . 'GB）');
    } else {
        ok('磁盘剩余空间 ' . $gb . 'GB');
    }
}
try {
    $pending = (int) Db::value("SELECT COUNT(*) FROM ai_workflows WHERE status = 'queued'");
    $failing = (int) Db::value("SELECT COUNT(*) FROM ai_workflows WHERE status IN ('failed','processing')");
    ok('AI 队列：待处理 ' . $pending . '，失败/处理中 ' . $failing);
    if ($failing > 0) {
        warn('存在未完成的 AI 工作流，请检查 Worker 租约');
    }
} catch (Throwable $e) {
    warn('AI 队列状态不可读：' . mb_substr($e->getMessage(), 0, 80));
}
if (is_dir(BASE_PATH . '/storage/backups')) {
    ok('备份目录存在');
} else {
    warn('备份目录不存在，请配置 bin/backup.php');
}
if ((string) (getenv('BACKUP_ENCRYPTION_KEY') ?: '') !== '') {
    ok('备份加密密钥已配置（密文备份可用）');
} else {
    warn('未配置 BACKUP_ENCRYPTION_KEY，备份产物将以明文存储');
}
$workerLog = BASE_PATH . '/storage/logs/ai-workflow-worker.log';
if (is_file($workerLog)) {
    ok('AI Worker 日志存在（mtime ' . date('Y-m-d H:i', (int) filemtime($workerLog)) . '）');
} else {
    warn('尚无 AI Worker 日志，Worker 可能未运行');
}

// v3.1 U3-3：定时任务新鲜度检查（读 deploy/cron-run.sh 写入的 storage/logs/cron-<job>.last）。
// 只告警不阻断：缺少调度定义时任务本就不会运行，不应阻止应用启动。
$scheduledJobs = [
    // 任务名 => [期望周期秒数, 人类可读频率]
    'ai-workflow-worker' => [60, '每分钟'],
    'alert-dispatcher' => [300, '每 5 分钟'],
    'monitor-snapshot' => [900, '每 15 分钟'],
    'anniversary-remind' => [86400, '每日 08:00'],
    'backup' => [86400, '每日 03:00'],
    'order-reconcile' => [600, '每 10 分钟'],
    'storage-reconcile' => [3600, '每小时'],
    'archive-cleanup' => [86400, '每日 04:00'],
    'ai-workflow-reconcile' => [86400, '每日 04:00'],
];
$now = time();
$freshJobs = 0;
$staleJobs = [];
foreach ($scheduledJobs as $job => [$period, $label]) {
    $lastFile = BASE_PATH . '/storage/logs/cron-' . $job . '.last';
    if (!is_file($lastFile)) {
        $staleJobs[] = $job . '（' . $label . '，无执行记录）';
        continue;
    }
    $raw = trim((string) @file_get_contents($lastFile));
    $lastAt = strtotime($raw);
    if ($lastAt === false) {
        $staleJobs[] = $job . '（时间戳不可解析）';
        continue;
    }
    // 超过 2 倍周期视为超期，容忍单次抖动与短暂维护窗口。
    if ($now - $lastAt > 2 * $period) {
        $staleJobs[] = $job . '（' . $label . '，上次 ' . date('Y-m-d H:i', $lastAt) . '）';
        continue;
    }
    $freshJobs++;
}
if ($staleJobs === []) {
    ok('定时任务执行正常（' . $freshJobs . ' 个任务均在期内）');
} else {
    warn('定时任务超期或无记录：' . implode('；', $staleJobs) . '（请检查 systemd timer / crontab，见 docs/OPERATIONS.md）');
}

echo "\n通过：" . count($oks) . "\n";
foreach ($oks as $item) {
    echo "  ✓ {$item}\n";
}

if ($warnings !== []) {
    echo "\n警告：" . count($warnings) . "\n";
    foreach ($warnings as $item) {
        echo "  ! {$item}\n";
    }
}

if ($errors !== []) {
    echo "\n阻断项：" . count($errors) . "\n";
    foreach ($errors as $item) {
        echo "  ✗ {$item}\n";
    }
    exit(1);
}

echo "\n自检完成，无阻断项。\n";
exit(0);
