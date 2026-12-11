#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 平台敏感配置加密迁移 / 密钥轮换命令（YXT-274）。
 *
 * 用法：
 *   php bin/settings-reencrypt.php                 # dry-run：只统计，不写库
 *   php bin/settings-reencrypt.php --apply         # 将历史明文加密为 enc:v1
 *   php bin/settings-reencrypt.php --rotate --apply# 密钥轮换后用新密钥重新加密
 *   php bin/settings-reencrypt.php --check         # 仅检查；存在明文时退出码 1
 *
 * 轮换步骤：
 *   1. 备份 platform_settings；
 *   2. 设置 SETTINGS_ENCRYPTION_KEY=<新密钥>，SETTINGS_ENCRYPTION_KEY_PREVIOUS=<旧密钥>；
 *   3. php bin/settings-reencrypt.php --rotate --apply
 *   4. 校验通过后移除 SETTINGS_ENCRYPTION_KEY_PREVIOUS。
 * 注意：新密钥无法解密旧密文且旧密钥丢失时不可恢复，必须保留备份。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Audit;
use App\Core\Db;
use App\Core\SecretBox;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['apply', 'rotate', 'check', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "用法: php bin/settings-reencrypt.php [--apply] [--rotate] [--check]\n");
    exit(0);
}

$apply = isset($options['apply']);
$rotate = isset($options['rotate']);
$checkOnly = isset($options['check']);

if (!SecretBox::hasKey()) {
    fwrite(STDERR, "E_SECRET_NO_KEY：缺少 SETTINGS_ENCRYPTION_KEY/APP_KEY，拒绝处理敏感配置。\n");
    exit(2);
}

$placeholders = implode(',', array_fill(0, count(SecretBox::SENSITIVE_KEYS), '?'));
$rows = Db::fetchAll(
    "SELECT name, value FROM platform_settings WHERE name IN ({$placeholders}) ORDER BY name",
    SecretBox::SENSITIVE_KEYS
);

$stats = ['total' => count($rows), 'encrypted' => 0, 'plaintext' => 0, 'invalid' => 0, 'rewritten' => 0];
$failures = [];
foreach ($rows as $row) {
    $name = (string) $row['name'];
    $value = (string) $row['value'];
    if ($value === '') {
        continue;
    }
    if (!SecretBox::isEncrypted($value)) {
        $stats['plaintext']++;
        if ($apply) {
            Db::update('platform_settings', ['value' => SecretBox::encrypt($value)], 'name = ?', [(string) $row['name']]);
            $stats['rewritten']++;
        }
        continue;
    }
    try {
        $plain = SecretBox::decrypt($value);
        $stats['encrypted']++;
        if ($apply && $rotate) {
            $candidate = SecretBox::encrypt($plain);
            if ($candidate !== $value) {
                Db::update('platform_settings', ['value' => $candidate], 'name = ?', [(string) $row['name']]);
                $stats['rewritten']++;
            }
        }
    } catch (Throwable $e) {
        $stats['invalid']++;
        // 只记录键名与错误码，绝不输出密文/明文。
        $failures[] = $name . ': ' . $e->getMessage();
    }
}

// 存储池后端凭据与平台配置使用同一把密钥，轮换时必须一并重加密。
$backendsRewritten = 0;
if (Db::value("SHOW TABLES LIKE 'storage_backends'") !== null) {
    $backends = Db::fetchAll('SELECT id, access_key_encrypted, secret_key_encrypted FROM storage_backends ORDER BY id');
    foreach ($backends as $backend) {
        foreach (['access_key_encrypted', 'secret_key_encrypted'] as $column) {
            $value = (string) $backend[$column];
            if ($value === '') {
                continue;
            }
            $stats['total']++;
            if (!SecretBox::isEncrypted($value)) {
                $stats['plaintext']++;
                if ($apply) {
                    Db::update('storage_backends', [$column => SecretBox::encrypt($value)], 'id = ?', [(int) $backend['id']]);
                    $stats['rewritten']++;
                    $backendsRewritten++;
                }
                continue;
            }
            try {
                $plain = SecretBox::decrypt($value);
                $stats['encrypted']++;
                if ($apply && $rotate) {
                    $candidate = SecretBox::encrypt($plain);
                    if ($candidate !== $value) {
                        Db::update('storage_backends', [$column => $candidate], 'id = ?', [(int) $backend['id']]);
                        $stats['rewritten']++;
                        $backendsRewritten++;
                    }
                }
            } catch (Throwable $e) {
                $stats['invalid']++;
                $failures[] = 'storage_backends#' . (int) $backend['id'] . '.' . $column . ': ' . $e->getMessage();
            }
        }
    }
}

if ($apply && $stats['rewritten'] > 0) {
    Audit::log('settings.secrets.reencrypted', 'platform_settings', null, [
        'rewritten' => $stats['rewritten'],
        'storage_backends_rewritten' => $backendsRewritten,
        'rotate' => $rotate,
        'key_fingerprint' => SecretBox::keyFingerprint(),
    ]);
}

fwrite(STDOUT, json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
foreach ($failures as $failure) {
    fwrite(STDERR, "FAILED {$failure}\n");
}

if ($stats['invalid'] > 0) {
    exit(1);
}
if ($checkOnly && $stats['plaintext'] > 0) {
    fwrite(STDERR, "检测到明文敏感配置：请先运行 --apply 完成加密。\n");
    exit(1);
}
exit(0);
