<?php
declare(strict_types=1);

/**
 * 测试专用 S3/COS 兼容服务器（不做签名校验）。
 *
 * 用途：在 CI / 本地测试中提供可控的对象存储，验证上传、Multipart、条件写入、
 * 重试、迁移、探针与对账链路；避免把 Mock 结果冒充真实云厂商验证。生产环境绝不加载本文件。
 *
 * 启动：
 *   FAKE_S3_DATA=/tmp/yxt-fake-s3 php -S 127.0.0.1:8111 tests/Support/fake-s3-router.php
 *
 * 故障注入（仅测试）：
 *   Key 中存在以下片段时返回对应故障：
 *   __fake_fail_put__ / __fake_fail_get__ / __fake_fail_head__ / __fake_fail_delete__
 *   __fake_corrupt__（GET 返回同长度但内容被篡改的对象）
 *   __fake_403__（所有请求返回 403 AccessDenied）
 *   __fake_transient_<op>_<N>__（前 N 次对应操作返回 500，之后成功；op=put|get|head|delete）
 *   __fake_delete_lost_once__（首次 DELETE 真正删除后返回 500，第二次返回 404）
 *   __fake_fail_complete__（Multipart Complete 返回 500）
 * 全局标记文件：__fail_put_all__ / __corrupt_all__ / __corrupt_put_all__ / __fail_delete_all__
 */

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$pathOnly = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
$segments = explode('/', trim($pathOnly, '/'));
$bucket = rawurldecode((string) array_shift($segments));
$key = implode('/', array_map('rawurldecode', $segments));
$query = $_GET;
$rawBody = static fn (): string => (string) file_get_contents('php://input');

$root = getenv('FAKE_S3_DATA') ?: sys_get_temp_dir() . '/yxt-fake-s3';
if (!is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root)) {
    http_response_code(500);
    echo 'data dir unavailable';
    exit;
}

$id = hash('sha256', $bucket . "\0" . $key);
$dataFile = $root . '/' . $id . '.data';
$metaFile = $root . '/' . $id . '.meta';

$fail = static function (string $needle) use ($key): bool {
    return str_contains($key, $needle);
};

$send = static function (int $code, array $headers = [], string $body = ''): never {
    http_response_code($code);
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    if ($body !== '') {
        echo $body;
    }
    exit;
};

$errorXml = static fn (string $code, string $message): string =>
    '<?xml version="1.0" encoding="UTF-8"?><Error><Code>' . htmlspecialchars($code, ENT_XML1)
    . '</Code><Message>' . htmlspecialchars($message, ENT_XML1) . '</Message></Error>';

$transientFail = static function (string $op) use ($key, $root, $id): bool {
    if (preg_match('#__fake_transient_' . preg_quote($op, '#') . '_(\d+)__#', $key, $m) !== 1) {
        return false;
    }
    $remaining = (int) $m[1];
    $counterFile = $root . '/counter-' . $id . '-' . $op;
    if (is_file($counterFile)) {
        $remaining = (int) file_get_contents($counterFile);
    }
    if ($remaining <= 0) {
        return false;
    }
    file_put_contents($counterFile, (string) ($remaining - 1));
    return true;
};

if ($bucket === '' || $bucket === 'favicon.ico') {
    $send(400, [], 'bucket required');
}
if ($fail('__fake_403__')) {
    $send(403, ['Content-Type' => 'application/xml'], $errorXml('AccessDenied', 'injected forbidden'));
}

// Multipart：初始化（POST ?uploads）
if ($method === 'POST' && array_key_exists('uploads', $query)) {
    $uploadId = 'mpu' . bin2hex(random_bytes(10));
    $mpuKey = preg_replace('/[^A-Za-z0-9_-]/', '', $uploadId);
    file_put_contents($root . '/mpu-' . $mpuKey . '.json', json_encode([
        'bucket' => $bucket, 'key' => $key, 'created' => time(),
    ]));
    $xml = '<?xml version="1.0" encoding="UTF-8"?><InitiateMultipartUploadResult>'
        . '<Bucket>' . htmlspecialchars($bucket, ENT_XML1) . '</Bucket>'
        . '<Key>' . htmlspecialchars($key, ENT_XML1) . '</Key>'
        . '<UploadId>' . $uploadId . '</UploadId></InitiateMultipartUploadResult>';
    $send(200, ['Content-Type' => 'application/xml'], $xml);
}

$uploadId = isset($query['uploadId']) ? (string) $query['uploadId'] : '';
$partNumber = isset($query['partNumber']) ? (int) $query['partNumber'] : 0;

// Multipart：上传分片（PUT ?partNumber&uploadId）
if ($method === 'PUT' && $uploadId !== '' && $partNumber > 0) {
    if ($transientFail('put') || $fail('__fake_fail_put__') || is_file($root . '/__fail_put_all__')) {
        $send(500, ['Content-Type' => 'application/xml'], $errorXml('InternalError', 'injected part failure'));
    }
    $body = $rawBody();
    $mpuKey = preg_replace('/[^A-Za-z0-9_-]/', '', $uploadId);
    file_put_contents($root . '/mpu-' . $mpuKey . '-part-' . $partNumber . '.data', $body);
    $send(200, ['ETag' => '"' . md5($body) . '"'], '');
}

// Multipart：列出分片（GET ?uploadId）
if ($method === 'GET' && $uploadId !== '') {
    $mpuKey = preg_replace('/[^A-Za-z0-9_-]/', '', $uploadId);
    $files = glob($root . '/mpu-' . $mpuKey . '-part-*.data') ?: [];
    $parts = [];
    foreach ($files as $file) {
        if (preg_match('#-part-(\d+)\.data$#', $file, $m) !== 1) {
            continue;
        }
        $n = (int) $m[1];
        $parts[$n] = file_get_contents($file) ?: '';
    }
    ksort($parts);
    $xml = '<?xml version="1.0" encoding="UTF-8"?><ListPartsResult><UploadId>' . htmlspecialchars($uploadId, ENT_XML1) . '</UploadId>';
    foreach ($parts as $n => $data) {
        $xml .= '<Part><PartNumber>' . $n . '</PartNumber><ETag>"' . md5($data) . '"</ETag><Size>' . strlen($data) . '</Size></Part>';
    }
    $xml .= '</ListPartsResult>';
    $send(200, ['Content-Type' => 'application/xml'], $xml);
}

// Multipart：完成（POST ?uploadId）
if ($method === 'POST' && $uploadId !== '') {
    if ($fail('__fake_fail_complete__')) {
        $send(500, ['Content-Type' => 'application/xml'], $errorXml('InternalError', 'injected complete failure'));
    }
    $mpuKey = preg_replace('/[^A-Za-z0-9_-]/', '', $uploadId);
    $body = $rawBody();
    preg_match_all('#<PartNumber>(\d+)</PartNumber>\s*<ETag>([^<]+)</ETag>#', $body, $matches, PREG_SET_ORDER);
    if ($matches === []) {
        $send(400, ['Content-Type' => 'application/xml'], $errorXml('InvalidPart', 'empty part list'));
    }
    $data = '';
    foreach ($matches as $m) {
        $n = (int) $m[1];
        $etag = trim($m[2], '" ');
        $partFile = $root . '/mpu-' . $mpuKey . '-part-' . $n . '.data';
        if (!is_file($partFile)) {
            $send(400, ['Content-Type' => 'application/xml'], $errorXml('InvalidPart', 'missing part ' . $n));
        }
        $partData = (string) file_get_contents($partFile);
        if (md5($partData) !== $etag) {
            $send(400, ['Content-Type' => 'application/xml'], $errorXml('InvalidPart', 'etag mismatch'));
        }
        $data .= $partData;
    }
    if ((($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === '*') && is_file($dataFile)) {
        $send(412, ['Content-Type' => 'application/xml'], $errorXml('PreconditionFailed', 'object exists'));
    }
    file_put_contents($dataFile, $data);
    file_put_contents($metaFile, json_encode([
        'bucket' => $bucket, 'key' => $key, 'size' => strlen($data),
        'sha256' => hash('sha256', $data), 'mtime' => time(),
    ]));
    foreach (glob($root . '/mpu-' . $mpuKey . '*') ?: [] as $f) {
        @unlink($f);
    }
    $xml = '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUploadResult>'
        . '<Bucket>' . htmlspecialchars($bucket, ENT_XML1) . '</Bucket>'
        . '<Key>' . htmlspecialchars($key, ENT_XML1) . '</Key>'
        . '<ETag>"' . md5($data) . '-multi"</ETag></CompleteMultipartUploadResult>';
    $send(200, ['Content-Type' => 'application/xml'], $xml);
}

// Multipart：取消（DELETE ?uploadId）
if ($method === 'DELETE' && $uploadId !== '') {
    $mpuKey = preg_replace('/[^A-Za-z0-9_-]/', '', $uploadId);
    foreach (glob($root . '/mpu-' . $mpuKey . '*') ?: [] as $f) {
        @unlink($f);
    }
    $send(204, [], '');
}

// ListObjectsV2
if ($method === 'GET' && $key === '' && isset($query['list-type'])) {
    $prefix = (string) ($query['prefix'] ?? '');
    $maxKeys = max(1, min(1000, (int) ($query['max-keys'] ?? 1000)));
    $token = (string) ($query['continuation-token'] ?? '');
    $offset = $token === '' ? 0 : max(0, (int) base64_decode($token, true));
    $items = [];
    foreach (glob($root . '/*.meta') ?: [] as $metaPath) {
        $meta = json_decode((string) file_get_contents($metaPath), true);
        if (!is_array($meta) || ($meta['bucket'] ?? '') !== $bucket) {
            continue;
        }
        $objectKey = (string) ($meta['key'] ?? '');
        if ($prefix !== '' && !str_starts_with($objectKey, $prefix)) {
            continue;
        }
        $items[$objectKey] = (int) ($meta['size'] ?? 0);
    }
    ksort($items, SORT_STRING);
    $keys = array_keys($items);
    $slice = array_slice($keys, $offset, $maxKeys);
    $truncated = ($offset + count($slice)) < count($keys);
    $xml = '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
        . '<Name>' . htmlspecialchars($bucket, ENT_XML1) . '</Name>'
        . '<Prefix>' . htmlspecialchars($prefix, ENT_XML1) . '</Prefix>'
        . '<KeyCount>' . count($slice) . '</KeyCount>'
        . '<MaxKeys>' . $maxKeys . '</MaxKeys>'
        . '<IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>';
    if ($truncated) {
        $xml .= '<NextContinuationToken>' . base64_encode((string) ($offset + count($slice))) . '</NextContinuationToken>';
    }
    foreach ($slice as $objectKey) {
        $xml .= '<Contents><Key>' . htmlspecialchars($objectKey, ENT_XML1) . '</Key>'
            . '<Size>' . $items[$objectKey] . '</Size>'
            . '<LastModified>2026-01-01T00:00:00.000Z</LastModified>'
            . '<ETag>"' . $id . '"</ETag><StorageClass>STANDARD</StorageClass></Contents>';
    }
    $xml .= '</ListBucketResult>';
    $send(200, ['Content-Type' => 'application/xml'], $xml);
}

if ($method === 'PUT') {
    if ($transientFail('put') || $fail('__fake_fail_put__') || is_file($root . '/__fail_put_all__')) {
        $send(500, ['Content-Type' => 'application/xml'], $errorXml('InternalError', 'injected put failure'));
    }
    if ((($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === '*') && is_file($dataFile)) {
        $send(412, ['Content-Type' => 'application/xml'], $errorXml('PreconditionFailed', 'object exists'));
    }
    $body = $rawBody();
    if ($fail('__fake_corrupt_put__') || is_file($root . '/__corrupt_put_all__')) {
        if ($body !== '') {
            $body[0] = chr(ord($body[0]) ^ 0x01);
        }
    }
    if (@file_put_contents($dataFile, $body) === false) {
        $send(500, [], 'write failed');
    }
    $meta = [
        'bucket' => $bucket,
        'key' => $key,
        'size' => strlen($body),
        'sha256' => hash('sha256', $body),
        'mtime' => time(),
    ];
    file_put_contents($metaFile, json_encode($meta));
    $send(200, ['ETag' => '"' . hash('md5', $body) . '"'], '');
}

if ($method === 'HEAD') {
    if ($transientFail('head') || $fail('__fake_fail_head__')) {
        $send(500, [], '');
    }
    if (!is_file($dataFile) || !is_file($metaFile)) {
        $send(404, [], '');
    }
    $size = (int) filesize($dataFile);
    $send(200, ['Content-Length' => (string) $size, 'ETag' => '"' . hash_file('md5', $dataFile) . '"', 'Content-Type' => 'application/octet-stream'], '');
}

if ($method === 'GET') {
    if ($transientFail('get') || $fail('__fake_fail_get__')) {
        $send(500, ['Content-Type' => 'application/xml'], $errorXml('InternalError', 'injected get failure'));
    }
    if (!is_file($dataFile) || !is_file($metaFile)) {
        $send(404, ['Content-Type' => 'application/xml'], $errorXml('NoSuchKey', 'not found'));
    }
    $body = (string) file_get_contents($dataFile);
    if (($fail('__fake_corrupt__') || is_file($root . '/__corrupt_all__')) && $body !== '') {
        $body[0] = chr(ord($body[0]) ^ 0x01);
    }
    $send(200, ['Content-Length' => (string) strlen($body), 'Content-Type' => 'application/octet-stream', 'ETag' => '"' . hash('md5', $body) . '"'], $body);
}

if ($method === 'DELETE') {
    if ($transientFail('delete') || $fail('__fake_fail_delete__') || is_file($root . '/__fail_delete_all__')) {
        $send(500, ['Content-Type' => 'application/xml'], $errorXml('InternalError', 'injected delete failure'));
    }
    if ($fail('__fake_delete_lost_once__')) {
        $lostMarker = $root . '/lost-' . $id;
        if (!is_file($lostMarker)) {
            @unlink($dataFile);
            @unlink($metaFile);
            file_put_contents($lostMarker, '1');
            $send(500, ['Content-Type' => 'application/xml'], $errorXml('InternalError', 'delete response lost'));
        }
    }
    if (!is_file($dataFile) && !is_file($metaFile)) {
        $send(404, ['Content-Type' => 'application/xml'], $errorXml('NoSuchKey', 'not found'));
    }
    @unlink($dataFile);
    @unlink($metaFile);
    $send(204, [], '');
}

$send(405, [], 'method not allowed');
