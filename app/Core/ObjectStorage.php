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
            'max_upload_bytes' => config('storage.s3.max_upload_bytes', 536870912),
            'upload_timeout' => config('storage.s3.upload_timeout', 60),
            'download_timeout' => config('storage.s3.download_timeout', 120),
            'head_timeout' => config('storage.s3.head_timeout', 10),
            'delete_timeout' => config('storage.s3.delete_timeout', 20),
            'list_timeout' => config('storage.s3.list_timeout', 30),
            'connect_timeout' => config('storage.s3.connect_timeout', 10),
            'read_timeout' => config('storage.s3.read_timeout', 120),
            'retry_limit' => config('storage.s3.retry_limit', 0),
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
    public static function putObject(string $diskPath, string $localFile, string $mime, ?array $backend = null): void
    {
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
                        if ($attempt < $attempts - 1) {
                            continue;
                        }
                        throw new RuntimeException($lastMessage);
                    }
                    if ($code < 200 || $code >= 300) {
                        $codeName = self::extractErrorCode((string) $body);
                        $lastMessage = '对象存储上传失败：HTTP/1.1 ' . $code . ($codeName !== '' ? '（' . $codeName . '）' : '');
                        if ($attempt < $attempts - 1 && self::isRetryableStatus($code)) {
                            continue;
                        }
                        throw new RuntimeException($lastMessage);
                    }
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
        $headerLines = [];
        foreach ($headersMap as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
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
        if ($res === false || preg_match('#\s(2\d\d)\s#', $statusLine) !== 1) {
            throw new RuntimeException('对象存储上传失败：' . ($statusLine ?: '网络不可达'));
        }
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
            return ['status' => 'disabled', 'http_code' => 0, 'error' => ''];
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
            // 结果未知：可能是已删除、超时或网络断开，必须交给重试任务再次确认。
            return ['status' => 'unknown', 'http_code' => 0, 'error' => 'network_or_timeout'];
        }
        if (preg_match('#\s(\d{3})\s#', $statusLine, $m) !== 1) {
            return ['status' => 'unknown', 'http_code' => 0, 'error' => 'invalid_status_line'];
        }
        $code = (int) $m[1];
        if ($code >= 200 && $code < 300) {
            return ['status' => 'deleted', 'http_code' => $code, 'error' => ''];
        }
        if ($code === 404) {
            return ['status' => 'not_found', 'http_code' => $code, 'error' => ''];
        }
        return ['status' => 'failed', 'http_code' => $code, 'error' => mb_substr(trim((string) $res), 0, 200)];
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
            return ['status' => 'disabled', 'http_code' => 0, 'size' => null, 'etag' => null];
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
        $headersMap = S3SyncClient::buildSignedHeaders('HEAD', $host, $canonicalUri, $emptyHash, $accessKey, $secretKey, $region);
        // HEAD 的签名载荷固定为空哈希；显式声明避免部分兼容实现回退为 GET 语义。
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
            return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'etag' => null];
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
            return ['status' => 'exists', 'http_code' => $code, 'size' => $size, 'etag' => $etag];
        }
        if ($code === 404) {
            return ['status' => 'missing', 'http_code' => $code, 'size' => null, 'etag' => null];
        }
        return ['status' => 'failed', 'http_code' => $code, 'size' => null, 'etag' => null];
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
            return ['status' => 'disabled', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => ''];
        }
        $s3 = self::cfg($backend);
        $target = self::target($s3, $diskPath);
        $host = $target['host'];
        $canonicalUri = $target['uri'];
        $url = $target['url'];
        $emptyHash = hash('sha256', '');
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
        $timeout = max(5, (int) ($s3['download_timeout'] ?? 120));
        $connectTimeout = max(1, (int) ($s3['connect_timeout'] ?? 10));
        $tmpFile = $saveTo;

        if (function_exists('curl_init')) {
            $hash = hash_init('sha256');
            $bytes = 0;
            $errorBody = '';
            $handle = null;
            if ($tmpFile !== null) {
                $handle = @fopen($tmpFile, 'wb');
                if ($handle === false) {
                    return ['status' => 'failed', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => 'E_LOCAL_WRITE'];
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
                return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => $err !== '' ? $err : 'network_or_timeout'];
            }
            if ($code === 404) {
                if ($saveTo !== null) {
                    @unlink($saveTo);
                }
                return ['status' => 'missing', 'http_code' => 404, 'size' => null, 'sha256' => null, 'error' => ''];
            }
            if ($code < 200 || $code >= 300) {
                if ($saveTo !== null) {
                    @unlink($saveTo);
                }
                return ['status' => 'failed', 'http_code' => $code, 'size' => null, 'sha256' => null, 'error' => mb_substr(trim($errorBody), 0, 200)];
            }
            return ['status' => 'verified', 'http_code' => $code, 'size' => $bytes, 'sha256' => hash_final($hash), 'error' => ''];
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
            return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => 'network_or_timeout'];
        }
        if (preg_match('#\s(\d{3})\s#', $statusLine, $m) !== 1) {
            return ['status' => 'unknown', 'http_code' => 0, 'size' => null, 'sha256' => null, 'error' => 'invalid_status_line'];
        }
        $code = (int) $m[1];
        if ($code === 404) {
            return ['status' => 'missing', 'http_code' => 404, 'size' => null, 'sha256' => null, 'error' => ''];
        }
        if ($code < 200 || $code >= 300) {
            return ['status' => 'failed', 'http_code' => $code, 'size' => null, 'sha256' => null, 'error' => mb_substr(trim((string) $res), 0, 200)];
        }
        if ($saveTo !== null && @file_put_contents($saveTo, $res) === false) {
            return ['status' => 'failed', 'http_code' => $code, 'size' => null, 'sha256' => null, 'error' => 'E_LOCAL_WRITE'];
        }
        return ['status' => 'verified', 'http_code' => $code, 'size' => strlen($res), 'sha256' => hash('sha256', $res), 'error' => ''];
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

    private static function extractErrorCode(string $body): string
    {
        return preg_match('#<Code>([^<]+)</Code>#', $body, $m) === 1 ? $m[1] : '';
    }

    private static function isRetryableStatus(int $status): bool
    {
        return $status === 408 || $status === 429 || $status >= 500;
    }
}
