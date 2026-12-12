<?php
declare(strict_types=1);

/**
 * 测试专用 S3 兼容服务器（不做签名校验）。
 *
 * 用途：在 CI / 本地测试中提供可控的对象存储，验证迁移、探针与对账链路，
 * 避免把 Mock 结果冒充真实云厂商验证。生产环境绝不加载本文件。
 *
 * 启动：
 *   FAKE_S3_DATA=/tmp/yxt-fake-s3 php -S 127.0.0.1:8111 tests/Support/fake-s3-router.php
 *
 * 故障注入（仅测试）：Key 中包含以下片段时返回对应故障
 *   __fake_fail_put__ / __fake_fail_get__ / __fake_fail_head__ / __fake_fail_delete__
 *   __fake_corrupt__（GET 返回同长度但内容被篡改的对象）
 */

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$pathOnly = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
$segments = explode('/', trim($pathOnly, '/'));
$bucket = rawurldecode((string) array_shift($segments));
$key = implode('/', array_map('rawurldecode', $segments));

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

$send = static function (int $code, array $headers = [], string $body = ''): void {
    http_response_code($code);
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    if ($body !== '') {
        echo $body;
    }
};

if ($bucket === '' || $bucket === 'favicon.ico') {
    $send(400, [], 'bucket required');
    exit;
}

// ListObjectsV2
if ($method === 'GET' && $key === '' && isset($_GET['list-type'])) {
    $prefix = (string) ($_GET['prefix'] ?? '');
    $maxKeys = max(1, min(1000, (int) ($_GET['max-keys'] ?? 1000)));
    $token = (string) ($_GET['continuation-token'] ?? '');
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
    exit;
}

if ($method === 'PUT') {
    if ($fail('__fake_fail_put__') || is_file($root . '/__fail_put_all__')) {
        $send(500, [], 'injected put failure');
        exit;
    }
    $body = (string) file_get_contents('php://input');
    if ($fail('__fake_corrupt_put__') || is_file($root . '/__corrupt_put_all__')) {
        if ($body !== '') {
            $body[0] = chr(ord($body[0]) ^ 0x01);
        }
    }
    if (@file_put_contents($dataFile, $body) === false) {
        $send(500, [], 'write failed');
        exit;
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
    exit;
}

if ($method === 'HEAD') {
    if ($fail('__fake_fail_head__')) {
        $send(500, [], '');
        exit;
    }
    if (!is_file($dataFile) || !is_file($metaFile)) {
        $send(404, [], '');
        exit;
    }
    $size = (int) filesize($dataFile);
    $send(200, ['Content-Length' => (string) $size, 'ETag' => '"' . hash_file('md5', $dataFile) . '"', 'Content-Type' => 'application/octet-stream'], '');
    exit;
}

if ($method === 'GET') {
    if ($fail('__fake_fail_get__')) {
        $send(500, [], 'injected get failure');
        exit;
    }
    if (!is_file($dataFile) || !is_file($metaFile)) {
        $send(404, [], 'not found');
        exit;
    }
    $body = (string) file_get_contents($dataFile);
    if (($fail('__fake_corrupt__') || is_file($root . '/__corrupt_all__')) && $body !== '') {
        $body[0] = chr(ord($body[0]) ^ 0x01);
    }
    $send(200, ['Content-Length' => (string) strlen($body), 'Content-Type' => 'application/octet-stream', 'ETag' => '"' . hash('md5', $body) . '"'], $body);
    exit;
}

if ($method === 'DELETE') {
    if ($fail('__fake_fail_delete__') || is_file($root . '/__fail_delete_all__')) {
        $send(500, [], 'injected delete failure');
        exit;
    }
    @unlink($dataFile);
    @unlink($metaFile);
    $send(204, [], '');
    exit;
}

$send(405, [], 'method not allowed');
