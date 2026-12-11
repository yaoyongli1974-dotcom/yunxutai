#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.8 后续专项：生产发布前只读预检报告。
 *
 * 只在受控生产环境运行；除隔离临时文件外不修改业务数据。非 PASS 一律非 0 退出，
 * 报告通过 EvidenceReport 落盘并回读校验，禁止半截/无身份报告。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Release\EvidenceReport;
use App\Release\ProductionPreflight;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['out::', 'expected-sha::', 'app-env::', 'worker-pid-file::', 'cron-file::', 'cron-check', 'alert-probe', 'provider-probe']);
$out = (string) ($options['out'] ?? '');
if ($out === '') {
    fwrite(STDERR, "缺少 --out\n");
    exit(1);
}
$out = str_starts_with($out, '/') ? $out : BASE_PATH . '/' . $out;
$expectedSha = (string) ($options['expected-sha'] ?? (getenv('GITHUB_SHA') ?: ''));
$headSha = (string) exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse HEAD');
if ($expectedSha !== '' && strtolower($expectedSha) !== strtolower($headSha)) {
    fwrite(STDERR, "期望 SHA 与当前 HEAD 不一致，拒绝预检\n");
    exit(1);
}
$startedAt = microtime(true);
$result = ProductionPreflight::run([
    'root' => BASE_PATH,
    'expected_sha' => $headSha,
    'app_env' => (string) ($options['app-env'] ?? (getenv('APP_ENV') ?: 'production')),
    'worker_pid_file' => (string) ($options['worker-pid-file'] ?? (getenv('PRODUCTION_WORKER_PID_FILE') ?: '')),
    'cron_file' => (string) ($options['cron-file'] ?? (getenv('PRODUCTION_CRON_FILE') ?: '')),
    'cron_check' => array_key_exists('cron-check', $options),
    'alert_probe' => array_key_exists('alert-probe', $options),
    'provider_probe' => array_key_exists('provider-probe', $options),
]);
$status = $result['status'];
$reasons = $status === 'PASS' ? [] : [$result['detail']];
$report = [
    'tool' => 'bin/production-preflight.php',
    'version' => APP_VERSION,
    'git_commit' => $headSha,
    'branch' => (string) exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse --abbrev-ref HEAD'),
    'run_id' => (string) (getenv('GITHUB_RUN_ID') ?: ''),
    'generated_at' => date(DATE_ATOM),
    'test_duration' => round(microtime(true) - $startedAt, 3),
    'status' => $status,
    'failure_reasons' => $reasons,
    'checks' => $result['checks'],
    'no_production_data_written' => true,
];
try {
    EvidenceReport::write($out, $report);
} catch (Throwable $e) {
    fwrite(STDERR, '预检报告写入失败：' . $e->getMessage() . "\n");
    exit(1);
}
printf("生产预检：%s，报告：%s\n", $status, $out);
exit($status === 'PASS' ? 0 : 1);
