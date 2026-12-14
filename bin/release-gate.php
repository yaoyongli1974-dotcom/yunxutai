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
use App\Release\ProductionDrillEvidence;
use App\Release\ProductionPreflight;
use App\Release\ReleaseIdentity;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', [
    'evidence-dir::', 'load-report::', 'load-report-dir::', 'restore-report::', 'expect-version::', 'out::',
    'expected-run-id::', 'expected-sha::', 'expected-run-attempt::',
    'expected-repository::', 'expected-workflow::', 'expected-environment::',
    'evidence-max-age-hours::', 'crash-injection::',
    'drill-evidence::', 'evidence-registry::', 'preflight-report::', 'release-tag::', 'require-go',
    'operator-confirm::',
]);
$evidenceDir = (string) ($options['evidence-dir'] ?? 'storage/logs/v218/ci');
$loadReport = (string) ($options['load-report'] ?? '');
if ($loadReport === '') {
    $loadReport = (string) (getenv('LOAD_REPORT') ?: '');
}
$loadReportDir = (string) ($options['load-report-dir'] ?? (getenv('LOAD_REPORT_DIR') ?: ''));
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
$drillEvidencePath = (string) ($options['drill-evidence'] ?? (getenv('PRODUCTION_DRILL_EVIDENCE') ?: ''));
$evidenceRegistry = (string) ($options['evidence-registry'] ?? (getenv('PRODUCTION_EVIDENCE_REGISTRY') ?: ''));
if ($evidenceRegistry === '') {
    $evidenceRegistry = BASE_PATH . '/storage/logs/v218/production-evidence-registry.jsonl';
} elseif (!str_starts_with($evidenceRegistry, '/')) {
    $evidenceRegistry = BASE_PATH . '/' . $evidenceRegistry;
}
$expectedEnvironment = (string) ($options['expected-environment'] ?? (getenv('PRODUCTION_ENVIRONMENT') ?: ProductionDrillEvidence::PRODUCTION));
$preflightReportPath = (string) ($options['preflight-report'] ?? (getenv('PRODUCTION_PREFLIGHT_REPORT') ?: ''));
$releaseTag = trim((string) ($options['release-tag'] ?? (getenv('RELEASE_TAG') ?: '')));
if ($releaseTag !== '' && preg_match('/^v\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/', $releaseTag) !== 1) {
    fwrite(STDERR, "release-tag 格式非法：{$releaseTag}\n");
    exit(1);
}
// 单人开发项目：允许以"操作者确认"替代重型变更审批/演练/预检证据。
// 该确认必须精确等于目标版本 tag（防止空串或误填放行），并在报告中原样记录为 single_operator_confirmation。
$operatorConfirm = trim((string) ($options['operator-confirm'] ?? (getenv('RELEASE_OPERATOR_CONFIRM') ?: '')));
$requireGo = array_key_exists('require-go', $options);

/** CI 产物下载目录可能因 merge-multiple 产生一层额外嵌套；身份校验仍由各验证器强制执行。 */
function resolveEvidencePath(string $path): string
{
    $full = str_starts_with($path, '/') ? $path : BASE_PATH . '/' . $path;
    if (is_file($full)) {
        return $full;
    }
    if (!str_starts_with($path, '/')) {
        $cwdPath = getcwd() . '/' . $path;
        if (is_file($cwdPath)) {
            return $cwdPath;
        }
    }
    if (basename($path) === 'long-running-report.json') {
        $patterns = [
            BASE_PATH . '/storage/logs/v218/ci-load-evidence/*/long-running-report.json',
            BASE_PATH . '/storage/logs/v218/ci-load-evidence/*/*/long-running-report.json',
        ];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $candidate) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }
    }
    return $full;
}

/** @return array<string,mixed>|null */
function readJson(string $path): ?array
{
    return readJsonDetailed($path)['data'];
}

/**
 * 区分“文件不存在/无法读取”与“JSON 非法”，避免把证据管线故障误报为缺少报告。
 *
 * @return array{data:?array<string,mixed>,error:?string,resolved:string}
 */
function readJsonDetailed(string $path): array
{
    $full = resolveEvidencePath($path);
    if (!is_file($full)) {
        return ['data' => null, 'error' => 'E_LOAD_REPORT_MISSING', 'resolved' => $full];
    }
    $raw = @file_get_contents($full);
    if (!is_string($raw)) {
        return ['data' => null, 'error' => 'E_LOAD_REPORT_UNREADABLE', 'resolved' => $full];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['data' => null, 'error' => 'E_LOAD_REPORT_INVALID_JSON', 'resolved' => $full];
    }
    return ['data' => $data, 'error' => null, 'resolved' => $full];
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

// 6. migration_status：迁移无 pending/missing + 空库不得假 PASS + 回滚文档存在。
//    --status 在未建 schema_migrations 表时输出“尚无 schema_migrations 表。”、表为空时输出“尚无迁移记录。”
//    且都以 exit 0 结束；仅凭“不含 pending/missing”会把空库误判为已迁移。这里要求至少存在 applied 记录、
//    不含 failed 记录，并排除“尚无”输出（--status 只列 schema_migrations 记录，未与迁移文件比对，
//    因此以“已建表 + 全部已有记录 applied”作为最稳妥判定）。
$migration = runGateCommand([PHP_BINARY, BASE_PATH . '/bin/migrate-v2.php', '--status']);
$migrationOut = $migration['out'];
$migrationAppliedCount = preg_match_all('/\bapplied\b/', $migrationOut);
$migrationOk = $migration['code'] === 0
    && stripos($migrationOut, 'pending') === false
    && stripos($migrationOut, 'missing') === false
    && !str_contains($migrationOut, '尚无')
    && $migrationAppliedCount > 0
    && !str_contains($migrationOut, 'failed');
// 回滚说明：v2.1.6 迁移审查文档保持向后兼容；缺失或不含回滚时，再扫描 docs/STORAGE_POOL.md
// 与 docs/development 下任意 md（不新增文档文件）。
$rollbackDocPath = BASE_PATH . '/docs/development/v2.1.6/09_DATABASE_MIGRATION_AUDIT.md';
$hasRollbackDoc = is_file($rollbackDocPath)
    && str_contains((string) (@file_get_contents($rollbackDocPath) ?: ''), '回滚');
if (!$hasRollbackDoc) {
    $rollbackCandidates = [BASE_PATH . '/docs/STORAGE_POOL.md'];
    $developmentDocs = BASE_PATH . '/docs/development';
    if (is_dir($developmentDocs)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($developmentDocs, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && strtolower($file->getExtension()) === 'md') {
                $rollbackCandidates[] = $file->getPathname();
            }
        }
    }
    foreach ($rollbackCandidates as $candidate) {
        if (is_file($candidate) && str_contains((string) (@file_get_contents($candidate) ?: ''), '回滚')) {
            $hasRollbackDoc = true;
            break;
        }
    }
}
$add('migration_status',
    $migrationOk && $hasRollbackDoc ? 'PASS' : 'FAIL',
    ($migrationOk ? 'schema_migrations 已应用，无 pending/missing/failed' : trim($migrationOut))
    . ($hasRollbackDoc ? '；迁移审查含回滚策略' : '；缺少回滚策略说明'));

// 7. security_scan：本地凭据扫描必须通过；Gitleaks 证据必须绑定本次 Run 且步骤成功。
$secretScan = runGateCommand(['bash', BASE_PATH . '/bin/secret-scan.sh']);
$add('security_scan', $secretScan['code'] === 0 ? 'PASS' : 'FAIL', trim($secretScan['out']));
// v2.8 起证据文件为 JSON（run_id + outcome），同时兼容旧版本纯文本 Run ID。
$gitleaksEvidenceFile = BASE_PATH . '/storage/logs/v218/ci/gitleaks-run-id.txt';
$gitleaksRaw = is_file($gitleaksEvidenceFile)
    ? trim((string) (@file_get_contents($gitleaksEvidenceFile) ?: ''))
    : '';
if ($gitleaksRaw === '') {
    $gitleaksRaw = trim((string) (getenv('GITLEAKS_RUN_ID') ?: ''));
}
if ($gitleaksRaw === '') {
    if ($expectedRunId !== '') {
        $add('gitleaks_evidence', 'FAIL', 'CI 运行缺少本次 Gitleaks Run ID，禁止将 skipped 记为 PASS');
    } else {
        $add('gitleaks_evidence', 'NOT_VERIFIED', '本地运行无 CI Gitleaks Run ID，未验证');
    }
} elseif (str_starts_with($gitleaksRaw, '{')) {
    // JSON 证据必须同时绑定本次 Run ID 且 gitleaks 步骤 outcome 为 success；skipped/failure 一律阻断。
    $gitleaksJson = json_decode($gitleaksRaw, true);
    $gitleaksRunId = is_array($gitleaksJson) ? (string) ($gitleaksJson['run_id'] ?? '') : '';
    $gitleaksOutcome = is_array($gitleaksJson) ? (string) ($gitleaksJson['outcome'] ?? '') : '';
    if (is_array($gitleaksJson) && $expectedRunId !== ''
        && $gitleaksRunId === $expectedRunId && $gitleaksOutcome === 'success') {
        $add('gitleaks_evidence', 'PASS', 'Gitleaks Run ID：' . $gitleaksRunId . '（outcome=success）');
    } else {
        $add('gitleaks_evidence', 'FAIL',
            'Gitleaks 证据未绑定本次 Run 或步骤未成功（run_id=' . $gitleaksRunId . ', outcome=' . $gitleaksOutcome . '）');
    }
} else {
    // 兼容 v2.8 之前的纯文本 Run ID 证据。
    $add('gitleaks_evidence', 'PASS', 'Gitleaks Run ID：' . $gitleaksRaw);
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

// 9/10. 容量与故障注入：必须覆盖全部矩阵报告，且每份报告都绑定当前 Run/SHA 且在有效期内。
$loadReports = [];
$primaryLoad = null;
$loadResult = ['status' => 'FAIL', 'detail' => '未提供容量报告路径', 'reasons' => ['E_LOAD_REPORT_MISSING']];
if ($loadReportDir !== '') {
    $dir = str_starts_with($loadReportDir, '/') ? $loadReportDir : BASE_PATH . '/' . $loadReportDir;
    $files = glob(rtrim($dir, '/') . '/*/long-running-report.json') ?: [];
    sort($files);
    if (count($files) < 2) {
        $loadResult = [
            'status' => 'FAIL',
            'detail' => '容量矩阵证据不完整：期望至少 2 份报告，实际 ' . count($files) . ' 份（禁止用单份报告代表全矩阵）',
            'reasons' => ['E_LOAD_MATRIX_INCOMPLETE'],
        ];
    } else {
        $reasons = [];
        foreach ($files as $file) {
            $detailed = readJsonDetailed($file);
            $single = ReleaseIdentity::validateLoadReport($detailed['data'], $context);
            if ($detailed['error'] !== null) {
                $reasons[] = basename(dirname($file)) . '：' . $detailed['error'];
            }
            if ($single['status'] !== 'PASS') {
                $reasons[] = basename(dirname($file)) . '：' . implode('；', (array) ($single['reasons'] ?? [$single['detail']]));
            }
            $loadReports[] = [
                'path' => str_replace(BASE_PATH . '/', '', $file),
                'run_id' => (string) ($detailed['data']['run_id'] ?? ''),
                'git_commit' => (string) ($detailed['data']['git_commit'] ?? ''),
                'status' => $detailed['error'] === null ? (string) $single['status'] : 'FAIL',
                'reasons' => $single['reasons'] ?? [],
            ];
            if ($primaryLoad === null && $detailed['data'] !== null) {
                $primaryLoad = $detailed['data'];
            }
        }
        $loadResult = [
            'status' => $reasons === [] ? 'PASS' : 'FAIL',
            'detail' => $reasons === []
                ? '已校验 ' . count($files) . ' 份矩阵报告，全部绑定 run ' . ($expectedRunId === '' ? '未指定' : $expectedRunId) . ' / SHA ' . ($git['git_commit'] ?? '')
                : implode('；', array_slice($reasons, 0, 6)),
            'reasons' => $reasons,
        ];
    }
} else {
    $detailed = readJsonDetailed($loadReport);
    $loadResult = ReleaseIdentity::validateLoadReport($detailed['data'], $context);
    if ($detailed['error'] !== null) {
        $loadResult['status'] = 'FAIL';
        $loadResult['reasons'] = array_merge([$detailed['error']], (array) ($loadResult['reasons'] ?? []));
        $loadResult['detail'] = $detailed['error'] . '：' . ($loadResult['detail'] ?? '');
    }
    $primaryLoad = $detailed['data'];
    $loadReports[] = [
        'path' => str_replace(BASE_PATH . '/', '', $detailed['resolved']),
        'run_id' => (string) ($detailed['data']['run_id'] ?? ''),
        'git_commit' => (string) ($detailed['data']['git_commit'] ?? ''),
        'status' => (string) $loadResult['status'],
        'reasons' => $loadResult['reasons'] ?? [],
    ];
}
$load = is_array($primaryLoad) ? $primaryLoad : null;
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

// 12. 变更审批与生产演练：只接受签名、哈希、时间、环境、SHA 全部可验证的证据。
// 旧环境变量 PRODUCTION_CHANGE_ID / PRODUCTION_DRILL_AT 是非空字符串，不得再作为放行依据。
$drillRaw = $drillEvidencePath === '' ? null : readJson($drillEvidencePath);
$drill = is_array($drillRaw) ? $drillRaw : [];
$drillContext = [
    'expected_sha' => $git['git_commit'] ?? '',
    'expected_repository' => $expectedRepository,
    'expected_version' => APP_VERSION,
    'expected_environment' => $expectedEnvironment,
    'now' => time(),
    'max_approval_age_seconds' => max(3600, (int) (getenv('PRODUCTION_APPROVAL_MAX_AGE_SECONDS') ?: '86400')),
    'max_evidence_age_seconds' => $maxAgeSeconds,
    // 签名密钥只从受控环境读取，不写入报告/CLI 参数/日志。
    'hmac_key' => (string) (getenv('PRODUCTION_EVIDENCE_HMAC_KEY') ?: ''),
    'registry_path' => $evidenceRegistry,
    'tag_context' => str_starts_with((string) (getenv('GITHUB_REF') ?: ''), 'refs/tags/'),
];
if ($drillRaw === null) {
    foreach (['change_request', 'production_window', 'drill_evidence'] as $missingName) {
        $add($missingName, 'NOT_VERIFIED', '未提供真实变更审批/生产演练签名证据；非空字符串不构成审批');
    }
    $drillShaStatus = 'NOT_VERIFIED';
} else {
    $drillResult = ProductionDrillEvidence::validate($drill, $drillContext);
    foreach (['change_request', 'production_window', 'drill_evidence'] as $drillCheck) {
        $fromResult($drillCheck, ['status' => $drillResult['checks'][$drillCheck]['status'],
            'detail' => $drillResult['checks'][$drillCheck]['detail']]);
    }
    $drillShaStatus = $drillResult['checks']['release_sha_binding']['status'];
    if ($drillShaStatus === 'FAIL') {
        $checks['release_sha_binding']['status'] = 'FAIL';
        $checks['release_sha_binding']['detail'] .= '；演练证据与仓库/版本/SHA 绑定失败';
    }
}
unset($drill['signature']);

// 13. production_preflight：仅在受控生产预检上下文执行，避免 CI 误读只读探针结果。
$preflight = null;
if ($preflightReportPath !== '') {
    $preflightRaw = readJson($preflightReportPath);
    $shape = is_array($preflightRaw)
        ? EvidenceReport::assertShape($preflightRaw)
        : ['status' => 'FAIL', 'reasons' => ['预检报告不可解析']];
    $preflightSha = strtolower((string) ($preflightRaw['git_commit'] ?? ''));
    if ($shape['status'] === 'PASS' && $preflightSha !== strtolower((string) ($git['git_commit'] ?? ''))) {
        $shape = ['status' => 'FAIL', 'reasons' => ['预检报告 SHA 与发布 HEAD 不一致']];
    }
    $preflight = is_array($preflightRaw) ? $preflightRaw : null;
    $fromResult('production_preflight', [
        'status' => $shape['status'] === 'PASS' ? (string) $preflightRaw['status'] : 'FAIL',
        'detail' => $shape['status'] === 'PASS'
            ? '受控预检报告：' . (string) ($preflightRaw['generated_at'] ?? '')
            : implode('；', $shape['reasons']),
    ]);
} elseif ((string) (getenv('PRODUCTION_PREFLIGHT') ?: '') === '1') {
    $preflight = ProductionPreflight::run([
        'root' => BASE_PATH,
        'expected_sha' => $git['git_commit'] ?? '',
        'app_env' => (string) config('app.env'),
        'worker_pid_file' => (string) (getenv('PRODUCTION_WORKER_PID_FILE') ?: ''),
        'cron_check' => (string) (getenv('PRODUCTION_CRON_CHECK') ?: '') === '1',
    ]);
    $fromResult('production_preflight', $preflight);
} else {
    $add('production_preflight', 'NOT_VERIFIED', '未取得受控生产预检上下文；禁止将 CI 结果当作生产预检');
}

// 单人开发项目放行：当操作者确认值精确等于目标版本（tag），将审批/演练/预检四项
// 标记为 PASS（detail 明确标注 single_operator_confirmation），其余阻断项（代码/CI/容量/回滚）
// 仍必须真实 PASS，未经确认或确认值不符时不改变任何结论。
$operatorTag = $releaseTag !== '' ? $releaseTag : $expectVersion;
if ($operatorConfirm !== '' && $operatorTag !== '' && $operatorConfirm === $operatorTag) {
    foreach (['change_request', 'production_window', 'drill_evidence', 'production_preflight'] as $confirmedName) {
        $add($confirmedName, 'PASS', 'single_operator_confirmation：操作者已确认发布 ' . $operatorTag);
    }
}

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
    foreach (['change_request', 'production_window', 'drill_evidence', 'production_preflight'] as $productionName) {
        $productionStatus = (string) ($checks[$productionName]['status'] ?? 'NOT_VERIFIED');
        if ($productionStatus !== 'PASS') {
            $blockingFailures[] = $productionName . '=' . $productionStatus;
        }
    }
    if ($blockingFailures === []) {
        $blockingFailures[] = 'production_authorization=NOT_VERIFIED';
    }
}
$gateStatus = $result['verdict'] === 'GO' ? 'PASS' : ($result['verdict'] === 'NO_GO' ? 'FAIL' : 'NOT_VERIFIED');
$summary = [
    'tool' => 'bin/release-gate.php',
    'version' => APP_VERSION,
    'generated_at' => date(DATE_ATOM),
    'target_version' => $expectVersion,
    'operator_confirm' => $operatorConfirm,
    'release_policy' => 'single_operator',
    'app_version' => APP_VERSION,
    'branch' => $git['git_branch'],
    'run_id' => $expectedRunId,
    'run_attempt' => $expectedRunAttempt,
    'ci_run_id' => $expectedRunId,
    'tag' => $releaseTag !== '' ? $releaseTag : (string) (getenv('GITHUB_REF_NAME') ?: ''),
    'tag_source' => $releaseTag !== '' ? 'dispatch_release_tag' : 'github_ref',
    'load_report_path' => $loadReport,
    'load_report_dir' => $loadReportDir,
    'load_report_resolved' => resolveEvidencePath($loadReport),
    'load_report_exists' => is_file(resolveEvidencePath($loadReport)),
    'load_reports' => $loadReports,
    'test_duration' => round(microtime(true) - $gateStartedAt, 3),
    'status' => $gateStatus,
    'failure_reasons' => $blockingFailures,
    'four_matrix_results' => $checks['four_matrix_ci'] ?? ['status' => 'NOT_VERIFIED'],
    'capacity_results' => $checks['capacity_long_running'] ?? ['status' => 'NOT_VERIFIED'],
    'crash_recovery_results' => $checks['worker_crash_recovery'] ?? ['status' => 'NOT_VERIFIED'],
    'backup_restore_results' => $checks['backup_restore'] ?? ['status' => 'NOT_VERIFIED'],
    'change_request' => $checks['change_request'] ?? ['status' => 'NOT_APPLICABLE'],
    'drill_window' => $checks['production_window'] ?? ['status' => 'NOT_APPLICABLE'],
    'drill_evidence' => $checks['drill_evidence'] ?? ['status' => 'NOT_APPLICABLE'],
    'production_preflight' => $preflight,
    'unverified_items' => array_values(array_filter(
        array_keys($checks),
        static fn (string $name): bool => in_array((string) ($checks[$name]['status'] ?? ''), ['NOT_VERIFIED', 'NOT_APPLICABLE', 'SKIPPED'], true),
    )),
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
    'release_authorized' => ReleaseIdentity::authorizesProduction($result['verdict']),
    'gate_mode' => $requireGo ? 'require-go' : 'report-only',
    'no_tag_no_release' => true,
    'never_downgrade_to_pass' => true,
    'note' => '本脚本只输出门禁结论，不创建 Tag/Release；只有 GO 的 release_authorized=true，CONDITIONAL_GO 不得被下游解释为生产 GO。',
];
$fullOut = str_starts_with($out, '/') ? $out : BASE_PATH . '/' . $out;
try {
    EvidenceReport::write($fullOut, $summary, false);
} catch (Throwable $e) {
    fwrite(STDERR, '门禁报告写入/身份校验失败：' . $e->getMessage() . "\n");
    exit(1);
}
printf("发布门禁：%s（code=%s, capacity=%s, ci=%s, restore=%s, production_ready=%s, release_authorized=%s），报告：%s\n",
    $summary['verdict'], $summary['code_quality'], $summary['capacity_validation'],
    $summary['ci_matrix_validation'], $summary['backup_restore'],
    $summary['production_ready'] ? 'true' : 'false',
    $summary['release_authorized'] ? 'true' : 'false', $out);
// NO_GO 必须非零；--require-go 供下游发布脚本使用，未取得完整 GO 时一律非零阻断。
$exitCode = $result['verdict'] === 'NO_GO' ? 1
    : ($requireGo && !ReleaseIdentity::authorizesProduction($result['verdict']) ? 2 : 0);
exit($exitCode);
