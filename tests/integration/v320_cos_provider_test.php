<?php
declare(strict_types=1);

/**
 * v3.2.0 Phase 2（腾讯云 COS 生产化）：配置映射、生产 fail-closed 与 Provider 状态保护。
 *
 * 真实 COS 读写测试不在普通 CI 中执行（需要受控 Secrets 与独立测试桶）；
 * 未配置凭据时真实 COS 测试必须保持 NOT_RUN，本文件只验证无需真实密钥的本地配置与安全行为。
 */

if (!function_exists('v320cosRunPhp')) {
    /**
     * 在干净的环境变量覆盖下运行一段 PHP 代码，用于验证配置加载（.env 不会覆盖显式环境变量）。
     *
     * @param array<string,string> $overrides
     * @return array{code:int,out:string,err:string}
     */
    function v320cosRunPhp(string $code, array $overrides): array
    {
        $baseEnv = getenv() ?: [];
        foreach (array_keys($baseEnv) as $key) {
            if (str_starts_with($key, 'COS_') || str_starts_with($key, 'S3_')) {
                $baseEnv[$key] = '';
            }
        }
        $baseEnv['COS_ENABLED'] = '';
        $baseEnv['STORAGE_DRIVER'] = '';
        $baseEnv = array_merge($baseEnv, $overrides);
        $cmd = [PHP_BINARY, '-r', $code];
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $proc = proc_open($cmd, $descriptors, $pipes, BASE_PATH, $baseEnv);
        if (!is_resource($proc)) {
            throw new RuntimeException('无法启动配置检查子进程');
        }
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        return ['code' => $exit, 'out' => trim($out), 'err' => trim($err)];
    }
}

test('v3.2 Phase 2 COS：COS_* 环境变量映射、超时/重试配置与 driver 归一', function (): void {
    $code = 'define("BASE_PATH", getcwd()); require BASE_PATH . "/app/bootstrap.php";'
        . ' echo json_encode(["driver" => config("storage.driver"), "s3" => config("storage.s3")], JSON_UNESCAPED_UNICODE);';
    $result = v320cosRunPhp($code, [
        'APP_ENV' => 'testing',
        'APP_DEBUG' => 'true',
        'COS_ENABLED' => 'true',
        'STORAGE_DRIVER' => 'cos',
        'COS_BUCKET' => 'yunxutai-test-1250000000',
        'COS_REGION' => 'ap-guangzhou',
        'COS_ENDPOINT' => 'https://cos.ap-guangzhou.myqcloud.com',
        'COS_ACCESS_KEY' => 'test-ak',
        'COS_SECRET_KEY' => 'test-sk',
        'COS_PREFIX' => 'media',
        'COS_CONNECT_TIMEOUT' => '5',
        'COS_READ_TIMEOUT' => '45',
        'COS_RETRY_LIMIT' => '3',
    ]);
    check($result['code'] === 0, '配置子进程应成功退出：' . $result['err']);
    $data = json_decode($result['out'], true);
    check(is_array($data), '配置输出应为 JSON：' . $result['out']);
    check(($data['driver'] ?? '') === 's3', 'STORAGE_DRIVER=cos 应归一为 s3，实际 ' . var_export($data['driver'] ?? null, true));
    $s3 = (array) ($data['s3'] ?? []);
    check(($s3['endpoint'] ?? '') === 'https://cos.ap-guangzhou.myqcloud.com', 'COS_ENDPOINT 未映射');
    check(($s3['bucket'] ?? '') === 'yunxutai-test-1250000000', 'COS_BUCKET 未映射');
    check(($s3['region'] ?? '') === 'ap-guangzhou', 'COS_REGION 未映射');
    check(($s3['access_key'] ?? '') === 'test-ak' && ($s3['secret_key'] ?? '') === 'test-sk', 'COS 凭据未从环境读取');
    check((int) ($s3['connect_timeout'] ?? 0) === 5, 'COS_CONNECT_TIMEOUT 未生效');
    check((int) ($s3['read_timeout'] ?? 0) === 45, 'COS_READ_TIMEOUT 未生效');
    check((int) ($s3['retry_limit'] ?? 0) === 3, 'COS_RETRY_LIMIT 未生效');
    check((int) ($s3['upload_timeout'] ?? 0) === 45, '未显式配置时上传超时应默认跟随 COS_READ_TIMEOUT');
});

test('v3.2 Phase 2 COS：COS_ENABLED=true 且未显式设置 STORAGE_DRIVER 时启用 s3 驱动', function (): void {
    $code = 'define("BASE_PATH", getcwd()); require BASE_PATH . "/app/bootstrap.php"; echo config("storage.driver");';
    $result = v320cosRunPhp($code, [
        'APP_ENV' => 'testing',
        'APP_DEBUG' => 'true',
        'COS_ENABLED' => 'true',
        'COS_BUCKET' => 'b-125',
        'COS_ENDPOINT' => 'https://cos.ap-guangzhou.myqcloud.com',
        'COS_ACCESS_KEY' => 'ak',
        'COS_SECRET_KEY' => 'sk',
    ]);
    check($result['code'] === 0, '配置子进程应成功退出：' . $result['err']);
    check($result['out'] === 's3', 'COS_ENABLED=true 应启用 s3 驱动，实际 ' . $result['out']);
});

test('v3.2 Phase 2 COS：生产环境启用对象存储但配置缺失必须 fail-closed，不得静默回退本地', function (): void {
    $code = 'define("BASE_PATH", getcwd()); require BASE_PATH . "/app/bootstrap.php";'
        . ' try { \App\Core\ObjectStorage::isEnabled(); echo "NO_THROW"; }'
        . ' catch (Throwable $e) { echo $e->getMessage(); }';
    $result = v320cosRunPhp($code, [
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_KEY' => str_repeat('a', 64),
        'APP_URL' => 'https://example.test',
        'PAYMENT_DRIVER' => 'wechat',
        'DB_DATABASE' => 'jidian_test',
        'STORAGE_DRIVER' => 's3',
        'COS_ENABLED' => 'false',
        'COS_ENDPOINT' => 'https://cos.ap-guangzhou.myqcloud.com',
        'COS_BUCKET' => '',
        'COS_ACCESS_KEY' => '',
        'COS_SECRET_KEY' => '',
    ]);
    check($result['code'] === 0, '子进程应捕获异常正常退出：' . $result['err']);
    check($result['out'] !== 'NO_THROW', '生产环境配置不完整时不得返回未启用并回退本地存储');
    check_contains($result['out'], 'E_STORAGE_CONFIG_INCOMPLETE', '应抛出明确的配置不完整错误：' . $result['out']);
});

test('v3.2 Phase 2 COS：未取得当前真实 COS 回归前 Provider 状态保持未验证', function (): void {
    $providers = \App\Services\StorageBackendService::providers();
    check(isset($providers['cos']), '应保留 cos Provider 定义');
    check($providers['cos']['real_provider_verified'] === false, '未执行当前真实 COS 回归前不得标记 real_provider_verified');
    check($providers['cos']['production_approved'] === false, '未执行当前真实 COS 回归前不得标记 production_approved');
    check(!in_array('cos', \App\Services\StorageBackendService::verifiedProviders(), true), 'verifiedProviders 不得包含未验证的 cos');
    check(\App\Services\StorageBackendService::isProductionApproved('cos') === false, 'COS 未验证前不得被判定为 production approved');
});
