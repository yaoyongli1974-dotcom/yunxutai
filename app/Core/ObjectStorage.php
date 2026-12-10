<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\Backup\S3SyncClient;
use RuntimeException;

/**
 * 零第三方 SDK 的 S3 / 阿里云 OSS / 腾讯云 COS / R2 / MinIO 对象存储媒体层。
 * 完整支持 AWS Signature Version 4 PUT / DELETE 上传删除与 Query String 预签名 GET URL。
 */
final class ObjectStorage
{
    public static function isEnabled(): bool
    {
        Settings::load();
        if (strtolower(trim((string) config('storage.driver', 'local'))) !== 's3') {
            return false;
        }
        $s3 = config('storage.s3', []);
        return !empty($s3['endpoint']) && !empty($s3['bucket']) && !empty($s3['access_key']) && !empty($s3['secret_key']);
    }

    public static function objectKey(string $diskPath): string
    {
        Settings::load();
        $prefix = trim((string) config('storage.s3.prefix', 'media'), '/');
        $clean = ltrim($diskPath, '/');
        return $prefix !== '' ? ($prefix . '/' . $clean) : $clean;
    }

    public static function putObject(string $diskPath, string $localFile, string $mime): void
    {
        if (!self::isEnabled()) {
            throw new RuntimeException('对象存储未启用或配置不完整');
        }
        if (!is_file($localFile) || !is_readable($localFile)) {
            throw new RuntimeException('待上传本地文件不可读');
        }
        $s3 = config('storage.s3', []);
        $endpoint = rtrim((string) $s3['endpoint'], '/');
        $bucket = (string) $s3['bucket'];
        $region = (string) ($s3['region'] ?? 'us-east-1');
        $accessKey = (string) $s3['access_key'];
        $secretKey = (string) $s3['secret_key'];

        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $port = parse_url($endpoint, PHP_URL_PORT);
        if ($port !== null) {
            $host .= ':' . $port;
        }
        $key = self::objectKey($diskPath);
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
        $canonicalUri = '/' . rawurlencode($bucket) . '/' . $encodedKey;
        $url = $endpoint . $canonicalUri;
        $sha256 = hash_file('sha256', $localFile) ?: '';
        $headersMap = S3SyncClient::buildSignedHeaders('PUT', $host, $canonicalUri, $sha256, $accessKey, $secretKey, $region);
        $headersMap['Content-Type'] = $mime;
        $headersMap['Content-Length'] = (string) filesize($localFile);

        $headerLines = [];
        foreach ($headersMap as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        $bytes = (string) file_get_contents($localFile);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'PUT',
                'timeout' => 30,
                'ignore_errors' => true,
                'header' => implode("\r\n", $headerLines) . "\r\n",
                'content' => $bytes,
            ],
        ]);
        $res = @file_get_contents($url, false, $ctx);
        $statusLine = $http_response_header[0] ?? '';
        if ($res === false || preg_match('#\s(2\d\d)\s#', $statusLine) !== 1) {
            throw new RuntimeException('对象存储上传失败：' . ($statusLine ?: '网络不可达'));
        }
    }

    public static function deleteObject(string $diskPath): void
    {
        if (!self::isEnabled()) {
            return;
        }
        $s3 = config('storage.s3', []);
        $endpoint = rtrim((string) $s3['endpoint'], '/');
        $bucket = (string) $s3['bucket'];
        $region = (string) ($s3['region'] ?? 'us-east-1');
        $accessKey = (string) $s3['access_key'];
        $secretKey = (string) $s3['secret_key'];

        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $port = parse_url($endpoint, PHP_URL_PORT);
        if ($port !== null) {
            $host .= ':' . $port;
        }
        $key = self::objectKey($diskPath);
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
        $canonicalUri = '/' . rawurlencode($bucket) . '/' . $encodedKey;
        $url = $endpoint . $canonicalUri;
        $emptyHash = hash('sha256', '');
        $headersMap = S3SyncClient::buildSignedHeaders('DELETE', $host, $canonicalUri, $emptyHash, $accessKey, $secretKey, $region);

        $headerLines = [];
        foreach ($headersMap as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'DELETE',
                'timeout' => 15,
                'ignore_errors' => true,
                'header' => implode("\r\n", $headerLines) . "\r\n",
            ],
        ]);
        @file_get_contents($url, false, $ctx);
    }

    /**
     * 生成标准 AWS SigV4 Query String 预签名 GET URL（无需发网络请求，纯离线计算）。
     *
     * @param array<string,mixed>|null $overrideCfg 测试可注入端点与凭证
     */
    public static function presignedGetUrl(string $diskPath, int $ttlSeconds = 300, ?array $overrideCfg = null, ?int $timestamp = null): string
    {
        if ($overrideCfg === null) {
            Settings::load();
        }
        $s3 = $overrideCfg ?? (array) config('storage.s3', []);
        $baseUrl = !empty($s3['public_cdn_base']) ? (string) $s3['public_cdn_base'] : (string) ($s3['endpoint'] ?? '');
        $endpoint = rtrim($baseUrl, '/');
        $bucket = (string) ($s3['bucket'] ?? '');
        $region = (string) ($s3['region'] ?? 'us-east-1');
        $accessKey = (string) ($s3['access_key'] ?? '');
        $secretKey = (string) ($s3['secret_key'] ?? '');
        if ($endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
            throw new RuntimeException('对象存储预签名配置不完整');
        }

        $ttlSeconds = max(30, min(3600, $ttlSeconds));
        $ts = $timestamp ?? time();
        $amzDate = gmdate('Ymd\THis\Z', $ts);
        $dateStamp = gmdate('Ymd', $ts);
        $scope = "{$dateStamp}/{$region}/s3/aws4_request";

        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $port = parse_url($endpoint, PHP_URL_PORT);
        if ($port !== null) {
            $host .= ':' . $port;
        }
        $key = self::objectKey($diskPath);
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
        $canonicalUri = '/' . rawurlencode($bucket) . '/' . $encodedKey;

        $queryParams = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $accessKey . '/' . $scope,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $ttlSeconds,
            'X-Amz-SignedHeaders' => 'host',
        ];
        ksort($queryParams);
        $pairs = [];
        foreach ($queryParams as $k => $v) {
            $pairs[] = rawurlencode($k) . '=' . rawurlencode($v);
        }
        $canonicalQuery = implode('&', $pairs);
        $canonicalRequest = implode("\n", [
            'GET',
            $canonicalUri,
            $canonicalQuery,
            "host:{$host}\n",
            'host',
            'UNSIGNED-PAYLOAD',
        ]);
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        return $endpoint . $canonicalUri . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }
}
