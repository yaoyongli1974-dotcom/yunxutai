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
    /**
     * 解析生效的存储配置：null 表示沿用旧 storage.s3.*，数组表示存储池后端。
     *
     * @param array<string,mixed>|null $backend
     * @return array<string,mixed>
     */
    private static function cfg(?array $backend): array
    {
        if ($backend === null) {
            Settings::load();
            return (array) config('storage.s3', []);
        }
        return [
            'endpoint' => (string) ($backend['endpoint'] ?? ''),
            'bucket' => (string) ($backend['bucket'] ?? ''),
            'region' => (string) (($backend['region'] ?? '') !== '' ? $backend['region'] : 'us-east-1'),
            'prefix' => (string) (($backend['object_prefix'] ?? $backend['prefix'] ?? '') !== ''
                ? ($backend['object_prefix'] ?? $backend['prefix'])
                : 'media'),
            'addressing_style' => (string) ($backend['addressing_style'] ?? 'auto'),
            'provider' => strtolower((string) ($backend['provider'] ?? '')),
            'access_key' => (string) ($backend['access_key'] ?? ''),
            'secret_key' => (string) ($backend['secret_key'] ?? ''),
            'public_cdn_base' => (string) ($backend['public_cdn_base'] ?? ''),
            'max_upload_bytes' => $backend['max_upload_bytes'] ?? config('storage.s3.max_upload_bytes', 536870912),
            'upload_timeout' => $backend['upload_timeout'] ?? config('storage.s3.upload_timeout', 60),
            'download_timeout' => $backend['download_timeout'] ?? config('storage.s3.download_timeout', 120),
            'head_timeout' => $backend['head_timeout'] ?? config('storage.s3.head_timeout', 10),
            'delete_timeout' => $backend['delete_timeout'] ?? config('storage.s3.delete_timeout', 20),
            'list_timeout' => $backend['list_timeout'] ?? config('storage.s3.list_timeout', 30),
            'connect_timeout' => $backend['connect_timeout'] ?? config('storage.s3.connect_timeout', 10),
            'read_timeout' => $backend['read_timeout'] ?? config('storage.s3.read_timeout', 120),
            'retry_limit' => $backend['retry_limit'] ?? config('storage.s3.retry_limit', 0),
            'retry_budget_ms' => $backend['retry_budget_ms'] ?? config('storage.s3.retry_budget_ms', 5000),
        ];
    }

    /**
     * 拒绝已知不兼容的厂商，避免用户以为“能选就能用”。
     * 目前仅阿里云 OSS 使用 OSS4-HMAC-SHA256，与本实现的 AWS SigV4 不兼容。
     *
     * @param array<string,mixed>|null $backend
     */
    private static function assertProviderSupported(?array $backend): void
    {
        if ($backend === null) {
            return;
        }
        if (strtolower((string) ($backend['provider'] ?? '')) === 'oss') {
            throw new RuntimeException('E_PROVIDER_SIGNER_UNSUPPORTED：阿里云 OSS 使用 OSS4 签名，当前实现仅支持 AWS SigV4，请改用 COS / S3 / MinIO');
        }
    }

    /**
     * 生产环境 fail-closed：声明启用了对象存储但必填项缺失时必须显式失败，
     * 不得静默回退本地存储（本地/测试环境保持兼容返回 false）。
     *
     * @param array<string,mixed>|null $backend
     */
    public static function isEnabled(?array $backend = null): bool
    {
        $driver = null;
        if ($backend === null) {
            Settings::load();
            $driver = strtolower(trim((string) config('storage.driver', 'local')));
            if ($driver !== 's3' && $driver !== 'cos') {
                return false;
            }
        }
        $s3 = self::cfg($backend);
        $complete = !empty($s3['endpoint']) && !empty($s3['bucket'])
            && !empty($s3['access_key']) && !empty($s3['secret_key']);
        if ($complete) {
            return true;
        }
        $production = strtolower(trim((string) config('app.env', ''))) === 'production';
        if ($production) {
            $missing = [];
            foreach (['endpoint', 'bucket', 'access_key', 'secret_key'] as $field) {
                if (empty($s3[$field])) {
                    $missing[] = $field;
                }
            }
            throw new RuntimeException(
                'E_STORAGE_CONFIG_INCOMPLETE：生产环境对象存储配置不完整（缺少 ' . implode(',', $missing)
                . '），拒绝回退本地存储'
            );
        }
        return false;
    }

    /**
     * 生成对象键（含前缀）。传入后端时使用该后端自己的前缀。
     *
     * @param array<string,mixed>|null $backend
     */
    public static function objectKey(string $diskPath, ?array $backend = null): string
    {
        return self::keyFor(self::cfg($backend), $diskPath);
    }

    /**
     * @param array<string,mixed> $s3
     */
    private static function keyFor(array $s3, string $diskPath): string
    {
        $prefix = trim((string) ($s3['prefix'] ?? 'media'), '/');
        $clean = ltrim($diskPath, '/');
        return $prefix !== '' ? ($prefix . '/' . $clean) : $clean;
    }

    /**
     * 解析对象存储请求地址。
     *
     * COS/OSS 等云端强制 virtual-hosted 风格：`https://<bucket>.<endpoint-host>/<key>`；
     * MinIO/自建网关通常使用 path 风格：`https://<endpoint-host>/<bucket>/<key>`。
     * 通过 `storage.s3.addressing_style`（auto|virtual|path）可显式覆盖。
     *
     * @param array<string,mixed> $s3
     * @return array{host:string,uri:string,url:string,style:string}
     */
    private static function target(array $s3, string $diskPath): array
    {
        $endpoint = rtrim((string) ($s3['endpoint'] ?? ''), '/');
        $bucket = (string) ($s3['bucket'] ?? '');
        $parts = parse_url($endpoint);
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $host = (string) ($parts['host'] ?? '');
        $port = $parts['port'] ?? null;
        $hostPort = $port !== null ? $host . ':' . $port : $host;

        $key = self::keyFor($s3, $diskPath);
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));

        $style = strtolower(trim((string) ($s3['addressing_style'] ?? 'auto')));
        if (!in_array($style, ['auto', 'virtual', 'path'], true)) {
            $style = 'auto';
        }
        $bucketInHost = $bucket !== '' && str_starts_with($host, $bucket . '.');
        if ($style === 'auto') {
            if ($bucketInHost) {
                $style = 'virtual';
            } elseif (str_contains($host, 'myqcloud.com') || str_contains($host, 'aliyuncs.com')) {
                $style = 'virtual';
            } else {
                $style = 'path';
            }
        }

        if ($style === 'virtual') {
            $signedHost = $bucketInHost || $bucket === '' ? $hostPort : $bucket . '.' . $hostPort;
            $uri = '/' . $encodedKey;
        } else {
            $signedHost = $hostPort;
            $uri = '/' . rawurlencode($bucket) . '/' . $encodedKey;
        }

        return [
            'host' => $signedHost,
            'uri' => $uri,
            'url' => $scheme . '://' . $signedHost . $uri,
            'style' => $style,
        ];
    }

    /** @param array<string,mixed>|null $backend 存储池后端；null 使用旧 storage.s3.* */
    public static function putObject(string $diskPath, string $localFile, string $mime, ?array $backend = null, array $options = []): void
    {
        $startedAt = microtime(true);
        $retries = 0;
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            throw new RuntimeException('对象存储未启用或配置不完整');
        }
        if (!is_file($localFile) || !is_readable($localFile)) {
            throw new RuntimeException('待上传本地文件不可读');
        }
        $s3 = self::cfg($backend);
        $bucket = (string) $s3['bucket'];
        $region = (string) ($s3['region'] ?? 'us-east-1');
        $accessKey = (string) $s3['access_key'];
        $secretKey = (string) $s3['secret_key'];

        $target = self::target($s3, $diskPath);
        $host = $target['host'];
        $canonicalUri = $target['uri'];
        $url = $target['url'];
        $sha256 = hash_file('sha256', $localFile) ?: '';
        $headersMap = S3SyncClient::buildSignedHeaders('PUT', $host, $canonicalUri, $sha256, $accessKey, $secretKey, $region);
        $headersMap['Content-Type'] = $mime;
        $headersMap['Content-Length'] = (string) filesize($localFile);

        $maxBytes = (int) config('storage.s3.max_upload_bytes', 536870912);
        $size = (int) filesize($localFile);
        if ($maxBytes > 0 && $size > $maxBytes) {
            throw new RuntimeException('E_OBJECT_TOO_LARGE：对象超过允许的最大上传大小');
        }
        $timeout = max(5, (int) ($s3['upload_timeout'] ?? 60));
        $connectTimeout = max(1, (int) ($s3['connect_timeout'] ?? 10));
        $retryLimit = max(0, min(10, (int) ($s3['retry_limit'] ?? 0)));

        // 由传输层根据实际发送字节生成 Content-Length，避免与签名头重复/冲突。
        unset($headersMap['Content-Length'], $headersMap['content-length']);
        $headersMap['Expect'] = '';

        // COS/OSS 不接受 PHP http 流封装的 chunked PUT；必须用 cURL 真流式上传。
        if (function_exists('curl_init')) {
            $handle = fopen($localFile, 'rb');
            if ($handle === false) {
                throw new RuntimeException('待上传本地文件不可读');
            }
            $attempts = $retryLimit + 1;
            $lastMessage = '';
            try {
                for ($attempt = 0; $attempt < $attempts; $attempt++) {
                    if ($attempt > 0) {
                        rewind($handle);
                        usleep(min(2000000, 100000 * (2 ** ($attempt - 1))));
                    }
                    // 每次重试重新签名，避免跨日期/时钟窗口导致签名失效。
                    $signed = S3SyncClient::buildSignedHeaders('PUT', $host, $canonicalUri, $sha256, $accessKey, $secretKey, $region);
                    $headerLines = [];
                    foreach ($signed as $k => $v) {
                        $headerLines[] = $k . ': ' . $v;
                    }
                    $headerLines[] = 'Content-Type: ' . $mime;
                    $headerLines[] = 'Expect:';
                    if (!empty($options['if_none_match'])) {
                        $headerLines[] = 'If-None-Match: *';
                    }
                    $ch = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_UPLOAD => true,
                        CURLOPT_INFILE => $handle,
                        CURLOPT_INFILESIZE => $size,
                        CURLOPT_CUSTOMREQUEST => 'PUT',
                        CURLOPT_HTTPHEADER => $headerLines,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_HEADER => false,
                        CURLOPT_TIMEOUT => $timeout,
                        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                        CURLOPT_FOLLOWLOCATION => false,
                        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_SSL_VERIFYHOST => 2,
                    ]);
                    $body = curl_exec($ch);
                    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    $err = curl_error($ch);
                    curl_close($ch);
                    if ($body === false || $code === 0) {
                        $lastMessage = '对象存储上传失败：网络不可达' . ($err !== '' ? '：' . $err : '');
                        if ($attempt < $attempts - 1 && self::retryBudgetAvailable($s3, $startedAt)) {
                            $retries++;
                            continue;
                        }
                        self::logOperation('put', (string) ($s3['provider'] ?? 'cos'), 'failed', 0, 'network_error', $retries, $startedAt, $diskPath);
                        throw new RuntimeException($lastMessage);
                    }
                    if ($code < 200 || $code >= 300) {
                        $codeName = self::extractErrorCode((string) $body);
                        if ($code === 412 || $codeName === 'PreconditionFailed') {
                            self::logOperation('put', (string) ($s3['provider'] ?? 'cos'), 'failed', $code, $codeName !== '' ? $codeName : 'PreconditionFailed', $retries, $startedAt, $diskPath);
                            throw new RuntimeException('E_OBJECT_ALREADY_EXISTS：对象已存在，条件写入被拒绝');
                        }
                        $lastMessage = '对象存储上传失败：HTTP/1.1 ' . $code . ($codeName !== '' ? '（' . $codeName . '）' : '');
                        if ($attempt < $attempts - 1 && self::isRetryableStatus($code) && self::retryBudgetAvailable($s3, $startedAt)) {
                            $retries++;
                            continue;
                        }
                        self::logOperation('put', (string) ($s3['provider'] ?? 'cos'), 'failed', $code, $codeName, $retries, $startedAt, $diskPath);
                        throw new RuntimeException($lastMessage);
                    }
                    self::logOperation('put', (string) ($s3['provider'] ?? 'cos'), 'ok', $code, '', $retries, $startedAt, $diskPath);
                    return;
                }
                throw new RuntimeException($lastMessage);
            } finally {
                fclose($handle);
            }
        }

        // 降级路径（无 ext-curl）：使用字符串请求体，保证兼容性；大小受 max_upload_bytes 限制。
        $body = file_get_contents($localFile);
        if ($body === false) {
            throw new RuntimeException('待上传本地文件不可读');
        }
        $headersMap['Content-Length'] = (string) strlen($body);
        if (!empty($options['if_none_match'])) {
            $headersMap['If-None-Match'] = '*';
        }
        $headerLines = [];
        foreach ($headersMap as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        for ($attempt = 0; $attempt <= $retryLimit; $attempt++) {
            if ($attempt > 0) {
                usleep(self::backoffMicroseconds($attempt - 1));
                $retries++;
            }
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'PUT',
                    'timeout' => $timeout,
                    'ignore_errors' => true,
                    'header' => implode("\r\n", $headerLines) . "\r\n",
                    'content' => $body,
                ],
            ]);
            $res = @file_get_contents($url, false, $ctx);
            $statusLine = $http_response_header[0] ?? '';
            $code = 0;
            if (preg_match('#\s(\d{3})\s#', $statusLine, $sm) === 1) {
                $code = (int) $sm[1];
            }
            if ($res !== false && $code >= 200 && $code < 300) {
                self::logOperation('put', (string) ($s3['provider'] ?? 'cos'), 'ok', $code, '', $retries, $startedAt, $diskPath);
                return;
            }
            if ($code === 412) {
                self::logOperation('put', (string) ($s3['provider'] ?? 'cos'), 'failed', $code, 'PreconditionFailed', $retries, $startedAt, $diskPath);
                throw new RuntimeException('E_OBJECT_ALREADY_EXISTS：对象已存在，条件写入被拒绝');
            }
            $codeName = self::extractErrorCode((string) $res);
            if ($attempt < $retryLimit && ($code === 0 || self::isRetryableStatus($code)) && self::retryBudgetAvailable($s3, $startedAt)) {
                continue;
            }
            self::logOperation('put', (string) ($s3['provider'] ?? 'cos'), 'failed', $code, $codeName, $retries, $startedAt, $diskPath);
            throw new RuntimeException('对象存储上传失败：' . ($statusLine ?: '网络不可达'));
        }
        throw new RuntimeException('对象存储上传失败：重试耗尽');
    }

    /**
     * 删除远端对象并返回可判定结果。
     *
     * @return array{status:string,http_code:int,error:string}
     *   status: deleted | not_found | failed | unknown | disabled
     */
    /** @param array<string,mixed>|null $backend */
    public static function deleteObjectResult(string $diskPath, ?array $backend = null): array
    {
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            return ['status' => 'disabled', 'http_code' => 0, 'error' => '', 'retries' => 0];
        }
        $s3 = self::cfg($backend);
        $bucket = (string) $s3['bucket'];
        $region = (string) ($s3['region'] ?? 'us-east-1');
        $accessKey = (string) $s3['access_key'];
        $secretKey = (string) $s3['secret_key'];
        $target = self::target($s3, $diskPath);
        $host = $target['host'];
        $canonicalUri = $target['uri'];
        $url = $target['url'];
        $emptyHash = hash('sha256', '');
        $limit = max(0, min(10, (int) ($s3['retry_limit'] ?? 0)));
        $attempts = $limit + 1;
        $startedAt = microtime(true);
        $retries = 0;
        $last = ['status' => 'unknown', 'http_code' => 0, 'error' => 'network_or_timeout', 'retries' => 0];
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $headersMap = S3SyncClient::buildSignedHeaders('DELETE', $host, $canonicalUri, $emptyHash, $accessKey, $secretKey, $region);
            $headerLines = [];
            foreach ($headersMap as $k => $v) {
                $headerLines[] = $k . ': ' . $v;
            }
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'DELETE',
                    'timeout' => max(5, (int) ($s3['delete_timeout'] ?? 20)),
                    'ignore_errors' => true,
                    'header' => implode("\r\n", $headerLines) . "\r\n",
                ],
            ]);
            $res = @file_get_contents($url, false, $ctx);
            $statusLine = $http_response_header[0] ?? '';
            if ($res === false) {
                $last = ['status' => 'unknown', 'http_code' => 0, 'error' => 'network_or_timeout', 'retries' => $retries];
                if ($attempt < $attempts - 1 && self::retryBudgetAvailable($s3, $startedAt)) {
                    usleep(self::backoffMicroseconds($attempt));
                    $retries++;
                    continue;
                }
                self::logOperation('delete', (string) ($s3['provider'] ?? 'cos'), 'failed', 0, 'network_error', $retries, $startedAt, $diskPath);
                return $last;
            }
            if (preg_match('#\s(\d{3})\s#', $statusLine, $m) !== 1) {
                $last = ['status' => 'unknown', 'http_code' => 0, 'error' => 'invalid_status_line', 'retries' => $retries];
                self::logOperation('delete', (string) ($s3['provider'] ?? 'cos'), 'failed', 0, 'invalid_status', $retries, $startedAt, $diskPath);
                return $last;
            }
            $code = (int) $m[1];
            if ($code >= 200 && $code < 300) {
                self::logOperation('delete', (string) ($s3['provider'] ?? 'cos'), 'ok', $code, '', $retries, $startedAt, $diskPath);
                return ['status' => 'deleted', 'http_code' => $code, 'error' => '', 'retries' => $retries];
            }
            if ($code === 404) {
                self::logOperation('delete', (string) ($s3['provider'] ?? 'cos'), 'ok', $code, 'NoSuchKey', $retries, $startedAt, $diskPath);
                return ['status' => 'not_found', 'http_code' => $code, 'error' => '', 'retries' => $retries];
            }
            $codeName = self::extractErrorCode((string) $res);
            if ($attempt < $attempts - 1 && self::isRetryableStatus($code) && self::retryBudgetAvailable($s3, $startedAt)) {
                usleep(self::backoffMicroseconds($attempt));
                $retries++;
                continue;
            }
            self::logOperation('delete', (string) ($s3['provider'] ?? 'cos'), 'failed', $code, $codeName, $retries, $startedAt, $diskPath);
            return ['status' => 'failed', 'http_code' => $code, 'error' => mb_substr(trim((string) $res), 0, 200), 'retries' => $retries];
        }
        return $last;
    }

    /** @param array<string,mixed>|null $backend */
    public static function deleteObject(string $diskPath, ?array $backend = null): void
    {
        $result = self::deleteObjectResult($diskPath, $backend);
        if (in_array($result['status'], ['failed'], true)) {
            throw new RuntimeException('对象存储删除失败，HTTP ' . $result['http_code']);
        }
    }

    /**
     * HEAD 对象以核对迁移/删除结果。
     *
     * @return array{status:string,http_code:int,size:?int,etag:?string}
     */
    /** @param array<string,mixed>|null $backend */
    public static function headObject(string $diskPath, ?array $backend = null): array
    {
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            return ['status' => 'disabled', 'http_code' => 0, 'size' => null, 'etag' => null, 'retries' => 0];
        }
        $s3 = self::cfg($backend);
        $bucket = (string) $s3['bucket'];
        $region = (string) ($s3['region'] ?? 'us-east-1');
        $accessKey = (string) $s3['access_key'];
        $secretKey = (string) $s3['secret_key'];
        $target = self::target($s3, $diskPath);
        $host = $target['host'];
        $canonicalUri = $target['uri'];
        $url = $target['url'];
        $emptyHash = hash('sha256', '');
        $limit = max(0, min(10, (int) ($s3['retry_limit'] ?? 0)));
        $attempts = $limit + 1;
        $startedAt = microtime(true);
        $retries = 0;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $headersMap = S3SyncClient::buildSignedHeaders('HEAD', $host, $canonicalUri, $emptyHash, $accessKey, $secretKey, $region);
            $headersMap['X-Amz-Content-Sha256'] = $emptyHash;
            $headerLines = [];
            foreach ($headersMap as $k => $v) {
                $headerLines[] = $k . ': ' . $v;
            }
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'HEAD',
                    'timeout' => max(5, (int) ($s3['head_timeout'] ?? 10)),
                    'ignore_errors' => true,
                    'header' => implode("\r\n", $headerLines) . "\r\n",
                ],
            ]);
            $res = @file_get_contents($url, false, $ctx);
            $statusLine = $http_response_header[0] ?? '';
            if ($res === false || preg_match('#\s(\d{3})\s#', $statusLine, $m) !== 1) {
                if ($attempt < $attempts - 1 && self::retryBudgetAvailable($s3, $startedAt)) {
                    usleep(self::backoffMicroseconds($attempt));
                    $retries++;
                    continue;
                }
                self::logOperation('head', (string) ($s3['provider'] ?? 'cos'), 'failed', 0, 'network_error', $retries, $startedAt, $diskPath);
                return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'etag' => null, 'retries' => $retries];
            }
            $code = (int) $m[1];
            if ($code >= 200 && $code < 300) {
                $size = null;
                $etag = null;
                foreach ($http_response_header as $line) {
                    if (stripos($line, 'Content-Length:') === 0) {
                        $size = (int) trim(substr($line, 15));
                    }
                    if (stripos($line, 'ETag:') === 0) {
                        $etag = trim(substr($line, 5), " \t\"");
                    }
                }
                self::logOperation('head', (string) ($s3['provider'] ?? 'cos'), 'ok', $code, '', $retries, $startedAt, $diskPath);
                return ['status' => 'exists', 'http_code' => $code, 'size' => $size, 'etag' => $etag, 'retries' => $retries];
            }
            if ($code === 404) {
                return ['status' => 'missing', 'http_code' => 404, 'size' => null, 'etag' => null, 'retries' => $retries];
            }
            if ($attempt < $attempts - 1 && self::isRetryableStatus($code) && self::retryBudgetAvailable($s3, $startedAt)) {
                usleep(self::backoffMicroseconds($attempt));
                $retries++;
                continue;
            }
            self::logOperation('head', (string) ($s3['provider'] ?? 'cos'), 'failed', $code, '', $retries, $startedAt, $diskPath);
            return ['status' => 'failed', 'http_code' => $code, 'size' => null, 'etag' => null, 'retries' => $retries];
        }
        return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'etag' => null, 'retries' => $retries];
    }

    /**
     * 桶根地址（用于 ListObjectsV2 等桶级请求），与 target() 使用同一寻址规则。
     *
     * @param array<string,mixed> $s3
     * @return array{host:string,uri:string,url:string}
     */
    private static function bucketRoot(array $s3): array
    {
        $endpoint = rtrim((string) ($s3['endpoint'] ?? ''), '/');
        $bucket = (string) ($s3['bucket'] ?? '');
        $parts = parse_url($endpoint);
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $host = (string) ($parts['host'] ?? '');
        $port = $parts['port'] ?? null;
        $hostPort = $port !== null ? $host . ':' . $port : $host;

        $style = strtolower(trim((string) ($s3['addressing_style'] ?? 'auto')));
        if (!in_array($style, ['auto', 'virtual', 'path'], true)) {
            $style = 'auto';
        }
        $bucketInHost = $bucket !== '' && str_starts_with($host, $bucket . '.');
        if ($style === 'auto') {
            if ($bucketInHost) {
                $style = 'virtual';
            } elseif (str_contains($host, 'myqcloud.com') || str_contains($host, 'aliyuncs.com')) {
                $style = 'virtual';
            } else {
                $style = 'path';
            }
        }
        if ($style === 'virtual') {
            $signedHost = $bucketInHost || $bucket === '' ? $hostPort : $bucket . '.' . $hostPort;
            $uri = '/';
        } else {
            $signedHost = $hostPort;
            $uri = '/' . rawurlencode($bucket);
        }

        return ['host' => $signedHost, 'uri' => $uri, 'url' => $scheme . '://' . $signedHost . $uri];
    }

    /**
     * GET 对象，流式计算实际字节数与 SHA-256，可选落盘到本地文件。
     *
     * 说明：S3 的 ETag 在分片上传/服务端加密等场景并不等于对象内容的 SHA-256，
     * 因此迁移校验统一以“实际读取内容”的摘要为准，绝不把 ETag 当作内容摘要。
     *
     * @param array<string,mixed>|null $backend
     * @return array{status:string,http_code:int,size:?int,sha256:?string,error:string}
     *   status: verified | missing | failed | unknown | disabled
     */
    public static function getObjectResult(string $diskPath, ?array $backend = null, ?string $saveTo = null): array
    {
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            return ['status' => 'disabled', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => '', 'retries' => 0];
        }
        $s3 = self::cfg($backend);
        $target = self::target($s3, $diskPath);
        $host = $target['host'];
        $canonicalUri = $target['uri'];
        $url = $target['url'];
        $emptyHash = hash('sha256', '');
        $timeout = max(5, (int) ($s3['download_timeout'] ?? 120));
        $connectTimeout = max(1, (int) ($s3['connect_timeout'] ?? 10));
        $limit = max(0, min(10, (int) ($s3['retry_limit'] ?? 0)));
        $attempts = $limit + 1;
        $startedAt = microtime(true);
        $retries = 0;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $headersMap = S3SyncClient::buildSignedHeaders(
                'GET',
                $host,
                $canonicalUri,
                $emptyHash,
                (string) $s3['access_key'],
                (string) $s3['secret_key'],
                (string) ($s3['region'] ?? 'us-east-1')
            );
            $headerLines = [];
            foreach ($headersMap as $k => $v) {
                $headerLines[] = $k . ': ' . $v;
            }
            if (function_exists('curl_init')) {
                $hash = hash_init('sha256');
                $bytes = 0;
                $errorBody = '';
                $handle = null;
                if ($saveTo !== null) {
                    $handle = @fopen($saveTo, 'wb');
                    if ($handle === false) {
                        return ['status' => 'failed', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => 'E_LOCAL_WRITE', 'retries' => $retries];
                    }
                }
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_CUSTOMREQUEST => 'GET',
                    CURLOPT_HTTPHEADER => $headerLines,
                    CURLOPT_RETURNTRANSFER => false,
                    CURLOPT_HEADER => false,
                    CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$hash, &$bytes, &$errorBody, $handle): int {
                        $length = strlen($chunk);
                        $bytes += $length;
                        hash_update($hash, $chunk);
                        if ($handle !== null) {
                            fwrite($handle, $chunk);
                        } elseif (strlen($errorBody) < 4096) {
                            $errorBody .= substr($chunk, 0, 4096 - strlen($errorBody));
                        }
                        return $length;
                    },
                ]);
                $ok = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $err = curl_error($ch);
                curl_close($ch);
                if ($handle !== null) {
                    fclose($handle);
                }
                if ($ok === false || $code === 0) {
                    if ($saveTo !== null) {
                        @unlink($saveTo);
                    }
                    if ($attempt < $attempts - 1 && self::retryBudgetAvailable($s3, $startedAt)) {
                        usleep(self::backoffMicroseconds($attempt));
                        $retries++;
                        continue;
                    }
                    self::logOperation('get', (string) ($s3['provider'] ?? 'cos'), 'failed', 0, 'network_error', $retries, $startedAt, $diskPath);
                    return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => $err !== '' ? $err : 'network_or_timeout', 'retries' => $retries];
                }
                if ($code === 404) {
                    if ($saveTo !== null) {
                        @unlink($saveTo);
                    }
                    return ['status' => 'missing', 'http_code' => 404, 'size' => null, 'sha256' => null, 'error' => '', 'retries' => $retries];
                }
                if ($code < 200 || $code >= 300) {
                    if ($saveTo !== null) {
                        @unlink($saveTo);
                    }
                    if ($attempt < $attempts - 1 && self::isRetryableStatus($code) && self::retryBudgetAvailable($s3, $startedAt)) {
                        usleep(self::backoffMicroseconds($attempt));
                        $retries++;
                        continue;
                    }
                    $codeName = self::extractErrorCode($errorBody);
                    self::logOperation('get', (string) ($s3['provider'] ?? 'cos'), 'failed', $code, $codeName, $retries, $startedAt, $diskPath);
                    return ['status' => 'failed', 'http_code' => $code, 'size' => null, 'sha256' => null, 'error' => mb_substr(trim($errorBody), 0, 200), 'retries' => $retries];
                }
                self::logOperation('get', (string) ($s3['provider'] ?? 'cos'), 'verified', $code, '', $retries, $startedAt, $diskPath);
                return ['status' => 'verified', 'http_code' => $code, 'size' => $bytes, 'sha256' => hash_final($hash), 'error' => '', 'retries' => $retries];
            }

            // 无 ext-curl 的降级路径：小对象可用；大对象会占用内存，仅作兜底。
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => $timeout,
                    'ignore_errors' => true,
                    'header' => implode("\r\n", $headerLines) . "\r\n",
                ],
            ]);
            $res = @file_get_contents($url, false, $ctx);
            $statusLine = $http_response_header[0] ?? '';
            if ($res === false) {
                if ($attempt < $attempts - 1 && self::retryBudgetAvailable($s3, $startedAt)) {
                    usleep(self::backoffMicroseconds($attempt));
                    $retries++;
                    continue;
                }
                return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => 'network_or_timeout', 'retries' => $retries];
            }
            if (preg_match('#\s(\d{3})\s#', $statusLine, $m) !== 1) {
                return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => 'invalid_status_line', 'retries' => $retries];
            }
            $code = (int) $m[1];
            if ($code === 404) {
                return ['status' => 'missing', 'http_code' => 404, 'size' => null, 'sha256' => null, 'error' => '', 'retries' => $retries];
            }
            if ($code < 200 || $code >= 300) {
                if ($attempt < $attempts - 1 && self::isRetryableStatus($code) && self::retryBudgetAvailable($s3, $startedAt)) {
                    usleep(self::backoffMicroseconds($attempt));
                    $retries++;
                    continue;
                }
                return ['status' => 'failed', 'http_code' => $code, 'size' => null, 'sha256' => null, 'error' => mb_substr(trim((string) $res), 0, 200), 'retries' => $retries];
            }
            if ($saveTo !== null && @file_put_contents($saveTo, $res) === false) {
                return ['status' => 'failed', 'http_code' => $code, 'size' => null, 'sha256' => null, 'error' => 'E_LOCAL_WRITE', 'retries' => $retries];
            }
            return ['status' => 'verified', 'http_code' => $code, 'size' => strlen($res), 'sha256' => hash('sha256', $res), 'error' => '', 'retries' => $retries];
        }
        return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => 'retry_exhausted', 'retries' => $retries];
    }

    /**
     * 读取并校验对象内容，绝不把 ETag 当作内容摘要。
     *
     * @param array<string,mixed>|null $backend
     * @return array{status:string,size:?int,sha256:?string,error:string}
     *   status: verified | missing | failed | unknown | disabled
     */
    public static function verifyObject(string $diskPath, ?array $backend = null): array
    {
        $result = self::getObjectResult($diskPath, $backend);
        return [
            'status' => $result['status'],
            'size' => $result['size'],
            'sha256' => $result['sha256'],
            'error' => $result['error'],
        ];
    }

    /**
     * 流式列举桶内对象（ListObjectsV2），仅用于容量对账与探针残留清理。
     *
     * @param array<string,mixed>|null $backend
     * @return array{status:string,objects:list<array{key:string,size:int}>,truncated:bool,error:string}
     */
    public static function listObjects(?array $backend, string $prefix = '', int $maxKeys = 1000, int $maxPages = 10): array
    {
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            return ['status' => 'disabled', 'objects' => [], 'truncated' => false, 'error' => ''];
        }
        $s3 = self::cfg($backend);
        $root = self::bucketRoot($s3);
        $emptyHash = hash('sha256', '');
        $objects = [];
        $token = '';
        $truncated = false;
        for ($page = 0; $page < $maxPages; $page++) {
            $params = [
                'list-type' => '2',
                'max-keys' => (string) max(1, min(1000, $maxKeys)),
            ];
            if ($prefix !== '') {
                $params['prefix'] = $prefix;
            }
            if ($token !== '') {
                $params['continuation-token'] = $token;
            }
            ksort($params);
            $pairs = [];
            foreach ($params as $k => $v) {
                $pairs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
            }
            $canonicalQuery = implode('&', $pairs);
            $headersMap = S3SyncClient::buildSignedHeaders(
                'GET',
                $root['host'],
                $root['uri'],
                $emptyHash,
                (string) $s3['access_key'],
                (string) $s3['secret_key'],
                (string) ($s3['region'] ?? 'us-east-1'),
                's3',
                null,
                $canonicalQuery
            );
            $headerLines = [];
            foreach ($headersMap as $k => $v) {
                $headerLines[] = $k . ': ' . $v;
            }
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => max(5, (int) ($s3['list_timeout'] ?? 30)),
                    'ignore_errors' => true,
                    'header' => implode("\r\n", $headerLines) . "\r\n",
                ],
            ]);
            $body = @file_get_contents($root['url'] . '?' . $canonicalQuery, false, $ctx);
            $statusLine = $http_response_header[0] ?? '';
            if ($body === false || preg_match('#\s(\d{3})\s#', $statusLine, $m) !== 1) {
                return ['status' => 'unknown', 'objects' => $objects, 'truncated' => true, 'error' => 'network_or_timeout'];
            }
            $code = (int) $m[1];
            if ($code < 200 || $code >= 300) {
                return ['status' => 'failed', 'objects' => $objects, 'truncated' => true, 'error' => 'HTTP ' . $code . ' ' . mb_substr(trim($body), 0, 120)];
            }
            $xml = @simplexml_load_string($body);
            if ($xml === false) {
                return ['status' => 'failed', 'objects' => $objects, 'truncated' => true, 'error' => 'invalid_xml'];
            }
            foreach ($xml->Contents as $item) {
                $objects[] = [
                    'key' => (string) $item->Key,
                    'size' => (int) $item->Size,
                ];
            }
            $isTruncated = strtolower((string) $xml->IsTruncated) === 'true';
            if (!$isTruncated) {
                return ['status' => 'ok', 'objects' => $objects, 'truncated' => false, 'error' => ''];
            }
            $token = (string) $xml->NextContinuationToken;
            if ($token === '') {
                return ['status' => 'ok', 'objects' => $objects, 'truncated' => true, 'error' => ''];
            }
            $truncated = true;
        }
        return ['status' => 'ok', 'objects' => $objects, 'truncated' => $truncated, 'error' => ''];
    }

    /**
     * 生成标准 AWS SigV4 Query String 预签名 GET URL（无需发网络请求，纯离线计算）。
     *
     * @param array<string,mixed>|null $overrideCfg 测试可注入端点与凭证
     */
    public static function presignedGetUrl(string $diskPath, int $ttlSeconds = 300, ?array $overrideCfg = null, ?int $timestamp = null, ?array $backend = null): string
    {
        if ($overrideCfg === null) {
            self::assertProviderSupported($backend);
        }
        $s3 = $overrideCfg ?? self::cfg($backend);
        $bucket = (string) ($s3['bucket'] ?? '');
        $region = (string) ($s3['region'] ?? 'us-east-1');
        $accessKey = (string) ($s3['access_key'] ?? '');
        $secretKey = (string) ($s3['secret_key'] ?? '');
        if ($bucket === '' || $accessKey === '' || $secretKey === '') {
            throw new RuntimeException('对象存储预签名配置不完整');
        }

        $ttlSeconds = max(30, min(3600, $ttlSeconds));
        $ts = $timestamp ?? time();
        $amzDate = gmdate('Ymd\THis\Z', $ts);
        $dateStamp = gmdate('Ymd', $ts);
        $scope = "{$dateStamp}/{$region}/s3/aws4_request";

        // 安全边界：私有档案的下载 URL 必须直达源站并带 SigV4 签名。
        // public_cdn_base 仅可用于明确公开的对象，绝不能用于档案/原始副本等私有资料，
        // 否则 CDN 边缘缓存与访问日志会绕过应用层资源级鉴权。
        $target = self::target($s3, $diskPath);
        $host = $target['host'];
        $canonicalUri = $target['uri'];
        $urlBase = $target['url'];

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

        return $urlBase . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }


    private static function backoffMicroseconds(int $attempt): int
    {
        $base = 50000 * (2 ** max(0, min(5, $attempt)));
        return $base + random_int(0, 25000);
    }

    /** @param array<string,mixed> $s3 */
    private static function retryBudgetAvailable(array $s3, float $startedAt): bool
    {
        $budgetMs = max(100, (int) ($s3['retry_budget_ms'] ?? 5000));
        return (microtime(true) - $startedAt) * 1000 < $budgetMs;
    }

    private static function logOperation(string $operation, string $provider, string $result, int $status, string $errorCode, int $retries, float $startedAt, string $diskPath): void
    {
        try {
            \App\Services\StorageOperationLog::record(
                $operation,
                $provider,
                $result,
                $status,
                $errorCode,
                $retries,
                (int) round((microtime(true) - $startedAt) * 1000),
                $diskPath
            );
        } catch (\Throwable) {
        }
    }

    /**
     * @param array<string,mixed> $s3
     * @param array<string,string> $extraHeaders
     * @param array<string,string> $query
     * @return array{status:int,body:string,headers:array<string,string>,error:string}
     */
    private static function multipartHttp(array $s3, string $method, string $diskPath, array $query, string $payloadSha, ?string $filePath, ?string $body, array $extraHeaders): array
    {
        $target = self::target($s3, $diskPath);
        $host = $target['host'];
        $uri = $target['uri'];
        $region = (string) ($s3['region'] ?? 'us-east-1');
        ksort($query);
        $pairs = [];
        foreach ($query as $k => $v) {
            $pairs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }
        $canonicalQuery = implode('&', $pairs);
        $signed = S3SyncClient::buildSignedHeaders(
            $method,
            $host,
            $uri,
            $payloadSha,
            (string) $s3['access_key'],
            (string) $s3['secret_key'],
            $region,
            's3',
            null,
            $canonicalQuery
        );
        $headerLines = [];
        foreach ($signed as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        foreach ($extraHeaders as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        $url = $target['url'] . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');
        $timeout = max(5, (int) ($s3['upload_timeout'] ?? 60));
        $connectTimeout = max(1, (int) ($s3['connect_timeout'] ?? 10));
        $respHeaders = [];
        if (!function_exists('curl_init')) {
            $streamOpts = [
                'method' => $method,
                'timeout' => $timeout,
                'ignore_errors' => true,
                'header' => implode("\r\n", $headerLines) . "\r\n",
            ];
            if ($body !== null) {
                $streamOpts['content'] = $body;
            } elseif ($filePath !== null) {
                $streamOpts['content'] = file_get_contents($filePath);
            }
            $ctx = stream_context_create(['http' => $streamOpts]);
            $res = @file_get_contents($url, false, $ctx);
            $statusLine = $http_response_header[0] ?? '';
            $status = 0;
            if (preg_match('#\s(\d{3})\s#', $statusLine, $sm) === 1) {
                $status = (int) $sm[1];
            }
            $respHeaders = [];
            foreach ($http_response_header as $line) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
            }
            return ['status' => $status, 'body' => $res === false ? '' : (string) $res, 'headers' => $respHeaders, 'error' => $res === false ? 'network_error' : ''];
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ];
        if ($filePath !== null) {
            $handle = fopen($filePath, 'rb');
            if ($handle === false) {
                return ['status' => 0, 'body' => '', 'headers' => [], 'error' => 'E_LOCAL_READ'];
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $handle;
            $opts[CURLOPT_INFILESIZE] = (int) filesize($filePath);
            curl_setopt_array($ch, $opts);
            $result = curl_exec($ch);
            fclose($handle);
        } else {
            if ($body !== null) {
                $opts[CURLOPT_POSTFIELDS] = $body;
            }
            curl_setopt_array($ch, $opts);
            $result = curl_exec($ch);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => $result === false ? 0 : $status, 'body' => $result === false ? '' : (string) $result, 'headers' => $respHeaders, 'error' => $result === false ? ($err !== '' ? $err : 'network_error') : ''];
    }

    public static function initiateMultipartUpload(string $diskPath, string $mime, ?array $backend = null): string
    {
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            throw new RuntimeException('对象存储未启用或配置不完整');
        }
        $s3 = self::cfg($backend);
        $startedAt = microtime(true);
        $limit = max(0, min(10, (int) ($s3['retry_limit'] ?? 0)));
        $retries = 0;
        for ($attempt = 0; $attempt <= $limit; $attempt++) {
            $resp = self::multipartHttp($s3, 'POST', $diskPath, ['uploads' => ''], hash('sha256', ''), null, '', ['Content-Type' => $mime]);
            if ($resp['status'] >= 200 && $resp['status'] < 300) {
                if (preg_match('#<UploadId>([^<]+)</UploadId>#', $resp['body'], $m) !== 1) {
                    throw new RuntimeException('E_MULTIPART_INIT_FAILED：响应缺少 UploadId');
                }
                self::logOperation('multipart_init', (string) ($s3['provider'] ?? 'cos'), 'ok', $resp['status'], '', $retries, $startedAt, $diskPath);
                return $m[1];
            }
            $codeName = self::extractErrorCode($resp['body']);
            if ($attempt < $limit && (self::isRetryableStatus($resp['status']) || $resp['status'] === 0) && self::retryBudgetAvailable($s3, $startedAt)) {
                usleep(self::backoffMicroseconds($attempt));
                $retries++;
                continue;
            }
            self::logOperation('multipart_init', (string) ($s3['provider'] ?? 'cos'), 'failed', $resp['status'], $codeName, $retries, $startedAt, $diskPath);
            throw new RuntimeException('对象存储 Multipart 初始化失败：HTTP ' . $resp['status'] . ($codeName !== '' ? '（' . $codeName . '）' : ''));
        }
        throw new RuntimeException('对象存储 Multipart 初始化失败');
    }

    /**
     * @return array{etag:string,size:int,sha256:string,retries:int}
     */
    public static function uploadMultipartPart(string $diskPath, string $uploadId, int $partNumber, string $localFile, ?array $backend = null): array
    {
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            throw new RuntimeException('对象存储未启用或配置不完整');
        }
        if ($partNumber < 1 || $partNumber > 10000 || !is_file($localFile) || !is_readable($localFile)) {
            throw new RuntimeException('E_MULTIPART_PART_INVALID：分片编号或文件非法');
        }
        $s3 = self::cfg($backend);
        $startedAt = microtime(true);
        $limit = max(0, min(10, (int) ($s3['retry_limit'] ?? 0)));
        $retries = 0;
        $payloadSha = hash_file('sha256', $localFile) ?: '';
        for ($attempt = 0; $attempt <= $limit; $attempt++) {
            $resp = self::multipartHttp($s3, 'PUT', $diskPath, ['partNumber' => (string) $partNumber, 'uploadId' => $uploadId], $payloadSha, $localFile, null, ['Content-Type' => 'application/octet-stream']);
            if ($resp['status'] >= 200 && $resp['status'] < 300) {
                $etag = trim((string) ($resp['headers']['etag'] ?? ''), '"');
                if ($etag === '') {
                    throw new RuntimeException('E_MULTIPART_PART_NO_ETAG：分片上传响应缺少 ETag');
                }
                self::logOperation('multipart_put', (string) ($s3['provider'] ?? 'cos'), 'ok', $resp['status'], '', $retries, $startedAt, $diskPath);
                return ['etag' => $etag, 'size' => (int) filesize($localFile), 'sha256' => $payloadSha, 'retries' => $retries];
            }
            $codeName = self::extractErrorCode($resp['body']);
            if ($attempt < $limit && (self::isRetryableStatus($resp['status']) || $resp['status'] === 0) && self::retryBudgetAvailable($s3, $startedAt)) {
                usleep(self::backoffMicroseconds($attempt));
                $retries++;
                continue;
            }
            self::logOperation('multipart_put', (string) ($s3['provider'] ?? 'cos'), 'failed', $resp['status'], $codeName, $retries, $startedAt, $diskPath);
            throw new RuntimeException('对象存储分片上传失败：HTTP ' . $resp['status'] . ($codeName !== '' ? '（' . $codeName . '）' : ''));
        }
        throw new RuntimeException('对象存储分片上传失败');
    }

    /**
     * @return array{parts:array<int,array{etag:string,size:int}>,retries:int}
     */
    public static function listMultipartParts(string $diskPath, string $uploadId, ?array $backend = null): array
    {
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            throw new RuntimeException('对象存储未启用或配置不完整');
        }
        $s3 = self::cfg($backend);
        $startedAt = microtime(true);
        $limit = max(0, min(10, (int) ($s3['retry_limit'] ?? 0)));
        $retries = 0;
        for ($attempt = 0; $attempt <= $limit; $attempt++) {
            $resp = self::multipartHttp($s3, 'GET', $diskPath, ['uploadId' => $uploadId], hash('sha256', ''), null, null, []);
            if ($resp['status'] >= 200 && $resp['status'] < 300) {
                $parts = [];
                if (preg_match_all('#<Part>(.*?)</Part>#s', $resp['body'], $matches) > 0) {
                    foreach ($matches[1] as $block) {
                        $num = preg_match('#<PartNumber>(\d+)</PartNumber>#', $block, $n) === 1 ? (int) $n[1] : 0;
                        $etag = preg_match('#<ETag>([^<]+)</ETag>#', $block, $e) === 1 ? trim($e[1], '"') : '';
                        $size = preg_match('#<Size>(\d+)</Size>#', $block, $s) === 1 ? (int) $s[1] : 0;
                        if ($num > 0 && $etag !== '') {
                            $parts[$num] = ['etag' => $etag, 'size' => $size];
                        }
                    }
                }
                ksort($parts);
                return ['parts' => $parts, 'retries' => $retries];
            }
            $codeName = self::extractErrorCode($resp['body']);
            if ($attempt < $limit && (self::isRetryableStatus($resp['status']) || $resp['status'] === 0) && self::retryBudgetAvailable($s3, $startedAt)) {
                usleep(self::backoffMicroseconds($attempt));
                $retries++;
                continue;
            }
            throw new RuntimeException('对象存储 Multipart 分片列表失败：HTTP ' . $resp['status'] . ($codeName !== '' ? '（' . $codeName . '）' : ''));
        }
        throw new RuntimeException('对象存储 Multipart 分片列表失败');
    }

    /** @param array<int,array{etag:string}> $parts */
    public static function completeMultipartUpload(string $diskPath, string $uploadId, array $parts, ?array $backend = null, array $options = []): bool
    {
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            throw new RuntimeException('对象存储未启用或配置不完整');
        }
        ksort($parts);
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $number => $part) {
            $etag = htmlspecialchars((string) $part['etag'], ENT_XML1);
            $xml .= '<Part><PartNumber>' . (int) $number . '</PartNumber><ETag>"' . $etag . '"</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $s3 = self::cfg($backend);
        $startedAt = microtime(true);
        $limit = max(0, min(10, (int) ($s3['retry_limit'] ?? 0)));
        $retries = 0;
        $headers = ['Content-Type' => 'application/xml'];
        if (!empty($options['if_none_match'])) {
            $headers['If-None-Match'] = '*';
        }
        for ($attempt = 0; $attempt <= $limit; $attempt++) {
            $resp = self::multipartHttp($s3, 'POST', $diskPath, ['uploadId' => $uploadId], hash('sha256', $xml), null, $xml, $headers);
            if ($resp['status'] >= 200 && $resp['status'] < 300) {
                self::logOperation('multipart_complete', (string) ($s3['provider'] ?? 'cos'), 'ok', $resp['status'], '', $retries, $startedAt, $diskPath);
                return true;
            }
            $codeName = self::extractErrorCode($resp['body']);
            if ($resp['status'] === 412 || $codeName === 'PreconditionFailed') {
                self::logOperation('multipart_complete', (string) ($s3['provider'] ?? 'cos'), 'failed', $resp['status'], 'PreconditionFailed', $retries, $startedAt, $diskPath);
                throw new RuntimeException('E_OBJECT_ALREADY_EXISTS：对象已存在，Multipart 条件写入被拒绝');
            }
            if ($attempt < $limit && (self::isRetryableStatus($resp['status']) || $resp['status'] === 0) && self::retryBudgetAvailable($s3, $startedAt)) {
                usleep(self::backoffMicroseconds($attempt));
                $retries++;
                continue;
            }
            self::logOperation('multipart_complete', (string) ($s3['provider'] ?? 'cos'), 'failed', $resp['status'], $codeName, $retries, $startedAt, $diskPath);
            throw new RuntimeException('对象存储 Multipart 完成失败：HTTP ' . $resp['status'] . ($codeName !== '' ? '（' . $codeName . '）' : ''));
        }
        throw new RuntimeException('对象存储 Multipart 完成失败');
    }

    /** @return array{status:string,http_code:int,retries:int} */
    public static function abortMultipartUpload(string $diskPath, string $uploadId, ?array $backend = null): array
    {
        self::assertProviderSupported($backend);
        if (!self::isEnabled($backend)) {
            return ['status' => 'disabled', 'http_code' => 0, 'retries' => 0];
        }
        $s3 = self::cfg($backend);
        $startedAt = microtime(true);
        $limit = max(0, min(10, (int) ($s3['retry_limit'] ?? 0)));
        $retries = 0;
        for ($attempt = 0; $attempt <= $limit; $attempt++) {
            $resp = self::multipartHttp($s3, 'DELETE', $diskPath, ['uploadId' => $uploadId], hash('sha256', ''), null, null, []);
            if ($resp['status'] >= 200 && $resp['status'] < 300) {
                self::logOperation('multipart_abort', (string) ($s3['provider'] ?? 'cos'), 'ok', $resp['status'], '', $retries, $startedAt, $diskPath);
                return ['status' => 'aborted', 'http_code' => $resp['status'], 'retries' => $retries];
            }
            if ($resp['status'] === 404) {
                return ['status' => 'not_found', 'http_code' => 404, 'retries' => $retries];
            }
            $codeName = self::extractErrorCode($resp['body']);
            if ($attempt < $limit && (self::isRetryableStatus($resp['status']) || $resp['status'] === 0) && self::retryBudgetAvailable($s3, $startedAt)) {
                usleep(self::backoffMicroseconds($attempt));
                $retries++;
                continue;
            }
            self::logOperation('multipart_abort', (string) ($s3['provider'] ?? 'cos'), 'failed', $resp['status'], $codeName, $retries, $startedAt, $diskPath);
            return ['status' => 'failed', 'http_code' => $resp['status'], 'retries' => $retries];
        }
        return ['status' => 'failed', 'http_code' => 0, 'retries' => $retries];
    }

    private static function extractErrorCode(string $body): string
    {
        return preg_match('#<Code>([^<]+)</Code>#', $body, $m) === 1 ? $m[1] : '';
    }

    private static function isRetryableStatus(int $status): bool
    {
        return $status === 408 || $status === 429 || $status >= 500;
    }
}
