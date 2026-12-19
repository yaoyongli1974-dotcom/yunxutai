<?php
declare(strict_types=1);

/**
 * 云叙台 v3.2.0 Phase 2 · 腾讯云 COS 真实 Provider 测试脚本（受控执行）
 *
 * 仅在明确配置独立测试桶凭证并确认后运行；未配置凭证时输出 status=NOT_RUN，退出码 0，
 * 绝不伪装为 PASS。只操作独立前缀（默认 __cos_drill__/）下的探针对象，不触碰业务文件。
 *
 * 用法：
 *   COS_BUCKET=... COS_REGION=ap-guangzhou COS_ENDPOINT=https://cos.ap-guangzhou.myqcloud.com \
 *   COS_ACCESS_KEY=*** COS_SECRET_KEY=*** COS_CONFIRM=YES \
 *   php docs/releases/v3.2.0/tools/cos_real_provider_test.php
 *
 * 退出码：0=全部通过或 NOT_RUN；1=存在失败步骤或配置/确认不完整。
 */

define('BASE_PATH', dirname(__DIR__, 4));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\ObjectStorage;

$out = [
    'tool' => 'docs/releases/v3.2.0/tools/cos_real_provider_test.php',
    'started_at' => date(DATE_ATOM),
    'provider' => 'cos',
    'status' => 'NOT_RUN',
    'steps' => [],
    'ok' => false,
];
$finish = static function (int $code, string $status) use (&$out): never {
    $out['status'] = $status;
    $out['ok'] = $code === 0 && $status === 'PASS';
    $out['finished_at'] = date(DATE_ATOM);
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
    exit($code);
};
$step = static function (string $name, string $status, string $detail = '') use (&$out): void {
    $out['steps'][] = ['step' => $name, 'status' => $status, 'detail' => $detail];
};

$bucket = trim((string) (getenv('COS_BUCKET') ?: ''));
$region = trim((string) (getenv('COS_REGION') ?: ''));
$endpoint = trim((string) (getenv('COS_ENDPOINT') ?: ''));
$accessKey = (string) (getenv('COS_ACCESS_KEY') ?: '');
$secretKey = (string) (getenv('COS_SECRET_KEY') ?: '');
$prefix = trim((string) (getenv('COS_DRILL_PREFIX') ?: '__cos_drill__'), '/');
$confirm = (string) (getenv('COS_CONFIRM') ?: '');
$largeBytes = max(1024, min(64 * 1024 * 1024, (int) (getenv('COS_DRILL_LARGE_BYTES') ?: 1048576)));

if ($bucket === '' || $region === '' || $endpoint === '' || $accessKey === '' || $secretKey === '') {
    $step('precheck', 'NOT_RUN', '未配置 COS_BUCKET/COS_REGION/COS_ENDPOINT/COS_ACCESS_KEY/COS_SECRET_KEY；不得记为 PASS');
    $finish(0, 'NOT_RUN');
}
if ($confirm !== 'YES') {
    $step('precheck', 'FAIL', '需要 COS_CONFIRM=YES 确认操作独立测试桶（仅限测试前缀 ' . $prefix . '/）');
    $finish(1, 'FAIL');
}
if (!str_contains(strtolower((string) (parse_url($endpoint, PHP_URL_HOST) ?: '')), 'myqcloud.com')) {
    $step('precheck', 'FAIL', 'Endpoint 必须为腾讯云 COS 域名（*.myqcloud.com），拒绝把 Fake S3 或其他端点当真实 COS');
    $finish(1, 'FAIL');
}
if (stripos($endpoint, '://') !== 0 || !str_starts_with(strtolower($endpoint), 'https://')) {
    $step('precheck', 'FAIL', '真实 COS 测试必须使用 HTTPS Endpoint');
    $finish(1, 'FAIL');
}
$step('precheck', 'PASS', 'provider=cos region=' . $region . ' prefix=' . $prefix . '/ (凭据已配置，未输出)');

$backend = [
    'provider' => 'cos',
    'endpoint' => rtrim($endpoint, '/'),
    'bucket' => $bucket,
    'region' => $region,
    'prefix' => $prefix,
    'addressing_style' => 'virtual',
    'access_key' => $accessKey,
    'secret_key' => $secretKey,
];

$runId = bin2hex(random_bytes(8));
$smallKey = $prefix . '/small-' . $runId . '.bin';
$largeKey = $prefix . '/large-' . $runId . '.bin';
$missingKey = $prefix . '/missing-' . $runId . '.bin';
$uploads = [];
$cleanup = static function () use (&$uploads, $backend): void {
    foreach ($uploads as $key => $_) {
        // 仅清理本脚本创建且位于受控前缀内的对象。
        try {
            ObjectStorage::deleteObjectResult($key, $backend);
        } catch (Throwable) {
        }
    }
};
$fail = static function (string $name, string $detail) use ($step, $cleanup, $finish): never {
    $step($name, 'FAIL', $detail);
    $cleanup();
    $finish(1, 'FAIL');
};

try {
    // 1) 小文件上传 -> HEAD -> 下载 SHA-256 校验
    $smallData = random_bytes(4096);
    $smallSha = hash('sha256', $smallData);
    $smallTmp = tempnam(sys_get_temp_dir(), 'cos-small');
    if ($smallTmp === false) {
        $fail('tmp', '无法创建临时文件');
    }
    file_put_contents($smallTmp, $smallData);
    try {
        ObjectStorage::putObject($smallKey, $smallTmp, 'application/octet-stream', $backend);
        $uploads[$smallKey] = true;
        $step('put_small', 'PASS', 'bytes=' . strlen($smallData));
    } catch (Throwable $e) {
        @unlink($smallTmp);
        $fail('put_small', get_class($e) . ': ' . $e->getMessage());
    }
    @unlink($smallTmp);

    $head = ObjectStorage::headObject($smallKey, $backend);
    if (($head['status'] ?? '') !== 'exists' || (int) ($head['size'] ?? -1) !== strlen($smallData)) {
        $fail('head_small', 'status=' . ($head['status'] ?? '?') . ' size=' . ($head['size'] ?? '?'));
    }
    $step('head_small', 'PASS', 'size=' . $head['size']);

    $get = ObjectStorage::getObjectResult($smallKey, $backend);
    if (($get['status'] ?? '') !== 'verified' || (int) ($get['size'] ?? -1) !== strlen($smallData)
        || !is_string($get['sha256'] ?? null) || !hash_equals($smallSha, (string) $get['sha256'])) {
        $fail('get_small_sha256', 'status=' . ($get['status'] ?? '?'));
    }
    $step('get_small_sha256', 'PASS', 'sha256_match=yes');

    // 2) 重复上传同一内容（幂等）与覆盖写行为观测
    $smallTmp2 = tempnam(sys_get_temp_dir(), 'cos-small2');
    if ($smallTmp2 === false) {
        $fail('tmp2', '无法创建临时文件');
    }
    file_put_contents($smallTmp2, $smallData);
    try {
        ObjectStorage::putObject($smallKey, $smallTmp2, 'application/octet-stream', $backend);
    } finally {
        @unlink($smallTmp2);
    }
    $get2 = ObjectStorage::getObjectResult($smallKey, $backend);
    if (($get2['status'] ?? '') !== 'verified' || !hash_equals($smallSha, (string) ($get2['sha256'] ?? ''))) {
        $fail('put_duplicate_idempotent', '重复上传同一内容后读回不一致');
    }
    $step('put_duplicate_idempotent', 'PASS', 'same_content_verified');

    // 3) 较大文件上传（单次 PUT）与 SHA-256 校验
    $largeData = random_bytes($largeBytes);
    $largeSha = hash('sha256', $largeData);
    $largeTmp = tempnam(sys_get_temp_dir(), 'cos-large');
    if ($largeTmp === false) {
        $fail('tmp_large', '无法创建临时文件');
    }
    file_put_contents($largeTmp, $largeData);
    unset($largeData);
    try {
        ObjectStorage::putObject($largeKey, $largeTmp, 'application/octet-stream', $backend);
        $uploads[$largeKey] = true;
        $step('put_large', 'PASS', 'bytes=' . $largeBytes);
    } catch (Throwable $e) {
        $fail('put_large', get_class($e) . ': ' . $e->getMessage());
    } finally {
        @unlink($largeTmp);
    }
    $verifyLarge = ObjectStorage::verifyObject($largeKey, $backend);
    if (($verifyLarge['status'] ?? '') !== 'verified' || !hash_equals($largeSha, (string) ($verifyLarge['sha256'] ?? ''))) {
        $fail('verify_large_sha256', 'status=' . ($verifyLarge['status'] ?? '?'));
    }
    $step('verify_large_sha256', 'PASS', 'bytes=' . $verifyLarge['size']);

    // 4) 对象不存在行为
    $headMissing = ObjectStorage::headObject($missingKey, $backend);
    if (($headMissing['status'] ?? '') !== 'missing') {
        $fail('head_missing', '应返回 missing，实际 ' . ($headMissing['status'] ?? '?'));
    }
    $getMissing = ObjectStorage::getObjectResult($missingKey, $backend);
    if (($getMissing['status'] ?? '') !== 'missing') {
        $fail('get_missing', '应返回 missing，实际 ' . ($getMissing['status'] ?? '?'));
    }
    $step('missing_object', 'PASS', 'head=missing get=missing');

    // 5) 临时签名 URL 生成与过期校验（离线签名 + 真实访问）
    $url = ObjectStorage::presignedGetUrl($smallKey, 60, null, null, $backend);
    if (!str_contains($url, 'X-Amz-Signature=')) {
        $fail('presigned_url_generate', '预签名 URL 缺少 X-Amz-Signature');
    }
    $step('presigned_url_generate', 'PASS', 'offline_generated');
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($body === false || $code !== 200 || !hash_equals($smallSha, hash('sha256', (string) $body))) {
            $fail('presigned_url_fetch', 'HTTP ' . $code . ' 或内容不一致');
        }
        $expired = ObjectStorage::presignedGetUrl($smallKey, 30, null, time() - 3600, $backend);
        $ch = curl_init($expired);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
        curl_exec($ch);
        $expiredCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($expiredCode !== 403) {
            $fail('presigned_url_expired', '过期预签名应返回 403，实际 HTTP ' . $expiredCode);
        }
        $step('presigned_url_fetch_and_expire', 'PASS', 'valid=200 expired=403');
    }

    // 6) 错误凭证必须被拒绝（不写入/不泄露数据）
    $bad = $backend;
    $bad['secret_key'] = 'invalid-secret-key-for-negative-test';
    $badHead = ObjectStorage::headObject($smallKey, $bad);
    if (($badHead['status'] ?? '') !== 'failed' || !in_array((int) ($badHead['http_code'] ?? 0), [401, 403], true)) {
        $fail('invalid_credentials_rejected', '错误密钥访问应返回 failed 401/403，实际 ' . json_encode($badHead));
    }
    $step('invalid_credentials_rejected', 'PASS', 'http_code=' . (int) $badHead['http_code']);

    // 7) 删除与删除确认（仅删除本脚本创建的探针对象）
    foreach ([$smallKey, $largeKey] as $key) {
        $deleted = ObjectStorage::deleteObjectResult($key, $backend);
        if (!in_array($deleted['status'] ?? '', ['deleted', 'not_found'], true)) {
            $fail('delete_object', 'key 清理失败 status=' . ($deleted['status'] ?? '?'));
        }
        unset($uploads[$key]);
        $after = ObjectStorage::headObject($key, $backend);
        if (($after['status'] ?? '') !== 'missing') {
            $fail('delete_confirm', '删除后 HEAD 应为 missing，实际 ' . ($after['status'] ?? '?'));
        }
    }
    $step('delete_and_confirm', 'PASS', 'two probe objects removed');

    // 8) 能力边界记录（未实现/未覆盖项不冒充通过）
    $step('overwrite_protection', 'NOT_VERIFIED', '当前驱动为确定性对象键覆盖写；未实现 If-None-Match 条件写入');
    $step('multipart_upload', 'NOT_VERIFIED', '当前驱动为单次 PUT；未实现分片上传/断点续传');
    $step('network_timeout_retry', 'NOT_VERIFIED', '已实现 COS_CONNECT_TIMEOUT/COS_READ_TIMEOUT 与 PUT 可重试状态重试；真实网络故障未在本脚本注入');

    $finish(0, 'PASS');
} catch (Throwable $e) {
    $cleanup();
    $step('exception', 'FAIL', get_class($e) . ': ' . $e->getMessage());
    $finish(1, 'FAIL');
}
