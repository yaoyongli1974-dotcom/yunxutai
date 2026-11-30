#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.7 专项 E：分层发布门禁。
 *
 * 分层检查项统一使用 PASS / FAIL / SKIPPED / NOT_VERIFIED，不使用布尔堆叠。
 * 只接受本次运行绑定的证据（显式目标版本、当前源码 SHA、同一次 CI Run、有效期内的报告）。
 * 本脚本绝不创建 Tag/Release，不回写历史报告，不把缺失证据转换为 PASS。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Release\EvidenceReport;
use App\Release\ReleaseIdentity;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', [
    'evidence-dir::', 'load-report::', 'restore-report::', 'expect-version::', 'out::',
    'expected-run-id::', 'expected-sha::', 'expected-run-attempt::',
    'expected-repository::', 'expected-workflow::',
    'evidence-max-age-hours::', 'crash-injection::',
]);
$evidenceDir = (string) ($options['evidence-dir'] ?? 'storage/logs/v218/ci');
$loadReport = (string) ($options['load-report'] ?? '');
if ($loadReport === '') {
    $loadReport = (string) (getenv('LOAD_REPORT') ?: '');
}
$restoreReport = (string) ($options['restore-report'] ?? '');
if ($restoreReport === '') {
    $restoreReport = (string) (getenv('RESTORE_REPORT') ?: '');
}
$expectVersion = (string) ($options['expect-version'] ?? '');
$out = (string) ($options['out'] ?? 'storage/logs/v218/release-gate.json');
$expectedRunId = (string) ($options['expected-run-id'] ?? (getenv('GITHUB_RUN_ID') ?: ''));
$expectedSha = (string) ($options['expected-sha'] ?? (getenv('GITHUB_SHA') ?: ''));
$expectedRunAttempt = (string) ($options['expected-run-attempt'] ?? (getenv('GITHUB_RUN_ATTEMPT') ?: ''));
$expectedRepository = (string) ($options['expected-repository'] ?? (getenv('GITHUB_REPOSITORY') ?: ''));
$expectedWorkflow = (string) ($options['expected-workflow'] ?? (getenv('GITHUB_WORKFLOW') ?: ''));
$maxAgeSeconds = max(3600, (int) ((float) ($options['evidence-max-age-hours'] ?? 24) * 3600));
$crashInjectionRequired = (string) ($options['crash-injection'] ?? 'require') !== 'off';

/** @return array<string,mixed>|null */
function readJson(string $path): ?array
{
    $full = str_starts_with($path, '/') ? $path : BASE_PATH . '/' . $path;
    $raw = is_file($full) ? file_get_contents($full) : false;
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : null;
}

/** @return array{code:int,out:string} */
function runGateCommand(array $command): array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        return ['code' => 1, 'out' => '无法启动命令'];
    }
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($process), 'out' => trim($stdout . "\n" . $stderr)];
}

$gateStartedAt = microtime(true);
/** @var array<string,array{status:string,detail:string}> $checks */
$checks = [];
$add = static function (string $name, string $status, string $detail) use (&$checks): void {
    $checks[$name] = ['status' => $status, 'detail' => $detail];
};
$fromResult = static function (string $name, array $result) use ($add): void {
    $add($name, (string) $result['status'], (string) $result['detail']);
};

$git = ReleaseIdentity::gitIdentity(BASE_PATH);
$sources = ReleaseIdentity::versionSources(BASE_PATH);

// 1. version_identity：显式目标版本必填，三来源一致且等于目标，运行时覆盖不得冲突。
$versionResult = ReleaseIdentity::validateVersion($expectVersion, $sources);
$fromResult('version_identity', $versionResult);

// 2. source_identity：真实 Git HEAD + 与 CI/调用方给出的 SHA 一致。
$sourceReasons = [];
if ($git['git_commit'] === null) {
    $sourceReasons[] = '无法读取完整 40 位 Git SHA';
}
if ($expectedSha !== '' && $git['git_commit'] !== $expectedSha) {
    $sourceReasons[] = '当前 HEAD 与发布候选 SHA 不一致';
}
if ($git['git_branch'] === '') {
    $sourceReasons[] = '无法读取分支信息';
}
$add('source_identity', $sourceReasons === [] ? 'PASS' : 'FAIL',
    $sourceReasons === [] ? $git['detail'] : implode('；', $sourceReasons));

// 2b. release_sha_binding：发布 SHA 必须来自当前 GitHub Actions 运行，且等于真实 HEAD。
$runSha = (string) (getenv('GITHUB_SHA') ?: '');
$runIdEnv = (string) (getenv('GITHUB_RUN_ID') ?: '');
$inActions = (string) (getenv('GITHUB_ACTIONS') ?: '') === 'true';
$shaBindingReasons = [];
if ($expectedRunId !== '') {
    if (!$inActions || $runIdEnv !== $expectedRunId) {
        $shaBindingReasons[] = '未提供匹配的真实 GITHUB_RUN_ID';
    }
    if ($runSha === '' || strtolower($runSha) !== strtolower($expectedSha)) {
        $shaBindingReasons[] = '发布 SHA 与当前运行 GITHUB_SHA 不一致';
    }
    if ($expectedSha !== '' && $git['git_commit'] !== null && strtolower($git['git_commit']) !== strtolower($expectedSha)) {
        $shaBindingReasons[] = '发布 SHA 与真实 HEAD 不一致';
    }
}
$add('release_sha_binding', $shaBindingReasons === [] ? 'PASS' : ($expectedRunId === '' ? 'NOT_VERIFIED' : 'FAIL'),
    $shaBindingReasons === []
        ? '运行 ' . $expectedRunId . ' / SHA ' . $expectedSha . ' / attempt ' . ($expectedRunAttempt === '' ? '未传入' : $expectedRunAttempt)
        : implode('；', $shaBindingReasons));

// 3. clean_worktree：正式发布要求工作区干净。
$add('clean_worktree', $git['worktree_clean'] ? 'PASS' : 'FAIL', $git['detail']);

// 4. configuration_integrity：配置模板齐全 + 运行时配置版本与常量一致。
$templateFiles = ['.env.example', 'deploy/php.ini', 'deploy/nginx.conf', 'deploy/ai-workflow-worker.service', 'database/schema.sql'];
$missingTemplates = array_values(array_filter($templateFiles, static fn (string $f): bool => !is_file(BASE_PATH . '/' . $f)));
$configVersion = (string) config('app.version');
$configDetail = $missingTemplates === [] ? '配置模板齐全' : '缺少：' . implode(', ', $missingTemplates);
if ($expectVersion !== '' && $configVersion !== $expectVersion) {
    $missingTemplates[] = '运行时配置版本冲突：' . $configVersion;
    $configDetail .= '；运行时配置版本 ' . $configVersion . ' 与目标 ' . $expectVersion . ' 冲突';
}
$add('configuration_integrity', $missingTemplates === [] ? 'PASS' : 'FAIL', $configDetail);

// 5. install_upgrade_scripts：安装/升级/灾备脚本语法检查。
$lintFailures = [];
foreach (['bin/install.php', 'bin/migrate-v2.php', 'bin/migrate.php', 'bin/backup.php', 'bin/restore-drill.php', 'bin/ci-evidence.php'] as $script) {
    $result = runGateCommand([PHP_BINARY, '-l', BASE_PATH . '/' . $script]);
    if ($result['code'] !== 0) {
        $lintFailures[] = $script;
    }
}
$add('install_upgrade_scripts', $lintFailures === [] ? 'PASS' : 'FAIL',
    $lintFailures === [] ? '安装/升级/灾备脚本语法通过' : '语法失败：' . implode(', ', $lintFailures));

// 6. migration_status：迁移无 pending/missing + 回滚文档存在。
$migration = runGateCommand([PHP_BINARY, BASE_PATH . '/bin/migrate-v2.php', '--status']);
$migrationOk = $migration['code'] === 0
    && stripos($migration['out'], 'pending') === false
    && stripos($migration['out'], 'missing') === false;
$rollbackDoc = (string) (@file_get_contents(BASE_PATH . '/docs/development/v2.1.6/09_DATABASE_MIGRATION_AUDIT.md') ?: '');
$add('migration_status',
    $migrationOk && str_contains($rollbackDoc, '回滚') ? 'PASS' : 'FAIL',
    ($migrationOk ? '无 pending/missing' : trim($migration['out']))
    . (str_contains($rollbackDoc, '回滚') ? '；迁移审查含回滚策略' : '；缺少回滚策略说明'));

// 7. security_scan：本地凭据扫描必须通过；Gitleaks Run ID 仅在 CI 运行 identity 存在时阻断。
$secretScan = runGateCommand(['bash', BASE_PATH . '/bin/secret-scan.sh']);
$add('security_scan', $secretScan['code'] === 0 ? 'PASS' : 'FAIL', trim($secretScan['out']));
$gitleaksRunId = (string) (getenv('GITLEAKS_RUN_ID') ?: '');
if ($gitleaksRunId !== '') {
    $add('gitleaks_evidence', 'PASS', 'Gitleaks Run ID：' . $gitleaksRunId);
} elseif ($expectedRunId !== '') {
    $add('gitleaks_evidence', 'FAIL', 'CI 运行缺少本次 Gitleaks Run ID，禁止将 skipped 记为 PASS');
} else {
    $add('gitleaks_evidence', 'NOT_VERIFIED', '本地运行无 CI Gitleaks Run ID，未验证');
}

// 8. four_matrix_ci：仅接受绑定到当前 Run / 当前 SHA 的四份证据；本地无 Run ID 时不读历史文件。
$context = [
    'target_version' => $expectVersion,
    'expected_sha' => $git['git_commit'] ?? '',
    'expected_run_id' => $expectedRunId,
    'expected_run_attempt' => $expectedRunAttempt,
    'expected_repository' => $expectedRepository,
    'expected_workflow' => $expectedWorkflow,
    'expected_branch' => $git['git_branch'],
    'now' => time(),
    'max_age_seconds' => $maxAgeSeconds,
    'crash_injection_required' => $crashInjectionRequired,
];
if ($expectedRunId === '') {
    $add('four_matrix_ci', 'NOT_VERIFIED',
        '未提供当前 CI Run ID（--expected-run-id / GITHUB_RUN_ID）；本地证据无法证明来自本次发布运行，拒绝读取历史报告');
} else {
    $fromResult('four_matrix_ci', ReleaseIdentity::validateFourMatrix(
        str_starts_with($evidenceDir, '/') ? $evidenceDir : BASE_PATH . '/' . $evidenceDir, $context));
}

// 9/10. 容量与故障注入：同一份长跑报告，分层记录两个检查项。
$load = readJson($loadReport);
$loadResult = ReleaseIdentity::validateLoadReport($load, $context);
$fromResult('capacity_long_running', $loadResult);
if ($crashInjectionRequired) {
    $crash = is_array($load['worker_crash_injection'] ?? null) ? $load['worker_crash_injection'] : [];
    $crashOk = $loadResult['status'] === 'PASS' && ($crash['crash_injection'] ?? null) === 'PASS';
    $add('worker_crash_recovery', $crashOk ? 'PASS' : 'FAIL',
        $crashOk
            ? 'Worker PID ' . var_export($crash['worker_pid'] ?? null, true)
                . '，进程退出确认=' . var_export($crash['process_exit_confirmed'] ?? false, true)
                . '，租约恢复=' . var_export($crash['lease_recovered'] ?? false, true)
            : '故障注入证据不足：' . implode('；', (array) ($loadResult['reasons'] ?? [])));
} else {
    $add('worker_crash_recovery', 'SKIPPED', '显式关闭故障注入：本次为普通容量报告，不得标记为故障注入验证通过');
}

// 11. backup_restore：恢复演练报告必须属于当前 SHA、在有效期内且 RPO/RTO 达标。
$restore = $restoreReport === '' ? null : readJson($restoreReport);
$fromResult('backup_restore', ReleaseIdentity::validateRestoreReport($restore, $context));

// 12. production_window：生产/预发窗口确认，不能用本地测试报告替代。
$productionAt = (string) (getenv('PRODUCTION_DRILL_AT') ?: '');
$productionId = (string) (getenv('PRODUCTION_CHANGE_ID') ?: '');
$productionDone = $productionAt !== '' && $productionId !== '' && $git['git_commit'] !== null;
$add('production_window', $productionDone ? 'PASS' : 'NOT_VERIFIED',
    $productionDone
        ? '运维确认：' . $productionId . ' @ ' . $productionAt
        : '未取得生产/预发窗口演练时间与变更单号；代码测试通过不等于生产放行');

$result = ReleaseIdentity::verdict($checks);
$blockingFailures = [];
foreach (['version_identity', 'source_identity', 'release_sha_binding', 'clean_worktree', 'migration_status',
    'four_matrix_ci', 'capacity_long_running', 'worker_crash_recovery', 'backup_restore'] as $blockingName) {
    $blockingStatus = (string) ($checks[$blockingName]['status'] ?? 'NOT_VERIFIED');
    if ($blockingStatus !== 'PASS') {
        $blockingFailures[] = $blockingName . '=' . $blockingStatus;
    }
}
if ($result['verdict'] === 'CONDITIONAL_GO') {
    $blockingFailures[] = 'production_window=NOT_VERIFIED';
}
$gateStatus = $result['verdict'] === 'GO' ? 'PASS' : ($result['verdict'] === 'NO_GO' ? 'FAIL' : 'NOT_VERIFIED');
$summary = [
    'tool' => 'bin/release-gate.php',
    'version' => APP_VERSION,
    'generated_at' => date(DATE_ATOM),
    'target_version' => $expectVersion,
    'app_version' => APP_VERSION,
    'branch' => $git['git_branch'],
    'run_id' => $expectedRunId,
    'run_attempt' => $expectedRunAttempt,
    'test_duration' => round(microtime(true) - $gateStartedAt, 3),
    'status' => $gateStatus,
    'failure_reasons' => $blockingFailures,
    'git_commit' => $git['git_commit'],
    'git_branch' => $git['git_branch'],
    'worktree_clean' => $git['worktree_clean'],
    'version_sources' => $sources,
    'github_run_id' => $expectedRunId,
    'evidence_policy' => [
        'evidence_max_age_seconds' => $maxAgeSeconds,
        'crash_injection_required' => $crashInjectionRequired,
        'current_run_only' => true,
    ],
    'checks' => $checks,
    'verdict' => $result['verdict'],
    'code_quality' => $result['code_quality'],
    'capacity_validation' => $result['capacity_validation'],
    'ci_matrix_validation' => $result['ci_matrix_validation'],
    'backup_restore' => $result['backup_restore'],
    'production_ready' => $result['production_ready'],
    'no_tag_no_release' => true,
    'never_downgrade_to_pass' => true,
    'note' => '本脚本只输出门禁结论，不创建 Tag/Release；CONDITIONAL_GO 不等同于生产放行。',
];
$fullOut = str_starts_with($out, '/') ? $out : BASE_PATH . '/' . $out;
try {
    EvidenceReport::write($fullOut, $summary, false);
} catch (Throwable $e) {
    fwrite(STDERR, '门禁报告写入/身份校验失败：' . $e->getMessage() . "\n");
    exit(1);
}
printf("发布门禁：%s（code=%s, capacity=%s, ci=%s, restore=%s, production_ready=%s），报告：%s\n",
    $summary['verdict'], $summary['code_quality'], $summary['capacity_validation'],
    $summary['ci_matrix_validation'], $summary['backup_restore'],
    $summary['production_ready'] ? 'true' : 'false', $out);
exit($result['verdict'] === 'NO_GO' ? 1 : 0);
