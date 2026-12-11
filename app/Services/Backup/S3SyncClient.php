<?php
declare(strict_types=1);

namespace App\Services\Backup;

use App\Core\Audit;
use App\Core\Db;
use RuntimeException;

/**
 * 纯 PHP 原生异地加密备份同步客户端（兼容 AWS S3 / 阿里云 OSS / 腾讯云 COS / Cloudflare R2 / MinIO）。
 * 零第三方 SDK 依赖：完整实现 AWS Signature Version 4 (HMAC-SHA256) 与可选 AES-256-GCM 静态加密。
 */
final class S3SyncClient
{
    /**
     * 计算 AWS Signature Version 4 PUT 请求签名头（可独立单测）。
     *
     * @return array<string,string>
     */
    public static function buildSignedHeaders(
        string $method,
        string $host,
        string $canonicalUri,
        string $payloadSha256,
        string $accessKey,
        string $secretKey,
        string $region = 'us-east-1',
        string $service = 's3',
        ?int $timestamp = null,
        string $canonicalQuery = ''
    ): array {
        $ts = $timestamp ?? time();
        $amzDate = gmdate('Ymd\THis\Z', $ts);
        $dateStamp = gmdate('Ymd', $ts);

        $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadSha256}\nx-amz-date:{$amzDate}\n";
        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            $payloadSha256,
        ]);

        $scope = "{$dateStamp}/{$region}/{$service}/aws4_request";
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        return [
            'Host' => $host,
            'x-amz-date' => $amzDate,
            'x-amz-content-sha256' => $payloadSha256,
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$accessKey}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}",
        ];
    }

    /**
     * 若配置了 BACKUP_ENCRYPTION_KEY，则使用 AES-256-GCM 加密为临时文件（格式：YXT1 + 12B IV + 16B TAG + CIPHERTEXT）。
     *
     * @return array{path:string, encrypted:bool, cleanup:bool}
     */
    public static function preparePayload(string $localPath, string $encryptionKey = ''): array
    {
        if (!is_file($localPath) || !is_readable($localPath)) {
            throw new RuntimeException('待同步备份文件不存在或不可读：' . $localPath);
        }
        $encryptionKey = trim($encryptionKey);
        if ($encryptionKey === '') {
            return ['path' => $localPath, 'encrypted' => false, 'cleanup' => false];
        }
        $key = hash('sha256', $encryptionKey, true);
        $iv = random_bytes(12);
        $plain = (string) file_get_contents($localPath);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('备份文件 AES-256-GCM 加密失败');
        }
        $tmp = sys_get_temp_dir() . '/yxt-sync-' . bin2hex(random_bytes(8)) . '.enc';
        file_put_contents($tmp, 'YXT1' . $iv . $tag . $cipher);
        @chmod($tmp, 0600);
        return ['path' => $tmp, 'encrypted' => true, 'cleanup' => true];
    }

    /** 解密 preparePayload 产出的密文（供恢复演练与单元测试校验）。 */
    public static function decryptPayload(string $encryptedBytes, string $encryptionKey): string
    {
        if (strlen($encryptedBytes) < 32 || substr($encryptedBytes, 0, 4) !== 'YXT1') {
            throw new RuntimeException('加密备份头格式非法');
        }
        $key = hash('sha256', trim($encryptionKey), true);
        $iv = substr($encryptedBytes, 4, 12);
        $tag = substr($encryptedBytes, 16, 16);
        $cipher = substr($encryptedBytes, 32);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new RuntimeException('备份解密或完整性校验失败');
        }
        return $plain;
    }

    /**
     * 同步指定本地备份文件至兼容 S3/OSS 的异地对象存储，并记录 backup_sync_logs。
     *
     * @param array<string,string> $config endpoint, bucket, region, access_key, secret_key, prefix, encryption_key
     * @return array<string,mixed>
     */
    public static function syncFile(string $localPath, array $config, bool $dryRun = false): array
    {
        $prepared = self::preparePayload($localPath, (string) ($config['encryption_key'] ?? ''));
        $uploadPath = $prepared['path'];
        $encrypted = $prepared['encrypted'];

        try {
            $sha256 = (string) hash_file('sha256', $uploadPath);
            $size = (int) filesize($uploadPath);
            $baseName = basename($localPath) . ($encrypted ? '.enc' : '');
            $prefix = trim((string) ($config['prefix'] ?? 'yunxutai-backups'), '/');
            $objectKey = ($prefix !== '' ? $prefix . '/' : '') . $baseName;

            $endpoint = rtrim(trim((string) ($config['endpoint'] ?? '')), '/');
            $bucket = trim((string) ($config['bucket'] ?? ''));
            $region = trim((string) ($config['region'] ?? 'us-east-1')) ?: 'us-east-1';
            $accessKey = trim((string) ($config['access_key'] ?? ''));
            $secretKey = trim((string) ($config['secret_key'] ?? ''));

            $remoteTarget = $endpoint !== '' && $bucket !== '' ? ($endpoint . '/' . $bucket) : 'unconfigured';

            if ($dryRun || $endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
                $msg = $dryRun ? '演练模式（dry-run），未实际发起网络上传' : '未完整配置 S3/OSS 异地同步凭据，已记录为 dry_run';
                $logId = self::recordLog(basename($localPath), $sha256, $remoteTarget, $objectKey, $encrypted, $size, 'dry_run', $msg);
                return [
                    'log_id' => $logId,
                    'status' => 'dry_run',
                    'encrypted' => $encrypted,
                    'sha256' => $sha256,
                    'size_bytes' => $size,
                    'remote_key' => $objectKey,
                    'message' => $msg,
                ];
            }

            $parsed = parse_url($endpoint);
            $host = (string) ($parsed['host'] ?? '');
            if ($host === '') {
                throw new RuntimeException('无效的对象存储 Endpoint URL');
            }
            if (!empty($parsed['port'])) {
                $host .= ':' . (int) $parsed['port'];
            }
            $encodedKey = implode('/', array_map('rawurlencode', explode('/', $objectKey)));
            $canonicalUri = '/' . rawurlencode($bucket) . '/' . $encodedKey;
            $url = $endpoint . $canonicalUri;

            $headersMap = self::buildSignedHeaders('PUT', $host, $canonicalUri, $sha256, $accessKey, $secretKey, $region);
            $headerLines = ['Content-Type: application/octet-stream', 'Content-Length: ' . $size];
            foreach ($headersMap as $hk => $hv) {
                $headerLines[] = $hk . ': ' . $hv;
            }

            $body = (string) file_get_contents($uploadPath);
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'PUT',
                    'header' => implode("\r\n", $headerLines) . "\r\n",
                    'content' => $body,
                    'timeout' => 60,
                    'ignore_errors' => true,
                ],
            ]);
            $resp = @file_get_contents($url, false, $ctx);
            $httpCode = 0;
            if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) === 1) {
                $httpCode = (int) $m[1];
            }

            $ok = $httpCode >= 200 && $httpCode < 300;
            $status = $ok ? 'synced' : 'failed';
            $msg = $ok
                ? ('异地同步成功（HTTP ' . $httpCode . '）')
                : ('异地上传失败（HTTP ' . $httpCode . '）：' . mb_substr((string) ($resp ?: 'network_error'), 0, 200));
            $logId = self::recordLog(basename($localPath), $sha256, $remoteTarget, $objectKey, $encrypted, $size, $status, $msg);

            Audit::log('backup.offsite_sync', 'backup_sync', $logId, [
                'status' => $status, 'encrypted' => $encrypted, 'size_bytes' => $size,
            ]);

            return [
                'log_id' => $logId,
                'status' => $status,
                'http_code' => $httpCode,
                'encrypted' => $encrypted,
                'sha256' => $sha256,
                'size_bytes' => $size,
                'remote_key' => $objectKey,
                'message' => $msg,
            ];
        } finally {
            if ($prepared['cleanup'] && is_file($uploadPath)) {
                @unlink($uploadPath);
            }
        }
    }

    /** @return list<array<string,mixed>> */
    public static function recentLogs(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        try {
            return Db::fetchAll("SELECT * FROM backup_sync_logs ORDER BY id DESC LIMIT {$limit}");
        } catch (\Throwable) {
            return [];
        }
    }

    private static function recordLog(
        string $file,
        string $sha256,
        string $remoteTarget,
        string $remoteKey,
        bool $encrypted,
        int $size,
        string $status,
        string $message
    ): int {
        return Db::insert('backup_sync_logs', [
            'backup_file' => mb_substr($file, 0, 255),
            'sha256' => $sha256,
            'remote_target' => mb_substr($remoteTarget, 0, 255),
            'remote_key' => mb_substr($remoteKey, 0, 255),
            'encrypted' => $encrypted ? 1 : 0,
            'size_bytes' => max(0, $size),
            'status' => $status,
            'message' => mb_substr($message, 0, 500),
        ]);
    }
}
