<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * 平台敏感配置的静态加密（AES-256-GCM）。
 *
 * 设计约束：
 * - 只使用 OpenSSL 提供的成熟原语，不自行实现密码学；
 * - 密钥来自环境变量 SETTINGS_ENCRYPTION_KEY（优先）或 APP_KEY 派生，
 *   绝不写入 platform_settings、源码、日志或报告；
 * - 密文带上版本与 IV/tag，支持后续密钥轮换（v1 -> v2）。
 */
final class SecretBox
{
    public const PREFIX = 'enc:v1:';
    private const CIPHER = 'aes-256-gcm';
    private const INFO = 'yunxutai.platform_settings.v1';

    /** 需要加密落库的配置键（当前仅对象存储凭据，后续可扩展）。 */
    public const SENSITIVE_KEYS = [
        'storage.s3.secret_key',
        'storage.s3.access_key',
        'payment.wechat.api_v3_key',
    ];

    public static function isSensitive(string $name): bool
    {
        return in_array($name, self::SENSITIVE_KEYS, true);
    }

    public static function isEncrypted(?string $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

    /** 是否存在可用于加解密的密钥（不暴露密钥本身）。 */
    public static function hasKey(): bool
    {
        try {
            self::key();
            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public static function encrypt(string $plaintext): string
    {
        if (self::isEncrypted($plaintext)) {
            return $plaintext;
        }
        $key = self::key();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('敏感配置加密失败');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(string $value): string
    {
        if (!self::isEncrypted($value)) {
            return $value;
        }
        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= 28) {
            throw new RuntimeException('敏感配置密文格式无效');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        foreach (self::keyCandidates() as $candidate) {
            $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $candidate, OPENSSL_RAW_DATA, $iv, $tag);
            if ($plaintext !== false) {
                return $plaintext;
            }
        }
        // 不输出密文或密钥；管理员可据错误码执行轮换/恢复流程。
        throw new RuntimeException('敏感配置解密失败（E_SECRET_DECRYPT）：请检查 SETTINGS_ENCRYPTION_KEY 是否与密文版本匹配');
    }

    /** 仅返回用于诊断的密钥指纹，不泄露密钥内容。 */
    public static function keyFingerprint(): string
    {
        return substr(hash_hmac('sha256', 'fingerprint', self::key()), 0, 12);
    }

    private static function key(): string
    {
        return self::keyFrom(getenv('SETTINGS_ENCRYPTION_KEY'), getenv('APP_KEY'), true);
    }

    /**
     * 当前密钥在前、可选旧密钥在后；轮换期间允许用旧密钥解密历史密文。
     *
     * @return list<string>
     */
    private static function keyCandidates(): array
    {
        $keys = [self::key()];
        $previous = trim((string) (getenv('SETTINGS_ENCRYPTION_KEY_PREVIOUS') ?: ''));
        if ($previous !== '') {
            try {
                $prev = self::keyFrom($previous, null, false);
                if (!hash_equals($keys[0], $prev)) {
                    $keys[] = $prev;
                }
            } catch (RuntimeException) {
                // 旧密钥格式无效时忽略，仅保留当前密钥。
            }
        }
        return $keys;
    }

    private static function keyFrom(string|false|null $settingsKey, string|false|null $appKey, bool $required): string
    {
        $raw = trim((string) ($settingsKey ?: ''));
        if ($raw !== '') {
            $decoded = base64_decode($raw, true);
            if (is_string($decoded) && strlen($decoded) === 32) {
                return $decoded;
            }
            if (preg_match('/^[0-9a-fA-F]{64}$/', $raw) === 1) {
                return hex2bin($raw) ?: '';
            }
            // 允许任意口令，但必须经过 KDF，避免直接把短口令当密钥。
            return hash_hkdf('sha256', $raw, 32, self::INFO);
        }

        $app = trim((string) ($appKey ?: ''));
        if ($app !== '') {
            return hash_hkdf('sha256', $app, 32, self::INFO);
        }

        if (!$required) {
            throw new RuntimeException('缺少 SETTINGS_ENCRYPTION_KEY');
        }
        throw new RuntimeException('缺少 SETTINGS_ENCRYPTION_KEY/APP_KEY，拒绝以明文方式处理敏感配置');
    }
}
