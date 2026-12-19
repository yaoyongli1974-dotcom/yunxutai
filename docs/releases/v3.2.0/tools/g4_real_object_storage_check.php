<?php
declare(strict_types=1);

/**
 * 云叙台 v3.2.0 · G4 真实云对象存储只读/探针校验脚本（模板，需真实测试桶与凭据）
 *
 * 仅对独立测试桶中的独立探针前缀（默认 __g4_drill__/）执行：
 *   PUT → HEAD → GET(sha256) → verifyObject → 预签名 URL 生成（离线）→ DELETE → 确认不存在。
 * 不删除/覆盖任何非探针对象；不输出密钥。
 *
 * 用法（凭证只经环境变量注入，禁止写入仓库/报告）：
 *   G4_PROVIDER=s3 G4_ENDPOINT=https://s3.example.com G4_BUCKET=yxt-test \
 *   G4_REGION=ap-east-1 G4_ACCESS_KEY=*** G4_SECRET_KEY=*** \
 *   G4_PREFIX=__g4_drill__/ G4_CONFIRM=YES \
 *   php docs/releases/v3.2.0/tools/g4_real_object_storage_check.php
 *
 * 退出码：0=全部步骤通过；1=存在失败步骤或缺少前置。
 */

define('BASE_PATH', dirname(__DIR__, 4));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\ObjectStorage;

$provider = strtolower(trim((string) (getenv('G4_PROVIDER') ?: 's3')));
$confirm = (string) (getenv('G4_CONFIRM') ?: '');
$prefix = trim((string) (getenv('G4_PREFIX') ?: '__g4_drill__/'), '/');
$endpoint = trim((string) (getenv('G4_ENDPOINT') ?: ''));
$bucket = trim((string) (getenv('G4_BUCKET') ?: ''));
$region = trim((string) (getenv('G4_REGION') ?: 'us-east-1'));
$accessKey = (string) (getenv('G4_ACCESS_KEY') ?: '');
$secretKey = (string) (getenv('G4_SECRET_KEY') ?: '');

$out = ['started_at' => date(DATE_ATOM), 'steps' => [], 'ok' => false];
$step = static function (string $name, string $status, string $detail = '') use (&$out): void {
    $out['steps'][] = ['step' => $name, 'status' => $status, 'detail' => $detail];
};
$finish = static function (int $code) use (&$out): never {
    $out['finished_at'] = date(DATE_ATOM);
    $out['ok'] = $code === 0;
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
    exit($code);
};

if ($provider === 'oss') {
    $step('precheck', 'FAIL', '阿里云 OSS4 签名未实现（E_PROVIDER_SIGNER_UNSUPPORTED），本次拒绝执行');
    $finish(1);
}
if ($confirm !== 'YES') {
    $step('precheck', 'FAIL', '需要 G4_CONFIRM=YES 确认操作独立测试桶');
    $finish(1);
}
if ($endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
    $step('precheck', 'FAIL', '缺少 G4_ENDPOINT/G4_BUCKET/G4_ACCESS_KEY/G4_SECRET_KEY');
    $finish(1);
}
if ($prefix === '') {
    $step('precheck', 'FAIL', 'G4_PREFIX 必须非空，避免误操作桶根目录');
    $finish(1);
}
$step('precheck', 'PASS', 'provider=' . $provider . ' bucket=' . $bucket . ' prefix=' . $prefix . '/');

$backend = [
    'provider' => $provider,
    'endpoint' => $endpoint,
    'bucket' => $bucket,
    'region' => $region,
    'prefix' => $prefix,
    'addressing_style' => (string) (getenv('G4_ADDRESSING_STYLE') ?: 'auto'),
    'access_key' => $accessKey,
    'secret_key' => $secretKey,
];

$key = '__g4_drill__/probe-' . bin2hex(random_bytes(8)) . '.bin';
$tmp = tempnam(sys_get_temp_dir(), 'g4probe');
if ($tmp === false) {
    $step('tmp', 'FAIL', '无法创建临时文件');
    $finish(1);
}
$payload = random_bytes(4096);
$sha = hash('sha256', $payload);
file_put_contents($tmp, $payload);
$failed = false;

try {
    // PUT
    try {
        ObjectStorage::putObject($key, $tmp, 'application/octet-stream', $backend);
        $step('put', 'PASS', 'bytes=' . strlen($payload));
    } catch (Throwable $e) {
        $step('put', 'FAIL', get_class($e) . ': ' . $e->getMessage());
        $failed = true;
    }

    if (!$failed) {
        $head = ObjectStorage::headObject($key, $backend);
        $headOk = ($head['status'] ?? '') === 'exists' && (int) ($head['size'] ?? -1) === strlen($payload);
        $step('head', $headOk ? 'PASS' : 'FAIL', 'status=' . ($head['status'] ?? '?') . ' size=' . ($head['size'] ?? '?'));

        $get = ObjectStorage::getObjectResult($key, $backend);
        $getOk = ($get['status'] ?? '') === 'verified'
            && (int) ($get['size'] ?? -1) === strlen($payload)
            && is_string($get['sha256'] ?? null) && hash_equals($sha, (string) $get['sha256']);
        $step('get_sha256', $getOk ? 'PASS' : 'FAIL', 'status=' . ($get['status'] ?? '?') . ' sha_match=' . ($getOk ? 'yes' : 'no'));

        $verify = ObjectStorage::verifyObject($key, $backend);
        $step('verifyObject', ($verify['status'] ?? '') === 'verified' ? 'PASS' : 'FAIL', 'status=' . ($verify['status'] ?? '?'));

        $url = ObjectStorage::presignedGetUrl($key, 60, null, null, $backend);
        $step('presigned_url', str_contains($url, 'X-Amz-Signature=') ? 'PASS' : 'FAIL', 'generated_offline_only');

        $deleted = ObjectStorage::deleteObjectResult($key, $backend);
        $step('delete_probe', in_array($deleted['status'] ?? '', ['deleted', 'not_found'], true) ? 'PASS' : 'FAIL', 'status=' . ($deleted['status'] ?? '?'));
        $after = ObjectStorage::headObject($key, $backend);
        $step('confirm_deleted', ($after['status'] ?? '') === 'missing' ? 'PASS' : 'FAIL', 'status=' . ($after['status'] ?? '?'));
        foreach ($out['steps'] as $s) {
            if ($s['status'] === 'FAIL') {
                $failed = true;
            }
        }
    }
} catch (Throwable $e) {
    $step('unexpected', 'FAIL', get_class($e) . ': ' . $e->getMessage());
    $failed = true;
}
@unlink($tmp);
$finish($failed ? 1 : 0);
