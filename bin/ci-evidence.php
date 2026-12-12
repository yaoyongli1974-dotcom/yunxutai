#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.7 加固：CI 矩阵真实执行证据采集。
 * 只记录本次 GitHub Actions 环境变量、真实 git HEAD 与已生成日志中的实测值；
 * 不读取历史报告冒充本次结果，也不把 skipped 记为 PASS。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Release\EvidenceReport;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', [
    'job:', 'php:', 'database:', 'out:', 'test-log::',
    'run-id::', 'attempt::', 'sha::', 'ref::',
    'repository:', 'workflow:', 'job-id:',
    'doctor-exit:', 'migration-exit:', 'skipped:',
    'evidence-name:', 'schema-version:', 'self-test:',
]);

/** @return string */
function envValue(string $name): string
{
    $value = getenv($name);
    return $value === false ? '' : (string) $value;
}

/** @return int|null 非数字或缺失一律视为未知（不会被当作 0/PASS） */
function parseNonNegativeInt($raw): ?int
{
    if (!is_string($raw) || preg_match('/^\d+$/', trim($raw)) !== 1) {
        return null;
    }
    return (int) trim($raw);
}

/** @return array{0:string,1:string} [HEAD commit, 'git'|'env'] */
function detectGitCommit(string $repo): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $pipes = [];
    $process = @proc_open(['git', '-C', $repo, 'rev-parse', 'HEAD'], $descriptors, $pipes);
    if (!is_resource($process)) {
        return ['', 'env'];
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]); // 排空 stderr，避免管道阻塞
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    $commit = trim($stdout);
    if ($code === 0 && preg_match('/^[0-9a-f]{40}$/i', $commit) === 1) {
        return [$commit, 'git'];
    }
    return ['', 'env'];
}

$job = (string) ($options['job'] ?? 'tests');
$phpArg = (string) ($options['php'] ?? '');
$databaseImage = (string) ($options['database'] ?? '');
$out = (string) ($options['out'] ?? '');
$testLog = (string) ($options['test-log'] ?? 'storage/logs/test-output.log');

$scriptStartedAt = microtime(true);
// v2.1.8：真实证据只能来自 GitHub Actions Runner；命令行身份参数仅在 --self-test 下生效。
$selfTest = (string) ($options['self-test'] ?? '') === '1';
$inGitHubActions = envValue('GITHUB_ACTIONS') === 'true';
if (!$selfTest && !$inGitHubActions) {
    fwrite(STDERR, "拒绝在非 GitHub Actions Runner 生成发布证据（禁止本地夹具/历史报告冒充云端证据）\n");
    exit(1);
}
$pick = static function (string $envName, string $optionName) use ($options, $selfTest): string {
    return $selfTest ? (string) ($options[$optionName] ?? '') : envValue($envName);
};
$repository = $pick('GITHUB_REPOSITORY', 'repository');
$workflow = $pick('GITHUB_WORKFLOW', 'workflow');
$jobId = $pick('GITHUB_JOB', 'job-id');
$runId = $pick('GITHUB_RUN_ID', 'run-id');
$attempt = $pick('GITHUB_RUN_ATTEMPT', 'attempt');
$envSha = envValue('GITHUB_SHA');
$sha = $selfTest ? (string) ($options['sha'] ?? '') : $envSha;
$ref = $pick('GITHUB_REF', 'ref');
$branch = preg_replace('#^refs/heads/#', '', $ref) ?? $ref;

$doctorExit = parseNonNegativeInt($options['doctor-exit'] ?? null);
$migrationExit = parseNonNegativeInt($options['migration-exit'] ?? null);
$evidenceName = (string) ($options['evidence-name'] ?? '');
$schemaVersion = parseNonNegativeInt($options['schema-version'] ?? null) ?? 1;
$allowedEvidenceNames = ['php84-mysql84', 'php85-mysql84', 'php84-mariadb11', 'php85-mariadb11'];

if ($out === '') {
    fwrite(STDERR, "必须提供 --out\n");
    exit(1);
}

// git_commit 必须来自真实仓库 HEAD；CI 中必须与 GITHUB_SHA 完全一致。
[$gitCommit, $gitCommitSource] = detectGitCommit(BASE_PATH);
if (!$selfTest && $gitCommit === '') {
    fwrite(STDERR, "无法读取真实 checkout HEAD SHA\n");
    exit(1);
}
if (!$selfTest && strtolower($gitCommit) !== strtolower($envSha)) {
    fwrite(STDERR, "checkout HEAD 与 GITHUB_SHA 不一致：{$gitCommit} / {$envSha}\n");
    exit(1);
}
if ($gitCommit === '' && $envSha !== '') {
    $gitCommit = strtolower($envSha);
    $gitCommitSource = 'env';
}

$passed = null;
$failed = null;
$skipped = null;
$resultLine = null;
$logContent = '';
$path = str_starts_with($testLog, '/') ? $testLog : BASE_PATH . '/' . $testLog;
if (is_file($path)) {
    $raw = @file_get_contents($path);
    $logContent = is_string($raw) ? $raw : '';
}
$lines = $logContent !== '' ? (preg_split('/\R/u', $logContent) ?: []) : [];
foreach (array_reverse($lines) as $line) {
    if (preg_match('/通过：(\d+)[，,]\s*失败：(\d+)/u', $line, $match) === 1) {
        $passed = (int) $match[1];
        $failed = (int) $match[2];
        $resultLine = trim($line);
        break;
    }
}
foreach (array_reverse($lines) as $line) {
    if (preg_match('/跳过：(\d+)/u', $line, $match) === 1) {
        $skipped = (int) $match[1];
        break;
    }
}
if ($skipped === null) {
    $skipped = parseNonNegativeInt($options['skipped'] ?? null) ?? 0;
}

// 必须出现的测试日志章节标记；缺失不视为通过。
$requiredMarkers = [
    '云叙台 · 集成测试', '[v2.1.6 专项测试]', '[v2.1.7 专项测试]', '[v2.1.8 专项测试]',
    '[v2.1.8 生产门禁专项测试]', '[v2.8 存储池专项测试]', '[v2.8 存储可靠性专项测试]', '通过：',
];
$requiredMarkersPresent = [];
foreach ($requiredMarkers as $marker) {
    if (str_contains($logContent, $marker)) {
        $requiredMarkersPresent[] = $marker;
    }
}
$requiredMarkersOk = count($requiredMarkersPresent) === count($requiredMarkers);

$serverVersion = null;
try {
    $serverVersion = (string) Db::value('SELECT VERSION()');
} catch (Throwable $e) {
    $serverVersion = null;
}

$identity = [
    'run_id' => $runId,
    'run_attempt' => $attempt,
    'repository' => $repository,
    'workflow' => $workflow,
    'job_id' => $jobId,
    'ref' => $ref,
    'sha' => $sha,
    'git_commit' => $gitCommit,
];
$missingIdentity = [];
foreach ($identity as $field => $value) {
    if (trim($value) === '') {
        $missingIdentity[] = $field;
    }
}
$requiredIdentity = ['run_id', 'job_id', 'repository', 'workflow', 'git_commit'];
$missingRequiredIdentity = array_values(array_intersect($missingIdentity, $requiredIdentity));

$failReasons = [];
if ($missingIdentity !== []) {
    $failReasons[] = '身份字段为空：' . implode(', ', $missingIdentity);
}
if (!in_array($evidenceName, $allowedEvidenceNames, true)) {
    $failReasons[] = 'evidence_name 非法或缺失：' . $evidenceName;
}
if ($phpArg === '' || $databaseImage === '') {
    $failReasons[] = '缺少矩阵 PHP 版本或数据库镜像';
}
if ($passed === null || $passed <= 0) {
    $failReasons[] = '集成测试通过数为 0 或未解析到结果行';
}
if ($failed !== 0) {
    $failReasons[] = '集成测试失败数非 0 或未解析到结果行';
}
if ($skipped !== 0) {
    $failReasons[] = '存在跳过用例（skipped > 0），不得记为 PASS';
}
if ($migrationExit !== 0) {
    $failReasons[] = '迁移状态检查退出码非 0 或缺失';
}
if ($doctorExit !== 0) {
    $failReasons[] = 'Doctor 退出码非 0 或缺失';
}
if (!$requiredMarkersOk) {
    $failReasons[] = '测试日志缺少必需章节标记：'
        . implode(', ', array_values(array_diff($requiredMarkers, $requiredMarkersPresent)));
}

$status = $failReasons === [] ? 'PASS' : 'FAIL';

$evidence = [
    'tool' => 'bin/ci-evidence.php',
    'schema_version' => $schemaVersion,
    'version' => APP_VERSION,
    'target_version' => APP_VERSION,
    'branch' => $branch,
    'run_id' => $runId,
    'test_duration' => round(microtime(true) - $scriptStartedAt, 3),
    'failure_reasons' => $failReasons,
    'self_test' => $selfTest,
    'generated_at' => date(DATE_ATOM),
    'git_commit' => $gitCommit,
    'git_commit_source' => $gitCommitSource,
    'github' => [
        'repository' => $repository,
        'workflow' => $workflow,
        'run_id' => $runId,
        'run_attempt' => $attempt,
        'job_id' => $jobId,
        'ref' => $ref,
        'sha' => $sha,
    ],
    'matrix' => [
        'job' => $job,
        'php' => $phpArg,
        'database_image' => $databaseImage,
        'evidence_name' => $evidenceName,
    ],
    'integration' => [
        'passed' => $passed,
        'failed' => $failed,
        'skipped' => $skipped,
        'result_line' => $resultLine,
        'source_log' => $testLog,
        'required_markers' => $requiredMarkers,
        'required_markers_present' => $requiredMarkersPresent,
        'required_markers_ok' => $requiredMarkersOk,
    ],
    'migration' => [
        'status' => $migrationExit === 0 ? 'PASS' : 'FAIL',
        'exit_code' => $migrationExit,
    ],
    'doctor' => [
        'exit_code' => $doctorExit,
        'status' => $doctorExit === 0 ? 'PASS' : 'FAIL',
    ],
    'runtime' => [
        'php_version' => PHP_VERSION,
        'database_server_version' => $serverVersion,
        'app_version' => APP_VERSION,
    ],
    'status' => $status,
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
    'limitations' => [
        '本证据仅证明本次 CI job 内记录的日志与实时探测结果，不证明生产环境行为。',
        '数据库版本来自测试容器实例，不代表生产数据库配置或数据规模。',
        '集成测试结果取自 test-output.log 的汇总行，未覆盖未执行的用例。',
        '跳过计数大于 0 即判 FAIL；本证据不将 skipped 记为通过。',
        '本证据不替代生产/预发窗口演练、恢复演练与容量压测报告。',
    ],
];

try {
    EvidenceReport::write($out, $evidence, false);
} catch (Throwable $e) {
    fwrite(STDERR, '证据写入/身份校验失败：' . $e->getMessage() . "\n");
    exit(1);
}
printf(
    "证据已写入：%s（状态 %s；通过 %s / 失败 %s / 跳过 %s）\n",
    $out,
    $status,
    var_export($passed, true),
    var_export($failed, true),
    var_export($skipped, true)
);

if ($missingRequiredIdentity !== [] || $status !== 'PASS') {
    fwrite(STDERR, "证据状态 FAIL，job 必须失败：" . implode('；', $failReasons) . "\n");
    exit(1);
}
exit(0);
