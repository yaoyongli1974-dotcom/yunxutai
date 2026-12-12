<?php
declare(strict_types=1);

namespace App\Release;

/**
 * v2.1.7：发布身份与证据的可测试校验内核。
 *
 * 本类只读取真实源码/报告并给出判定，不写报告、不创建 Tag、不修改任何业务数据。
 * 所有判定均以证据事实为准：缺失证据返回 NOT_VERIFIED/FAIL，绝不转换为 PASS。
 */
final class ReleaseIdentity
{
    public const TARGET_VERSION_PATTERN = '/^v\d+\.\d+\.\d+$/';
    public const SUPPORTED_EVIDENCE_SCHEMA = 1;

    /** @return array<string,mixed> */
    public static function versionSources(string $basePath): array
    {
        $bootstrap = (string) @file_get_contents(rtrim($basePath, '/') . '/app/bootstrap.php');
        $config = (string) @file_get_contents(rtrim($basePath, '/') . '/config/config.php');
        $envExample = (string) @file_get_contents(rtrim($basePath, '/') . '/.env.example');
        preg_match("/const APP_VERSION = '([^']+)'/", $bootstrap, $m1);
        preg_match("/'version'\s*=>\s*getenv\('APP_VERSION'\)\s*\?:\s*'([^']+)'/", $config, $m2);
        preg_match('/^APP_VERSION=(.+)$/m', $envExample, $m3);
        $envValue = getenv('APP_VERSION');
        $runtimeOverride = $envValue === false ? '' : trim($envValue);
        $sources = [
            'bootstrap' => $m1[1] ?? '',
            'config_default' => $m2[1] ?? '',
            'env_example' => trim($m3[1] ?? ''),
        ];
        $values = array_values($sources);
        return [
            'sources' => $sources,
            'runtime_override' => $runtimeOverride,
            'all_present' => count(array_filter($values, static fn (string $v): bool => $v !== '')) === count($values),
            'all_equal' => count(array_unique($values)) === 1 && $values[0] !== '',
        ];
    }

    /** @param array<string,mixed> $sourcesResult */
    public static function validateVersion(string $expectVersion, array $sourcesResult): array
    {
        $reasons = [];
        if (preg_match(self::TARGET_VERSION_PATTERN, $expectVersion) !== 1) {
            $reasons[] = '缺少合法的 --expect-version（格式 v主.次.修订）';
        }
        if (($sourcesResult['all_present'] ?? false) !== true) {
            $reasons[] = '存在缺失的版本来源';
        }
        if (($sourcesResult['all_equal'] ?? false) !== true) {
            $reasons[] = '三个版本来源不一致';
        }
        foreach ((array) ($sourcesResult['sources'] ?? []) as $name => $value) {
            if (preg_match(self::TARGET_VERSION_PATTERN, (string) $value) !== 1) {
                $reasons[] = '版本来源 ' . $name . ' 格式非法：' . var_export($value, true);
            }
            if ($expectVersion !== '' && (string) $value !== $expectVersion) {
                $reasons[] = '版本来源 ' . $name . ' 与目标版本不一致：' . var_export($value, true);
            }
        }
        $override = (string) ($sourcesResult['runtime_override'] ?? '');
        if ($override !== '') {
            if (preg_match(self::TARGET_VERSION_PATTERN, $override) !== 1) {
                $reasons[] = '运行时 APP_VERSION 覆盖值格式非法：' . var_export($override, true);
            } elseif ($expectVersion !== '' && $override !== $expectVersion) {
                $reasons[] = '运行时 APP_VERSION 覆盖值与目标版本冲突：' . $override;
            }
        }
        return [
            'status' => $reasons === [] ? 'PASS' : 'FAIL',
            'reasons' => $reasons,
            'detail' => '版本来源：' . implode(' / ', array_map('strval', (array) ($sourcesResult['sources'] ?? [])))
                . '，目标：' . ($expectVersion === '' ? '(未传入)' : $expectVersion)
                . '，运行时覆盖：' . ($override === '' ? '(未设置)' : $override),
        ];
    }

    /** @return array{git_commit:?string,git_branch:string,worktree_clean:bool,detail:string} */
    public static function gitIdentity(string $repo): array
    {
        $run = static function (array $args) use ($repo): array {
            $cmd = array_merge(['git', '-C', $repo], $args);
            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open($cmd, $descriptors, $pipes);
            if (!is_resource($process)) {
                return ['code' => 1, 'out' => ''];
            }
            $out = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return ['code' => proc_close($process), 'out' => trim($out)];
        };
        $shaResult = $run(['rev-parse', 'HEAD']);
        $branchResult = $run(['rev-parse', '--abbrev-ref', 'HEAD']);
        $statusResult = $run(['status', '--porcelain']);
        $sha = $shaResult['code'] === 0 && preg_match('/^[0-9a-f]{40}$/', $shaResult['out']) === 1
            ? $shaResult['out'] : null;
        $clean = $statusResult['code'] === 0 && $statusResult['out'] === '';
        $branch = $branchResult['code'] === 0 ? $branchResult['out'] : '';
        // GitHub Actions 的 tag/PR 检出通常是 detached HEAD；证据记录的是完整 GITHUB_REF，
        // 此处优先采用同一来源，避免发布门禁把 refs/tags/* 与 HEAD 误判为分支不一致。
        $githubRef = (string) (getenv('GITHUB_REF') ?: '');
        if ($githubRef !== '' && preg_match('#^refs/(heads|tags)/.+#', $githubRef) === 1) {
            $branch = $githubRef;
        }
        return [
            'git_commit' => $sha,
            'git_branch' => $branch,
            'worktree_clean' => $clean,
            'detail' => 'HEAD=' . ($sha ?? '不可读取')
                . '，分支=' . ($branch !== '' ? $branch : '不可读取')
                . '，工作区=' . ($clean ? '干净' : '存在未提交修改'),
        ];
    }

    /**
     * @param array<string,mixed> $context target_version, expected_sha, expected_run_id,
     *        expected_repository, expected_workflow, expected_branch, now, max_age_seconds
     */
    public static function validateFourMatrix(string $evidenceDir, array $context): array
    {
        $required = [
            '8.4|mysql:8.4' => 'php84-mysql84',
            '8.5|mysql:8.4' => 'php85-mysql84',
            '8.4|mariadb:11' => 'php84-mariadb11',
            '8.5|mariadb:11' => 'php85-mariadb11',
        ];
        $reasons = [];
        $matrices = [];
        if (!is_dir($evidenceDir)) {
            return ['status' => 'FAIL', 'detail' => '证据目录不存在：' . $evidenceDir, 'matrices' => [], 'reasons' => ['证据目录不存在']];
        }
        $files = glob($evidenceDir . '/evidence-tests-*.json') ?: [];
        $byKey = [];
        foreach ($files as $file) {
            $raw = @file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data)) {
                $reasons[] = basename($file) . '：JSON 无法解析';
                continue;
            }
            $key = (string) ($data['matrix']['php'] ?? '') . '|' . (string) ($data['matrix']['database_image'] ?? '');
            if (isset($byKey[$key])) {
                $reasons[] = '矩阵 ' . $key . ' 存在重复证据（' . basename($file) . '）';
                continue;
            }
            $byKey[$key] = ['file' => $file, 'data' => $data];
        }
        $now = (int) ($context['now'] ?? time());
        $maxAge = (int) ($context['max_age_seconds'] ?? 86400);
        $target = (string) ($context['target_version'] ?? '');
        $sha = (string) ($context['expected_sha'] ?? '');
        $runId = (string) ($context['expected_run_id'] ?? '');
        $attempt = (string) ($context['expected_run_attempt'] ?? '');
        // GitHub Actions 里 GITHUB_REF=refs/heads/main，而证据写入 GITHUB_REF_NAME=main；
        // 发布分支比较必须先把两者归一化为短名，否则同一分支会被误判不符。
        $shortRef = static function (string $ref): string {
            $normalized = preg_replace('#^refs/(heads|tags)/#', '', $ref);
            return is_string($normalized) ? $normalized : $ref;
        };
        $expectedBranch = $shortRef((string) ($context['expected_branch'] ?? ''));
        $seenSha = [];
        $seenRun = [];
        $seenAttempt = [];
        $seenEvidenceNames = [];
        foreach ($required as $key => $expectedName) {
            if (!isset($byKey[$key])) {
                $reasons[] = '缺少矩阵证据：' . $key;
                $matrices[$key] = 'MISSING';
                continue;
            }
            /** @var array{file:string,data:array<string,mixed>} $entry */
            $entry = $byKey[$key];
            $data = $entry['data'];
            $matrixReasons = [];
            if ((int) ($data['schema_version'] ?? 0) !== self::SUPPORTED_EVIDENCE_SCHEMA) {
                $matrixReasons[] = 'schema_version 不受支持';
            }
            if (($data['self_test'] ?? false) === true) {
                $matrixReasons[] = '自测夹具不得作为真实 CI 证据';
            }
            if ((string) ($data['version'] ?? '') !== $target || (string) ($data['target_version'] ?? '') !== $target) {
                $matrixReasons[] = 'version / target_version 不符';
            }
            if (basename($entry['file']) !== 'evidence-tests-' . $expectedName . '.json'
                || (string) ($data['matrix']['evidence_name'] ?? '') !== $expectedName) {
                $matrixReasons[] = '证据文件名或 evidence_name 与矩阵身份不符';
            }
            if (isset($seenEvidenceNames[$expectedName])) {
                $matrixReasons[] = '证据名称重复';
            }
            $seenEvidenceNames[$expectedName] = true;
            $evidenceFailures = $data['failure_reasons'] ?? null;
            if (is_array($evidenceFailures) && $evidenceFailures !== []) {
                $matrixReasons[] = '证据携带失败原因却标记为通过';
            }
            $evidenceSha = (string) ($data['git_commit'] ?? '');
            if ($sha !== '' && $evidenceSha !== $sha) {
                $matrixReasons[] = 'git_commit 与当前源码不一致';
            }
            if (preg_match('/^[0-9a-f]{40}$/', $evidenceSha) !== 1) {
                $matrixReasons[] = 'git_commit 不是完整 SHA';
            }
            $seenSha[$evidenceSha] = true;
            $gh = is_array($data['github'] ?? null) ? $data['github'] : [];
            $evidenceRun = (string) ($gh['run_id'] ?? '');
            $evidenceAttempt = (string) ($gh['run_attempt'] ?? '');
            if ($evidenceRun === '' || (string) ($gh['job_id'] ?? '') === ''
                || (string) ($gh['repository'] ?? '') === '' || (string) ($gh['workflow'] ?? '') === ''
                || preg_match('/^\d+$/', $evidenceAttempt) !== 1) {
                $matrixReasons[] = '缺少真实 Run ID / Run Attempt / Job ID / 仓库 / 工作流';
            }
            if ($runId !== '' && $evidenceRun !== $runId) {
                $matrixReasons[] = 'run_id 不属于当前发布运行';
            }
            if ($attempt !== '' && $evidenceAttempt !== $attempt) {
                $matrixReasons[] = 'run_attempt 不属于当前发布运行';
            }
            $evidenceGhSha = strtolower((string) ($gh['sha'] ?? ''));
            if ($evidenceGhSha === '' || $evidenceGhSha !== strtolower($evidenceSha)) {
                $matrixReasons[] = 'github.sha 与 git_commit 不一致或缺失';
            }
            if ($sha !== '' && $evidenceGhSha !== strtolower($sha)) {
                $matrixReasons[] = 'github.sha 与发布 SHA 不一致';
            }
            if ($expectedBranch !== '' && $shortRef((string) ($data['branch'] ?? '')) !== $expectedBranch) {
                $matrixReasons[] = '证据 branch 与发布分支不符';
            }
            $runtime = is_array($data['runtime'] ?? null) ? $data['runtime'] : [];
            if (!str_starts_with((string) ($runtime['php_version'] ?? ''), (string) ($data['matrix']['php'] ?? 'x'))) {
                $matrixReasons[] = '运行时 PHP 版本与矩阵声明不符';
            }
            $seenRun[$evidenceRun] = true;
            $seenAttempt[$evidenceAttempt] = true;
            if ((string) ($context['expected_repository'] ?? '') !== ''
                && (string) ($gh['repository'] ?? '') !== (string) $context['expected_repository']) {
                $matrixReasons[] = '仓库不符';
            }
            if ((string) ($context['expected_workflow'] ?? '') !== ''
                && (string) ($gh['workflow'] ?? '') !== (string) $context['expected_workflow']) {
                $matrixReasons[] = '工作流不符';
            }
            if ($expectedBranch !== ''
                && !str_contains($shortRef((string) ($gh['ref'] ?? '')), $expectedBranch)) {
                $matrixReasons[] = '证据来自其他分支';
            }
            $integration = is_array($data['integration'] ?? null) ? $data['integration'] : [];
            if ((int) ($integration['failed'] ?? -1) !== 0) {
                $matrixReasons[] = '集成测试 failed 不为 0';
            }
            if ((int) ($integration['passed'] ?? 0) <= 0) {
                $matrixReasons[] = '集成测试通过数为 0';
            }
            if (!array_key_exists('skipped', $integration) || (int) ($integration['skipped'] ?? -1) !== 0) {
                $matrixReasons[] = 'skipped 未记录或必需测试被跳过';
            }
            if (($integration['required_markers_ok'] ?? false) !== true) {
                $matrixReasons[] = '必需测试标记缺失';
            }
            $migration = is_array($data['migration'] ?? null) ? $data['migration'] : [];
            if (($migration['status'] ?? null) !== 'PASS' || (int) ($migration['exit_code'] ?? -1) !== 0) {
                $matrixReasons[] = '迁移检查失败';
            }
            $doctor = is_array($data['doctor'] ?? null) ? $data['doctor'] : [];
            if ((int) ($doctor['exit_code'] ?? -1) !== 0) {
                $matrixReasons[] = 'Doctor 检查失败';
            }
            $generatedAt = strtotime((string) ($data['generated_at'] ?? ''));
            if ($generatedAt === false || $generatedAt > $now + 300 || $generatedAt < $now - $maxAge) {
                $matrixReasons[] = '证据生成时间超出新鲜度阈值（' . $maxAge . ' 秒）';
            }
            if (($data['status'] ?? null) !== 'PASS') {
                $matrixReasons[] = '证据自身状态非 PASS';
            }
            $matrices[$key] = $matrixReasons === [] ? 'PASS' : 'FAIL';
            foreach ($matrixReasons as $reason) {
                $reasons[] = $key . '：' . $reason;
            }
        }
        if (count($seenSha) > 1) {
            $reasons[] = '四份证据来自不同 git_commit';
        }
        if (count($seenRun) > 1) {
            $reasons[] = '四份证据来自不同 Run ID';
        }
        if (count($seenAttempt) > 1) {
            $reasons[] = '四份证据来自不同 run_attempt';
        }
        if ($runId !== '' && count($seenRun) === 1 && !isset($seenRun[$runId])) {
            $reasons[] = '证据不属于当前 Run';
        }
        return [
            'status' => $reasons === [] ? 'PASS' : 'FAIL',
            'detail' => '矩阵：' . json_encode($matrices, JSON_UNESCAPED_UNICODE),
            'matrices' => $matrices,
            'reasons' => $reasons,
        ];
    }

    /** @param array<string,mixed> $context */
    public static function validateRestoreReport(?array $report, array $context): array
    {
        $reasons = [];
        if ($report === null) {
            return ['status' => 'FAIL', 'detail' => '缺少恢复演练报告', 'reasons' => ['报告不存在或 JSON 非法']];
        }
        if ((string) ($report['target_version'] ?? ($report['version'] ?? '')) !== (string) ($context['target_version'] ?? '')) {
            $reasons[] = '报告版本与目标版本不符';
        }
        $sha = (string) ($report['git_commit'] ?? '');
        if ($sha === '' || ((string) ($context['expected_sha'] ?? '') !== '' && $sha !== (string) $context['expected_sha'])) {
            $reasons[] = '报告 git_commit 缺失或与当前源码不一致';
        }
        if (($report['status'] ?? null) !== 'PASS') {
            $reasons[] = '恢复演练状态非 PASS';
        }
        foreach (['backup_verified', 'manifest_verified', 'database_restore_verified', 'file_restore_verified', 'business_sample_verified'] as $flag) {
            if (($report[$flag] ?? false) !== true) {
                $reasons[] = '缺少验证证据：' . $flag;
            }
        }
        if ((string) ($report['backup_id'] ?? '') === '') {
            $reasons[] = '缺少真实 backup_id';
        }
        $rpoMeasured = $report['rpo_seconds_measured'] ?? null;
        $rto = $report['rto_seconds'] ?? null;
        $rpoTarget = $report['rpo_target_seconds'] ?? null;
        $rtoTarget = $report['rto_target_seconds'] ?? null;
        if (!is_numeric($rpoMeasured) || !is_numeric($rto) || !is_numeric($rpoTarget) || !is_numeric($rtoTarget)) {
            $reasons[] = 'RPO/RTO 实测或目标值不可计算';
        } else {
            if ((float) $rpoMeasured < 0 || (float) $rpoMeasured > (float) $rpoTarget || ($report['rpo_met'] ?? false) !== true) {
                $reasons[] = 'RPO 未达标或实测值无效';
            }
            if ((float) $rto < 0 || (float) $rto > (float) $rtoTarget || ($report['rto_met'] ?? false) !== true) {
                $reasons[] = 'RTO 未达标或实测值无效';
            }
        }
        $finished = strtotime((string) ($report['finished_at'] ?? ''));
        $now = (int) ($context['now'] ?? time());
        $maxAge = (int) ($context['max_age_seconds'] ?? 86400);
        if ($finished === false || $finished < $now - $maxAge || $finished > $now + 300) {
            $reasons[] = '报告时间超出有效期（历史报告不可复用）';
        }
        return [
            'status' => $reasons === [] ? 'PASS' : 'FAIL',
            'detail' => $reasons === []
                ? 'RPO ' . var_export($rpoMeasured, true) . ' / ' . var_export($rpoTarget, true)
                    . ' 秒，RTO ' . var_export($rto, true) . ' / ' . var_export($rtoTarget, true) . ' 秒'
                : implode('；', $reasons),
            'reasons' => $reasons,
        ];
    }

    /** @param array<string,mixed> $context */
    public static function validateLoadReport(?array $report, array $context): array
    {
        $reasons = [];
        if ($report === null) {
            return ['status' => 'FAIL', 'detail' => '缺少长时间容量报告', 'reasons' => ['报告不存在或 JSON 非法']];
        }
        if (($report['status'] ?? null) !== 'PASS') {
            $reasons[] = '容量报告状态非 PASS';
        }
        if ((string) ($report['target_version'] ?? ($report['version'] ?? '')) !== (string) ($context['target_version'] ?? '')) {
            $reasons[] = '容量报告版本与目标版本不符';
        }
        $sha = (string) ($report['git_commit'] ?? '');
        if ($sha === '' || ((string) ($context['expected_sha'] ?? '') !== '' && $sha !== (string) $context['expected_sha'])) {
            $reasons[] = '容量报告 git_commit 缺失或与当前源码不一致';
        } elseif (preg_match('/^[0-9a-f]{40}$/i', $sha) !== 1) {
            $reasons[] = '容量报告 git_commit 不是完整 40 位 SHA';
        }
        // v2.7.1：报告必须绑定同一次 CI 运行，并处于有效期内，历史报告不得复用。
        $expectedRunId = (string) ($context['expected_run_id'] ?? '');
        if ($expectedRunId !== '' && (string) ($report['run_id'] ?? '') !== $expectedRunId) {
            $reasons[] = '容量报告 run_id 与当前 CI 运行不一致';
        }
        $generated = strtotime((string) ($report['generated_at'] ?? ''));
        $now = (int) ($context['now'] ?? time());
        $maxAge = (int) ($context['max_age_seconds'] ?? 86400);
        if ($generated === false || $generated < $now - $maxAge || $generated > $now + 300) {
            $reasons[] = '容量报告时间超出有效期（历史报告不可复用）';
        }
        if ((int) ($report['tasks_per_round'] ?? 0) < 1000) {
            $reasons[] = '任务数不足 1000';
        }
        if ((int) ($report['workers_per_round'] ?? 0) < 8) {
            $reasons[] = 'Worker 数不足 8';
        }
        if ((int) ($report['actual_duration_seconds'] ?? 0) < (int) ($report['requested_duration_seconds'] ?? 1800)) {
            $reasons[] = '实际运行时间未达到指定时长';
        }
        if (($report['all_invariants_ok'] ?? false) !== true) {
            $reasons[] = '状态机不变量失败';
        }
        $dbVersions = $report['db_versions'] ?? null;
        if (!is_array($dbVersions) || $dbVersions === []) {
            $reasons[] = '缺少数据库版本信息';
        }
        $rounds = is_array($report['rounds'] ?? null) ? $report['rounds'] : [];
        if (count($rounds) < 2) {
            $reasons[] = '有效轮次少于 2';
        }
        $seenRoundIds = [];
        foreach ($rounds as $index => $round) {
            if (!is_array($round)) {
                $reasons[] = '第 ' . $index . ' 轮报告结构无效';
                continue;
            }
            if ((int) ($round['exit_code'] ?? -1) !== 0) {
                $reasons[] = '第 ' . ($round['round'] ?? $index) . ' 轮退出码非 0';
            }
            if (!is_array($round['report'] ?? null)) {
                $reasons[] = '第 ' . ($round['round'] ?? $index) . ' 轮缺少有效 JSON 报告';
                continue;
            }
            if (!isset($round['report']['task_events']['completed'], $round['report']['task_events']['failed'])) {
                $reasons[] = '第 ' . ($round['round'] ?? $index) . ' 轮任务事件统计不完整';
            }
            $roundId = (string) ($round['round_id'] ?? '');
            if (!EvidenceReport::isUuid($roundId) || isset($seenRoundIds[$roundId])) {
                $reasons[] = '第 ' . ($round['round'] ?? $index) . ' 轮 round_id 缺失或重复';
            }
            $seenRoundIds[$roundId] = true;
            if ((string) ($round['report']['round_id'] ?? '') !== $roundId) {
                $reasons[] = '第 ' . ($round['round'] ?? $index) . ' 轮报告 round_id 不一致';
            }
        }
        $crash = is_array($report['worker_crash_injection'] ?? null) ? $report['worker_crash_injection'] : [];
        $crashRequired = (bool) ($context['crash_injection_required'] ?? true);
        if ($crashRequired) {
            if (($crash['crash_injection'] ?? null) !== 'PASS') {
                $reasons[] = 'Worker 故障注入未通过';
            }
            foreach (['process_exit_confirmed', 'lease_recovered', 'reclaimed_by_other_worker', 'terminal_state_verified',
                'identity_verified'] as $flag) {
                if (($crash[$flag] ?? false) !== true) {
                    $reasons[] = '故障注入证据缺失：' . $flag;
                }
            }
            if (($crash['pid_reuse_detected'] ?? false) === true) {
                $reasons[] = '故障注入检测到 PID 复用';
            }
            $recovery = is_array($crash['evidence']['lease_recovery'] ?? null) ? $crash['evidence']['lease_recovery'] : [];
            $final = is_array($recovery['final_invariants'] ?? null) ? $recovery['final_invariants'] : null;
            if ($final === null || ($final['status'] ?? '') !== 'PASS') {
                $reasons[] = '崩溃恢复终态一致性未验证';
            }
        }
        return [
            'status' => $reasons === [] ? 'PASS' : 'FAIL',
            'detail' => $reasons === []
                ? '完成 ' . ($report['totals']['completed'] ?? 'n/a') . '，实际 ' . ($report['actual_duration_seconds'] ?? 'n/a') . ' 秒'
                : implode('；', $reasons),
            'reasons' => $reasons,
        ];
    }

    /**
     * @param array<string,array{status:string,detail:string}> $checks
     * @return array{verdict:string,code_quality:string,capacity_validation:string,ci_matrix_validation:string,backup_restore:string,production_ready:bool}
     */
    public static function verdict(array $checks): array
    {
        $blocking = ['version_identity', 'source_identity', 'release_sha_binding', 'clean_worktree', 'migration_status',
            'four_matrix_ci', 'capacity_long_running', 'worker_crash_recovery', 'backup_restore'];
        $quality = ['version_identity', 'source_identity', 'clean_worktree', 'configuration_integrity',
            'install_upgrade_scripts', 'migration_status', 'security_scan'];
        $failedBlocking = false;
        foreach ($blocking as $name) {
            $status = (string) ($checks[$name]['status'] ?? 'NOT_VERIFIED');
            // 阻断项只接受 PASS：FAIL / NOT_VERIFIED / SKIPPED 等任何非 PASS 状态都不得放行。
            if ($status !== 'PASS') {
                $failedBlocking = true;
            }
        }
        $qualityStatus = 'PASS';
        foreach ($quality as $name) {
            $status = (string) ($checks[$name]['status'] ?? 'NOT_VERIFIED');
            if ($status === 'FAIL') {
                $qualityStatus = 'FAIL';
            }
        }
        $capacity = self::groupStatus([$checks['capacity_long_running']['status'] ?? 'NOT_VERIFIED',
            $checks['worker_crash_recovery']['status'] ?? 'NOT_VERIFIED']);
        $ci = (string) ($checks['four_matrix_ci']['status'] ?? 'NOT_VERIFIED');
        $backup = (string) ($checks['backup_restore']['status'] ?? 'NOT_VERIFIED');
        // v2.1.8 后续专项：审批/演练拆分为独立状态。旧调用方只给 production_window 时保持原语义。
        $productionKeys = ['change_request', 'production_window', 'drill_evidence'];
        $present = array_intersect_key($checks, array_flip($productionKeys));
        if ($present === []) {
            $present = ['production_window' => $checks['production_window'] ?? ['status' => 'NOT_VERIFIED']];
        }
        if (isset($checks['production_preflight'])) {
            $present['production_preflight'] = $checks['production_preflight'];
        }
        $productionFailed = false;
        $productionMissing = false;
        foreach ($present as $item) {
            $status = (string) $item['status'];
            if ($status === 'FAIL') {
                $productionFailed = true;
            }
            if ($status !== 'PASS') {
                $productionMissing = true;
            }
        }
        $verdict = ($failedBlocking || $productionFailed) ? 'NO_GO'
            : ($productionMissing ? 'CONDITIONAL_GO' : 'GO');
        return [
            'verdict' => $verdict,
            'code_quality' => $qualityStatus,
            'capacity_validation' => $capacity,
            'ci_matrix_validation' => $ci,
            'backup_restore' => $backup,
            'production_ready' => self::authorizesProduction($verdict),
        ];
    }

    /** 下游脚本唯一可用的生产放行判定入口：只有完整 GO 返回 true。 */
    public static function authorizesProduction(string $verdict): bool
    {
        return $verdict === 'GO';
    }

    /** @param list<string> $statuses */
    private static function groupStatus(array $statuses): string
    {
        if (in_array('FAIL', $statuses, true)) {
            return 'FAIL';
        }
        if (in_array('NOT_VERIFIED', $statuses, true) || in_array('SKIPPED', $statuses, true)) {
            return 'NOT_VERIFIED';
        }
        return 'PASS';
    }
}
