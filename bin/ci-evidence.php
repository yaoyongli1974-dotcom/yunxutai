#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 H：CI 矩阵真实执行证据采集。
 * 只记录本次 GitHub Actions 环境变量与已生成日志中的实测值；不读取历史报告冒充本次结果。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['job:', 'php:', 'database:', 'out:', 'test-log::', 'run-id::', 'attempt::', 'sha::', 'ref::']);
$job = (string) ($options['job'] ?? 'tests');
$phpArg = (string) ($options['php'] ?? '');
$databaseImage = (string) ($options['database'] ?? '');
$out = (string) ($options['out'] ?? '');
$testLog = (string) ($options['test-log'] ?? 'storage/logs/test-output.log');

$runId = (string) ($options['run-id'] ?? (getenv('GITHUB_RUN_ID') ?: ''));
$attempt = (string) ($options['attempt'] ?? (getenv('GITHUB_RUN_ATTEMPT') ?: ''));
$sha = (string) ($options['sha'] ?? (getenv('GITHUB_SHA') ?: ''));
$ref = (string) ($options['ref'] ?? (getenv('GITHUB_REF') ?: ''));

if ($out === '') {
    fwrite(STDERR, "必须提供 --out\n");
    exit(1);
}

$passed = null;
$failed = null;
$resultLine = null;
$path = str_starts_with($testLog, '/') ? $testLog : BASE_PATH . '/' . $testLog;
if (is_file($path)) {
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach (array_reverse($lines) as $line) {
        if (preg_match('/通过：(\d+)[，,]\s*失败：(\d+)/u', $line, $match) === 1) {
            $passed = (int) $match[1];
            $failed = (int) $match[2];
            $resultLine = trim($line);
            break;
        }
    }
}

$serverVersion = null;
try {
    $serverVersion = (string) Db::value('SELECT VERSION()');
} catch (Throwable $e) {
    $serverVersion = null;
}

$evidence = [
    'tool' => 'bin/ci-evidence.php',
    'captured_at' => date(DATE_ATOM),
    'github' => [
        'run_id' => $runId,
        'run_attempt' => $attempt,
        'sha' => $sha,
        'ref' => $ref,
    ],
    'matrix' => ['job' => $job, 'php' => $phpArg, 'database_image' => $databaseImage],
    'runtime' => [
        'php_version' => PHP_VERSION,
        'database_server_version' => $serverVersion,
        'app_version' => APP_VERSION,
    ],
    'integration' => [
        'passed' => $passed,
        'failed' => $failed,
        'result_line' => $resultLine,
        'source_log' => $testLog,
    ],
    'commands' => [
        'bash bin/secret-scan.sh',
        "find app bin database tests config public -name '*.php' -print0 | xargs -0 -n1 php -l",
        "find miniprogram -name '*.js' -print0 | xargs -0 -n1 node --check",
        'composer install --no-interaction --prefer-dist --no-progress && vendor/bin/phpstan analyse --no-progress',
        'bash bin/test.sh',
        'php bin/migrate-v2.php --status',
        'php bin/migrate-v2.php && php bin/migrate-v2.php --status',
        'php -d upload_max_filesize=20M -d post_max_size=25M bin/doctor.php',
    ],
    'exit_code_policy' => '所有命令均由 GitHub Actions step 直接执行；非 0 退出会阻断 job，本证据只在全部前置 step 成功后生成。',
    'skipped_marked_as_pass' => false,
];

$dir = dirname($out);
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "无法创建证据目录：{$dir}\n");
    exit(1);
}
if (file_put_contents($out, (string) json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
    fwrite(STDERR, "写入证据失败\n");
    exit(1);
}
printf("证据已写入：%s（通过 %s / 失败 %s）\n", $out, var_export($passed, true), var_export($failed, true));
exit(0);
