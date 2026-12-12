<?php
declare(strict_types=1);

namespace App\Release;

/**
 * v2.1.8 后续专项：生产发布前只读预检。
 *
 * 除一个自动清理的隔离临时文件外，不修改任何真实业务数据；无法在 CI 环境真实验证的项
 * 明确返回 NOT_VERIFIED，绝不把未验证项写成 PASS。
 */
final class ProductionPreflight
{
    /** @return array{status:string,detail:string,checks:array<string,array{status:string,detail:string}>} */
    public static function run(array $context): array
    {
        $root = (string) ($context['root'] ?? dirname(__DIR__, 2));
        $expectedSha = (string) ($context['expected_sha'] ?? '');
        $production = (string) ($context['app_env'] ?? (getenv('APP_ENV') ?: '')) === 'production';
        $checks = [];
        $add = static function (string $name, string $status, string $detail) use (&$checks): void {
            $checks[$name] = ['status' => $status, 'detail' => $detail];
        };

        $configExists = is_file($root . '/config/config.php') && is_file($root . '/.env.example');
        $add('configuration', $configExists ? 'PASS' : 'FAIL', '配置模板与示例环境文件' . ($configExists ? '齐全' : '缺失'));

        $db = self::database();
        $add('database', $db['status'], $db['detail']);

        $migration = self::migration($root);
        $add('migration_status', $migration['status'], $migration['detail']);

        $storage = self::storage($root);
        $add('storage', $storage['status'], $storage['detail']);

        $upload = self::uploadProbe($root);
        $add('upload_probe', $upload['status'], $upload['detail']);

        $required = ['pdo_mysql', 'mbstring', 'gd', 'curl', 'zip'];
        $missing = array_values(array_filter($required, static fn(string $ext): bool => !extension_loaded($ext)));
        $phpOk = PHP_VERSION_ID >= 80400 && $missing === [];
        $add('php_runtime', $phpOk ? 'PASS' : 'FAIL', PHP_VERSION . '；缺失扩展：' . ($missing === [] ? '无' : implode(',', $missing)));

        $workerPidFile = (string) ($context['worker_pid_file'] ?? '');
        if ($workerPidFile !== '' && is_file($workerPidFile)) {
            $pid = (int) trim((string) file_get_contents($workerPidFile));
            // 容器内的 /proc 看不到宿主机 PID，posix_kill 也只作用于本 PID 命名空间。
            // 因此：PID 文件必须由“与预检同一 PID 命名空间”的受控启动脚本写入，
            // 只认 /proc 存活事实；看不到就如实 FAIL，绝不把外部 PID 当成存活。
            $alive = $pid > 0 && is_dir('/proc/' . $pid);
            $hint = '';
            if (!$alive && $pid > 0) {
                $hint = '；PID 文件与预检不在同一 PID 命名空间时请改用 deploy/ai-workflow-worker.sh 在容器内启动';
            }
            $add('queue_worker', $alive ? 'PASS' : 'FAIL', 'Worker PID ' . $pid . ($alive ? ' 存活' : ' 不存在' . $hint));
        } else {
            $add('queue_worker', 'NOT_VERIFIED', '未提供受控 Worker PID 文件，无法在本地/CI 验证常驻队列状态');
        }

        if ((bool) ($context['cron_check'] ?? false)) {
            $cronFile = (string) ($context['cron_file'] ?? '');
            if ($cronFile !== '') {
                $cron = is_file($cronFile) ? (string) file_get_contents($cronFile) : '';
                $source = '快照文件 ' . $cronFile;
            } else {
                $cron = (string) shell_exec('crontab -l 2>/dev/null');
                $source = 'crontab -l';
            }
            $hasJobs = str_contains($cron, 'migrate') && str_contains($cron, 'worker');
            $add('cron', $hasJobs ? 'PASS' : 'FAIL', '定时任务包含迁移与 Worker 条目（来源：' . $source . '）');
        } else {
            $add('cron', 'NOT_VERIFIED', '未取得生产服务器 crontab 只读快照');
        }

        $provider = self::provider($context);
        $add('provider', $provider['status'], $provider['detail']);

        $url = (string) config('app.url');
        $httpsOk = str_starts_with($url, 'https://');
        $add('https', $production ? ($httpsOk ? 'PASS' : 'FAIL') : 'NOT_VERIFIED',
            $production ? 'APP_URL=' . ($httpsOk ? 'https 已启用' : '非 HTTPS') : '非生产环境未验证 HTTPS 终止配置');

        $admin = (string) config('app.admin_email');
        $adminOk = filter_var($admin, FILTER_VALIDATE_EMAIL) !== false && !str_contains($admin, 'example.com');
        $add('admin', $production ? ($adminOk ? 'PASS' : 'FAIL') : 'NOT_VERIFIED',
            $production ? '管理员邮箱' . ($adminOk ? '已配置' : '仍为占位符') : '非生产环境未验证管理员账号');

        $backups = glob($root . '/storage/backups/*/manifest.json') ?: [];
        $add('backup', $backups !== [] ? 'PASS' : 'NOT_VERIFIED',
            $backups !== [] ? '存在可恢复备份清单' : '预检环境未提供生产备份清单');

        $logsWritable = is_dir($root . '/storage/logs') && is_writable($root . '/storage/logs');
        $add('logs_alerts', $logsWritable ? 'PASS' : 'FAIL', '日志目录可写');
        if ((bool) ($context['alert_probe'] ?? false)) {
            $add('alert_channel', 'NOT_VERIFIED', '告警通道探针需生产环境受控执行');
        }

        $git = ReleaseIdentity::gitIdentity($root);
        $shaOk = $expectedSha !== '' && $git['git_commit'] !== null
            && strtolower((string) $git['git_commit']) === strtolower($expectedSha);
        $add('version_sha', $shaOk ? 'PASS' : 'FAIL', '部署目标 HEAD ' . ($git['git_commit'] ?? '不可读取') . ' / 期望 ' . $expectedSha);

        $status = 'PASS';
        foreach ($checks as $item) {
            if ($item['status'] === 'FAIL') {
                $status = 'FAIL';
                break;
            }
            if ($item['status'] === 'NOT_VERIFIED') {
                $status = 'NOT_VERIFIED';
            }
        }
        $details = [];
        foreach ($checks as $name => $item) {
            if ($item['status'] !== 'PASS') {
                $details[] = $name . '=' . $item['status'];
            }
        }
        return [
            'status' => $status,
            'detail' => $status === 'PASS' ? '生产预检全部通过' : '预检未完成：' . implode('；', $details),
            'checks' => $checks,
        ];
    }

    /** @return array{status:string,detail:string} */
    private static function provider(array $context): array
    {
        $configured = (string) config('ai.provider') !== '' && (bool) config('ai.enabled');
        if (!$configured) {
            return ['status' => 'FAIL', 'detail' => 'Provider 未启用或配置为空'];
        }
        if (!(bool) ($context['provider_probe'] ?? false)) {
            return ['status' => 'NOT_VERIFIED', 'detail' => '未取得生产 Provider 连通性探针授权'];
        }
        $url = (string) config('ai.base_url');
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return ['status' => 'FAIL', 'detail' => 'Provider base_url 不可解析'];
        }
        $host = (string) $parts['host'];
        $port = (int) ($parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 80));
        try {
            $socket = @fsockopen($host, $port, $errno, $errstr, 3);
            if (!is_resource($socket)) {
                return ['status' => 'FAIL', 'detail' => 'Provider 连通失败：' . mb_substr((string) $errstr, 0, 80)];
            }
            fclose($socket);
            return ['status' => 'PASS', 'detail' => 'Provider 端点 TCP 连通（未发送任何业务请求）'];
        } catch (\Throwable $e) {
            return ['status' => 'FAIL', 'detail' => 'Provider 连通异常：' . mb_substr($e->getMessage(), 0, 80)];
        }
    }

    /** @return array{status:string,detail:string} */
    private static function database(): array
    {
        try {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string) config('db.host'), (int) config('db.port'), (string) config('db.database'));
            $pdo = new \PDO($dsn, (string) config('db.username'), (string) config('db.password'), [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 2,
            ]);
            $pdo->query('SELECT 1');
            return ['status' => 'PASS', 'detail' => '数据库可连接且只读探测成功'];
        } catch (\Throwable $e) {
            return ['status' => 'FAIL', 'detail' => '数据库连接失败：' . mb_substr($e->getMessage(), 0, 120)];
        }
    }

    /** @return array{status:string,detail:string} */
    private static function migration(string $root): array
    {
        $script = $root . '/bin/migrate-v2.php';
        if (!is_file($script)) {
            return ['status' => 'FAIL', 'detail' => '迁移脚本缺失'];
        }
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --status 2>&1';
        $out = (string) shell_exec($cmd);
        $code = 0;
        exec($cmd, $lines, $code);
        unset($lines);
        return $code === 0
            ? ['status' => 'PASS', 'detail' => '迁移状态无 pending/missing']
            : ['status' => 'FAIL', 'detail' => '迁移状态检查失败：' . mb_substr(trim($out), 0, 120)];
    }

    /** @return array{status:string,detail:string} */
    private static function storage(string $root): array
    {
        $dirs = [$root . '/storage', $root . '/storage/uploads', $root . '/storage/logs'];
        foreach ($dirs as $dir) {
            if (!is_dir($dir) || !is_writable($dir)) {
                return ['status' => 'FAIL', 'detail' => '目录不可写：' . $dir];
            }
        }
        $free = disk_free_space($root . '/storage');
        if ($free === false || $free < 100 * 1024 * 1024) {
            return ['status' => 'FAIL', 'detail' => '剩余空间不足 100 MiB'];
        }
        return ['status' => 'PASS', 'detail' => '存储目录可写，剩余空间 ' . (int) ($free / 1024 / 1024) . ' MiB'];
    }

    /** @return array{status:string,detail:string} */
    private static function uploadProbe(string $root): array
    {
        $path = $root . '/storage/uploads/.preflight-' . getmypid() . '-' . bin2hex(random_bytes(5));
        try {
            if (@file_put_contents($path, 'preflight', LOCK_EX) === false || file_get_contents($path) !== 'preflight') {
                return ['status' => 'FAIL', 'detail' => '上传目录读写探测失败'];
            }
            return ['status' => 'PASS', 'detail' => '隔离临时文件写入/读取/清理成功'];
        } finally {
            @unlink($path);
        }
    }
}
