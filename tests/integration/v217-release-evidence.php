<?php
declare(strict_types=1);

/**
 * v2.1.7 专项 F：发布身份与证据校验逻辑的隔离测试。
 *
 * 本文件只在系统临时目录中构造校验器输入，验证"缺失/篡改/过期/混用是否被拒绝"；
 * 这些夹具不是发布证据，也不会写入 CI 证据目录或覆盖任何正式报告。
 */

use App\Release\EvidenceReport;
use App\Release\ReleaseIdentity;
use App\Release\WorkerCrashInjection;

$sha = (string) exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse HEAD');
check(preg_match('/^[0-9a-f]{40}$/', $sha) === 1, '测试需要真实 40 位 HEAD SHA');

test('V217-A：三个版本来源均为 v2.1.7 且显式目标一致时 PASS', function () use ($sha): void {
    $sources = ReleaseIdentity::versionSources(BASE_PATH);
    check($sources['all_present'] === true && $sources['all_equal'] === true, '三个版本来源必须齐全且一致');
    check(($sources['sources']['bootstrap'] ?? '') === APP_VERSION, 'APP_VERSION 常量应为 v2.1.7');
    check(($sources['sources']['config_default'] ?? '') === APP_VERSION, '配置默认版本应为 v2.1.7');
    check(($sources['sources']['env_example'] ?? '') === APP_VERSION, '.env.example 版本应为 v2.1.7');
    $result = ReleaseIdentity::validateVersion(APP_VERSION, $sources);
    check($result['status'] === 'PASS', '显式目标 v2.1.7 应 PASS：' . $result['detail']);
});

test('V217-A：目标版本错误、缺失、空串、非法格式必须 FAIL', function (): void {
    $sources = ReleaseIdentity::versionSources(BASE_PATH);
    foreach (['v2.1.5', '', '2.1.7', 'v2.1.7-beta', '../../../etc/passwd'] as $bad) {
        check(ReleaseIdentity::validateVersion($bad, $sources)['status'] === 'FAIL', '非法目标版本应 FAIL：' . var_export($bad, true));
    }
    $mutated = $sources;
    $mutated['sources']['config_default'] = 'v2.1.5';
    $mutated['all_equal'] = false;
    check(ReleaseIdentity::validateVersion(APP_VERSION, $mutated)['status'] === 'FAIL', '任一来源为 v2.1.5 应 FAIL');
});

test('V217-A：运行时 APP_VERSION 覆盖冲突必须 FAIL', function (): void {
    $sources = ReleaseIdentity::versionSources(BASE_PATH);
    putenv('APP_VERSION=v2.1.5');
    try {
        $withOverride = ReleaseIdentity::versionSources(BASE_PATH);
        check($withOverride['runtime_override'] === 'v2.1.5', '应读取到运行时覆盖值');
        $result = ReleaseIdentity::validateVersion(APP_VERSION, $withOverride);
        check($result['status'] === 'FAIL', '运行时覆盖为其他版本必须 FAIL');
    } finally {
        putenv('APP_VERSION');
    }
    check(ReleaseIdentity::validateVersion(APP_VERSION, $sources)['status'] === 'PASS', '清除覆盖后应恢复 PASS');
});

test('V217-A：无法读取 Git SHA 时 source_identity 必须失败', function (): void {
    $identity = ReleaseIdentity::gitIdentity(BASE_PATH);
    check(preg_match('/^[0-9a-f]{40}$/', (string) $identity['git_commit']) === 1, '真实仓库应返回完整 SHA');
    $missing = ReleaseIdentity::gitIdentity(sys_get_temp_dir() . '/definitely-not-a-git-repo-' . bin2hex(random_bytes(4)));
    check($missing['git_commit'] === null, '非 Git 目录不得返回 SHA');
});

test('V217-A：GitHub tag 检出使用 GITHUB_REF 作为分支身份', function (): void {
    $previous = getenv('GITHUB_REF');
    putenv('GITHUB_REF=refs/tags/v2.5.3');
    try {
        $identity = ReleaseIdentity::gitIdentity(BASE_PATH);
        check($identity['git_branch'] === 'refs/tags/v2.5.3', 'tag 检出应以完整 GITHUB_REF 参与证据比对');
    } finally {
        if ($previous === false) {
            putenv('GITHUB_REF');
        } else {
            putenv('GITHUB_REF=' . $previous);
        }
    }
});

$fixtureRoot = sys_get_temp_dir() . '/v217-evidence-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($fixtureRoot . '/evidence', 0700, true);
register_shutdown_function(static function () use ($fixtureRoot): void {
    foreach (glob($fixtureRoot . '/evidence/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($fixtureRoot . '/evidence');
    @rmdir($fixtureRoot);
});

$makeEvidence = static function (string $php, string $database, string $name) use ($sha, $fixtureRoot): array {
    return [
        'schema_version' => 1,
        'version' => APP_VERSION,
        'target_version' => APP_VERSION,
        'git_commit' => $sha,
        'branch' => 'main',
        'run_id' => 'test-run-100',
        'test_duration' => 1.25,
        'failure_reasons' => [],
        'self_test' => false,
        'runtime' => ['php_version' => $php . '.0'],
        'generated_at' => date(DATE_ATOM),
        'github' => [
            'repository' => 'yaoyongli1974-dotcom/yunxutai',
            'workflow' => 'CI',
            'run_id' => 'test-run-100',
            'run_attempt' => '1',
            'job_id' => 'test-job-' . $name,
            'ref' => 'refs/heads/main',
            'sha' => $sha,
        ],
        'matrix' => ['php' => $php, 'database_image' => $database, 'evidence_name' => $name],
        'integration' => ['passed' => 1200, 'failed' => 0, 'skipped' => 0, 'required_markers_ok' => true],
        'migration' => ['status' => 'PASS', 'exit_code' => 0],
        'doctor' => ['exit_code' => 0, 'status' => 'PASS'],
        'status' => 'PASS',
    ];
};
$combinations = [
    ['8.4', 'mysql:8.4', 'php84-mysql84'],
    ['8.5', 'mysql:8.4', 'php85-mysql84'],
    ['8.4', 'mariadb:11', 'php84-mariadb11'],
    ['8.5', 'mariadb:11', 'php85-mariadb11'],
];
$writeMatrix = static function (array $items) use ($fixtureRoot): void {
    foreach (glob($fixtureRoot . '/evidence/*') ?: [] as $file) {
        @unlink($file);
    }
    foreach ($items as $item) {
        file_put_contents($fixtureRoot . '/evidence/evidence-tests-' . $item[1] . '.json', (string) json_encode($item[0], JSON_UNESCAPED_UNICODE));
    }
};
$matrixContext = [
    'target_version' => APP_VERSION,
    'expected_sha' => $sha,
    'expected_run_id' => 'test-run-100',
    'expected_run_attempt' => '1',
    'expected_repository' => 'yaoyongli1974-dotcom/yunxutai',
    'expected_workflow' => 'CI',
    'expected_branch' => 'main',
    'now' => time(),
    'max_age_seconds' => 86400,
];

test('V217-C：四矩阵同一 SHA / 同一 Run / 全通过时 PASS', function () use ($combinations, $makeEvidence, $writeMatrix, $matrixContext, $fixtureRoot): void {
    $items = [];
    foreach ($combinations as [$php, $db, $name]) {
        $items[] = [$makeEvidence($php, $db, $name), $name];
    }
    $writeMatrix($items);
    $result = ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext);
    check($result['status'] === 'PASS', '合法四矩阵应 PASS：' . json_encode($result['reasons'], JSON_UNESCAPED_UNICODE));
});

test('V217-C：缺失、重复、损坏、过期、混用 SHA/Run 必须 FAIL', function () use ($combinations, $makeEvidence, $writeMatrix, $matrixContext, $fixtureRoot, $sha): void {
    $all = [];
    foreach ($combinations as [$php, $db, $name]) {
        $all[] = [$makeEvidence($php, $db, $name), $name];
    }
    // 缺少任意一份
    $writeMatrix(array_slice($all, 0, 3));
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '缺矩阵应 FAIL');
    // 某矩阵 failed > 0
    $mutated = $all;
    $mutated[1][0]['integration']['failed'] = 1;
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', 'failed>0 应 FAIL');
    // 必需测试被跳过
    $mutated = $all;
    $mutated[2][0]['integration']['skipped'] = 3;
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', 'skipped>0 应 FAIL');
    // 不同 SHA
    $mutated = $all;
    $mutated[3][0]['git_commit'] = str_repeat('a', 40);
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '混用 SHA 应 FAIL');
    // 不同 Run
    $mutated = $all;
    $mutated[3][0]['github']['run_id'] = 'old-run-1';
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '混用 Run 应 FAIL');
    // 缺少 Run ID / Job ID
    $mutated = $all;
    $mutated[0][0]['github']['run_id'] = '';
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '缺少 Run ID 应 FAIL');
    $mutated = $all;
    $mutated[0][0]['github']['job_id'] = '';
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '缺少 Job ID 应 FAIL');
    // 数据库镜像 / PHP 版本不符
    $mutated = $all;
    $mutated[1][0]['matrix']['database_image'] = 'mysql:5.7';
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '错误数据库镜像应 FAIL');
    $mutated = $all;
    $mutated[1][0]['matrix']['php'] = '8.3';
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '错误 PHP 版本应 FAIL');
    // JSON 损坏
    $writeMatrix($all);
    file_put_contents($fixtureRoot . '/evidence/evidence-tests-php84-mysql84.json', '{not json');
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', 'JSON 损坏应 FAIL');
    // 过期证据
    $mutated = $all;
    foreach ($mutated as &$entry) {
        $entry[0]['generated_at'] = date(DATE_ATOM, time() - 10 * 86400);
    }
    unset($entry);
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '过期证据应 FAIL');
    // schema 版本不受支持
    $mutated = $all;
    $mutated[0][0]['schema_version'] = 99;
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '非法 schema 应 FAIL');
    // 旧 Run（历史证据）
    $mutated = $all;
    foreach ($mutated as &$entry) {
        $entry[0]['github']['run_id'] = 'historic-run';
    }
    unset($entry);
    $writeMatrix($mutated);
    check(ReleaseIdentity::validateFourMatrix($fixtureRoot . '/evidence', $matrixContext)['status'] === 'FAIL', '历史 Run 证据应 FAIL');
});

$validRestore = [
    'target_version' => APP_VERSION,
    'git_commit' => $sha,
    'status' => 'PASS',
    'backup_id' => 'unit-test-backup',
    'backup_verified' => true,
    'manifest_verified' => true,
    'database_restore_verified' => true,
    'file_restore_verified' => true,
    'business_sample_verified' => true,
    'rpo_seconds_measured' => 5,
    'rpo_target_seconds' => 86400,
    'rpo_met' => true,
    'rto_seconds' => 10,
    'rto_target_seconds' => 14400,
    'rto_met' => true,
    'finished_at' => date(DATE_ATOM),
];

test('V217-D：恢复报告完整且 RPO/RTO 达标时 PASS', function () use ($validRestore, $sha): void {
    $context = ['target_version' => APP_VERSION, 'expected_sha' => $sha, 'now' => time(), 'max_age_seconds' => 86400];
    check(ReleaseIdentity::validateRestoreReport($validRestore, $context)['status'] === 'PASS', '合法恢复报告应 PASS');
});

test('V217-D：恢复失败标志、RPO/RTO 超标、历史报告、SHA 不符必须 FAIL', function () use ($validRestore, $sha): void {
    $context = ['target_version' => APP_VERSION, 'expected_sha' => $sha, 'now' => time(), 'max_age_seconds' => 86400];
    check(ReleaseIdentity::validateRestoreReport(null, $context)['status'] === 'FAIL', '缺报告应 FAIL');
    foreach (['backup_verified', 'manifest_verified', 'database_restore_verified', 'file_restore_verified', 'business_sample_verified'] as $flag) {
        $mutated = $validRestore;
        $mutated[$flag] = false;
        check(ReleaseIdentity::validateRestoreReport($mutated, $context)['status'] === 'FAIL', '缺少 ' . $flag . ' 应 FAIL');
    }
    $mutated = $validRestore;
    $mutated['rpo_seconds_measured'] = 90000;
    check(ReleaseIdentity::validateRestoreReport($mutated, $context)['status'] === 'FAIL', 'RPO 超标应 FAIL');
    $mutated = $validRestore;
    $mutated['rto_seconds'] = 20000;
    check(ReleaseIdentity::validateRestoreReport($mutated, $context)['status'] === 'FAIL', 'RTO 超标应 FAIL');
    $mutated = $validRestore;
    $mutated['finished_at'] = date(DATE_ATOM, time() - 10 * 86400);
    check(ReleaseIdentity::validateRestoreReport($mutated, $context)['status'] === 'FAIL', '历史报告应 FAIL');
    $mutated = $validRestore;
    $mutated['git_commit'] = str_repeat('b', 40);
    check(ReleaseIdentity::validateRestoreReport($mutated, $context)['status'] === 'FAIL', '源码身份不符应 FAIL');
});

$round1Id = EvidenceReport::newRoundId();
$round2Id = EvidenceReport::newRoundId();
$validLoad = [
    'version' => APP_VERSION,
    'target_version' => APP_VERSION,
    'git_commit' => $sha,
    'status' => 'PASS',
    'generated_at' => gmdate('c'),
    'tasks_per_round' => 1000,
    'workers_per_round' => 8,
    'requested_duration_seconds' => 1800,
    'actual_duration_seconds' => 1801,
    'all_invariants_ok' => true,
    'db_versions' => ['test-db'],
    'rounds' => [
        ['round' => 1, 'round_id' => $round1Id, 'exit_code' => 0, 'report' => ['round_id' => $round1Id, 'task_events' => ['completed' => 1000, 'failed' => 0]]],
        ['round' => 2, 'round_id' => $round2Id, 'exit_code' => 0, 'report' => ['round_id' => $round2Id, 'task_events' => ['completed' => 1000, 'failed' => 0]]],
    ],
    'worker_crash_injection' => [
        'crash_injection' => 'PASS',
        'identity_verified' => true,
        'pid_reuse_detected' => false,
        'worker_pid' => 12345,
        'process_exit_confirmed' => true,
        'lease_recovered' => true,
        'reclaimed_by_other_worker' => true,
        'terminal_state_verified' => true,
        'evidence' => ['lease_recovery' => ['final_invariants' => ['status' => 'PASS', 'reasons' => []]]],
    ],
    'totals' => ['completed' => 2000],
];

test('V217-B：容量报告含真实故障注入证据且轮次完整时 PASS', function () use ($validLoad, $sha): void {
    $context = ['target_version' => APP_VERSION, 'expected_sha' => $sha, 'crash_injection_required' => true];
    check(ReleaseIdentity::validateLoadReport($validLoad, $context)['status'] === 'PASS', '合法容量报告应 PASS');
    $off = $context;
    $off['crash_injection_required'] = false;
    $mutated = $validLoad;
    $mutated['worker_crash_injection']['crash_injection'] = 'NOT_RUN';
    check(ReleaseIdentity::validateLoadReport($mutated, $off)['status'] === 'PASS', '显式普通容量报告可不要求故障注入');
});

test('V217-B：故障注入失败、退出码非零、时长不足、不变量失败必须 FAIL', function () use ($validLoad, $sha): void {
    $context = ['target_version' => APP_VERSION, 'expected_sha' => $sha, 'crash_injection_required' => true];
    $mutated = $validLoad;
    $mutated['worker_crash_injection']['process_exit_confirmed'] = false;
    check(ReleaseIdentity::validateLoadReport($mutated, $context)['status'] === 'FAIL', '进程退出未确认应 FAIL');
    $mutated = $validLoad;
    $mutated['rounds'][1]['exit_code'] = 143;
    check(ReleaseIdentity::validateLoadReport($mutated, $context)['status'] === 'FAIL', '轮次退出码非零应 FAIL');
    $mutated = $validLoad;
    $mutated['actual_duration_seconds'] = 60;
    check(ReleaseIdentity::validateLoadReport($mutated, $context)['status'] === 'FAIL', '时长不足应 FAIL');
    $mutated = $validLoad;
    $mutated['all_invariants_ok'] = false;
    check(ReleaseIdentity::validateLoadReport($mutated, $context)['status'] === 'FAIL', '不变量失败应 FAIL');
    $mutated = $validLoad;
    $mutated['rounds'][0]['report'] = null;
    check(ReleaseIdentity::validateLoadReport($mutated, $context)['status'] === 'FAIL', '缺少轮次 JSON 报告应 FAIL');
});

test('V217-E：分层判定区分 GO / CONDITIONAL_GO / NO_GO', function (): void {
    $pass = static fn (): array => ['status' => 'PASS', 'detail' => 'ok'];
    $all = [
        'version_identity' => $pass(), 'source_identity' => $pass(), 'release_sha_binding' => $pass(), 'clean_worktree' => $pass(),
        'configuration_integrity' => $pass(), 'install_upgrade_scripts' => $pass(), 'migration_status' => $pass(),
        'security_scan' => $pass(), 'four_matrix_ci' => $pass(), 'capacity_long_running' => $pass(),
        'worker_crash_recovery' => $pass(), 'backup_restore' => $pass(), 'production_window' => $pass(),
    ];
    check(ReleaseIdentity::verdict($all)['verdict'] === 'GO', '全部通过应 GO');
    $conditional = $all;
    $conditional['production_window'] = ['status' => 'NOT_VERIFIED', 'detail' => '未执行'];
    $verdict = ReleaseIdentity::verdict($conditional);
    check($verdict['verdict'] === 'CONDITIONAL_GO', '生产窗口未执行应 CONDITIONAL_GO');
    check($verdict['production_ready'] === false, 'CONDITIONAL_GO 不得 production_ready=true');
    check($verdict['code_quality'] === 'PASS', '不应因生产窗口否定代码质量');
    $noGo = $all;
    $noGo['four_matrix_ci'] = ['status' => 'NOT_VERIFIED', 'detail' => '无证据'];
    check(ReleaseIdentity::verdict($noGo)['verdict'] === 'NO_GO', '四矩阵证据缺失应 NO_GO');
    $noGo = $all;
    $noGo['worker_crash_recovery'] = ['status' => 'FAIL', 'detail' => '注入失败'];
    check(ReleaseIdentity::verdict($noGo)['verdict'] === 'NO_GO', '故障注入失败应 NO_GO');
});

test('V217-B：进程身份无法确认时故障注入必须 FAIL，且不执行 kill', function () use ($fixtureRoot): void {
    $registry = $fixtureRoot . '/worker-registry.json';
    file_put_contents($registry, '{bad json');
    check(WorkerCrashInjection::readRegistry($registry) === [], '损坏的注册表应返回空数组');
    $fake = ['worker_id' => 'v214-load-3-round', 'pid' => 99999999, 'script' => '/no/such/workflow-load-worker.php', 'round_tag' => 'round'];
    check(WorkerCrashInjection::verifyIdentity($fake, '/no/such/workflow-load-worker.php', 'round') === false, '无效进程身份不得确认');
    $result = WorkerCrashInjection::signalAndWait($fake, '/no/such/workflow-load-worker.php', 'round', 1);
    check($result['status'] === 'FAIL', '身份不可信时注入结果必须 FAIL');
    check(($result['signal_sent'] ?? true) === false, '身份不可信时不得发送信号');
});
