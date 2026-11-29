#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 H：发布门禁核验。
 *
 * 只接受本次运行的证据（CI 证据文件、恢复演练报告、容量报告、显式运维确认）。
 * 缺少任何证据即 FAIL；本脚本绝不创建 Tag/Release，也不回写历史报告。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['evidence-dir::', 'load-report::', 'restore-report::', 'expect-version::', 'out::']);
$evidenceDir = (string) ($options['evidence-dir'] ?? 'storage/logs/ci');
$loadReport = (string) ($options['load-report'] ?? '');
if ($loadReport === '') {
    $loadReport = (string) (getenv('LOAD_REPORT') ?: 'storage/logs/v216/long-running-v216-long/long-running-report.json');
}
$restoreReport = (string) ($options['restore-report'] ?? '');
if ($restoreReport === '') {
    $restoreReport = (string) (getenv('RESTORE_REPORT') ?: '');
}
$expectVersion = (string) ($options['expect-version'] ?? '');
$out = (string) ($options['out'] ?? 'storage/logs/v216/release-gate.json');

/** @return array<string,mixed> */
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

$checks = [];
$add = static function (string $name, bool $ok, string $detail) use (&$checks): void {
    $checks[$name] = ['status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
};

// 1. 版本号一致性（不做未经授权的正式版本发布）
$bootstrap = (string) file_get_contents(BASE_PATH . '/app/bootstrap.php');
$config = (string) file_get_contents(BASE_PATH . '/config/config.php');
$envExample = (string) file_get_contents(BASE_PATH . '/.env.example');
preg_match("/const APP_VERSION = '([^']+)'/", $bootstrap, $m1);
preg_match("/'version'\s*=>\s*getenv\('APP_VERSION'\)\s*\?:\s*'([^']+)'/", $config, $m2);
preg_match('/^APP_VERSION=(.+)$/m', $envExample, $m3);
$versions = array_values(array_unique([$m1[1] ?? '', $m2[1] ?? '', trim($m3[1] ?? '')]));
$versionOk = count($versions) === 1 && $versions[0] !== '';
if ($expectVersion !== '') {
    $versionOk = $versionOk && $versions[0] === $expectVersion;
}
$add('version_consistency', $versionOk, '版本来源：' . implode(' / ', $versions) . ($expectVersion !== '' ? '，期望 ' . $expectVersion : ''));

// 2. Git 工作区干净
$gitLines = [];
exec('git -C ' . escapeshellarg(BASE_PATH) . ' status --porcelain', $gitLines, $gitCode);
$add('clean_worktree', $gitCode === 0 && $gitLines === [], $gitLines === [] ? '无未提交改动' : implode('; ', array_slice($gitLines, 0, 8)));

// 3. 配置模板与安装/升级脚本可解析
$templateFiles = ['.env.example', 'deploy/php.ini', 'deploy/nginx.conf', 'deploy/ai-workflow-worker.service', 'database/schema.sql'];
$missingTemplates = array_values(array_filter($templateFiles, static fn (string $f): bool => !is_file(BASE_PATH . '/' . $f)));
$add('config_templates', $missingTemplates === [], $missingTemplates === [] ? '配置模板齐全' : '缺少：' . implode(', ', $missingTemplates));
$lintFailures = [];
foreach (['bin/install.php', 'bin/migrate-v2.php', 'bin/migrate.php', 'bin/backup.php', 'bin/restore-drill.php'] as $script) {
    $result = runGateCommand([PHP_BINARY, '-l', BASE_PATH . '/' . $script]);
    if ($result['code'] !== 0) {
        $lintFailures[] = $script;
    }
}
$add('install_upgrade_scripts', $lintFailures === [], $lintFailures === [] ? '安装/升级/灾备脚本语法通过' : '语法失败：' . implode(', ', $lintFailures));

// 4. 迁移状态与回滚策略
$migration = runGateCommand([PHP_BINARY, BASE_PATH . '/bin/migrate-v2.php', '--status']);
$migrationOk = $migration['code'] === 0
    && stripos($migration['out'], 'pending') === false
    && stripos($migration['out'], 'missing') === false;
$add('migration_status', $migrationOk, $migrationOk ? '无 pending/missing' : trim($migration['out']));
$rollbackDoc = (string) (@file_get_contents(BASE_PATH . '/docs/development/v2.1.6/09_DATABASE_MIGRATION_AUDIT.md') ?: '');
$add('rollback_strategy', str_contains($rollbackDoc, '回滚'), str_contains($rollbackDoc, '回滚') ? '迁移审查含回滚策略' : '缺少回滚策略说明');

// 5. 安全扫描
$secretScan = runGateCommand(['bash', BASE_PATH . '/bin/secret-scan.sh']);
$add('secret_scan', $secretScan['code'] === 0, trim($secretScan['out']));
$gitleaksRunId = (string) (getenv('GITLEAKS_RUN_ID') ?: '');
$add('gitleaks_evidence', $gitleaksRunId !== '', $gitleaksRunId !== '' ? 'Gitleaks Run ID 已提供：' . $gitleaksRunId : '缺少本次 Gitleaks Run ID，禁止将 skipped 记为 PASS');

// 6. 四矩阵真实证据
$evidenceFull = str_starts_with($evidenceDir, '/') ? $evidenceDir : BASE_PATH . '/' . $evidenceDir;
$required = [
    '8.4|mysql:8.4', '8.5|mysql:8.4', '8.4|mariadb:11', '8.5|mariadb:11',
];
$matrixDetails = [];
$matrixOk = is_dir($evidenceFull);
if ($matrixOk) {
    foreach (glob($evidenceFull . '/evidence-tests-*.json') ?: [] as $file) {
        $data = readJson($file);
        if ($data === null) {
            continue;
        }
        $key = (string) ($data['matrix']['php'] ?? '') . '|' . (string) ($data['matrix']['database_image'] ?? '');
        $ok = ($data['integration']['failed'] ?? null) === 0 && (int) ($data['integration']['passed'] ?? 0) > 0;
        $matrixDetails[$key] = $ok ? 'PASS' : 'FAIL';
    }
    foreach ($required as $key) {
        if (($matrixDetails[$key] ?? null) !== 'PASS') {
            $matrixOk = false;
        }
    }
    foreach (glob($evidenceFull . '/doctor-exit-*.txt') ?: [] as $file) {
        if (trim((string) file_get_contents($file)) !== '0') {
            $matrixOk = false;
            $matrixDetails[basename($file)] = 'FAIL';
        }
    }
}
$add('four_matrix_ci', $matrixOk, '矩阵证据：' . ($matrixDetails === [] ? '无' : json_encode($matrixDetails, JSON_UNESCAPED_UNICODE)));

// 7. 灾备证据
$restore = $restoreReport === '' ? null : readJson($restoreReport);
$restoreOk = $restore !== null
    && ($restore['status'] ?? null) === 'PASS'
    && ($restore['rpo_met'] ?? false) === true
    && ($restore['rto_met'] ?? false) === true;
$add('restore_drill', $restoreOk, $restoreOk
    ? 'RPO ' . var_export($restore['rpo_seconds_measured'], true) . ' 秒 / RTO ' . var_export($restore['rto_seconds'], true) . ' 秒'
    : '缺少本次 PASS 且 RPO/RTO 达标的恢复演练报告');

// 8. 容量证据
$load = readJson($loadReport);
$loadOk = $load !== null
    && ($load['status'] ?? null) === 'PASS'
    && (int) ($load['tasks_per_round'] ?? 0) >= 1000
    && (int) ($load['workers_per_round'] ?? 0) >= 8
    && (int) ($load['actual_duration_seconds'] ?? 0) >= 1800
    && ($load['all_invariants_ok'] ?? false) === true;
$add('capacity_1000_8_30min', $loadOk, $loadOk
    ? '完成 ' . ($load['totals']['completed'] ?? 'n/a') . ' 个任务，实际 ' . ($load['actual_duration_seconds'] ?? 'n/a') . ' 秒'
    : '缺少 1000 任务 / 8 Worker / 1800 秒 PASS 报告');

// 9. 生产窗口确认（禁止用本地证据替代）
$productionAt = (string) (getenv('PRODUCTION_DRILL_AT') ?: '');
$productionId = (string) (getenv('PRODUCTION_CHANGE_ID') ?: '');
$add('production_window', $productionAt !== '' && $productionId !== '',
    $productionAt !== '' && $productionId !== '' ? '运维确认：' . $productionId . ' @ ' . $productionAt : '缺少生产/预发窗口演练时间与变更单号');

$summary = [
    'tool' => 'bin/release-gate.php',
    'generated_at' => date(DATE_ATOM),
    'app_version' => APP_VERSION,
    'github_run_id' => (string) (getenv('GITHUB_RUN_ID') ?: ''),
    'checks' => $checks,
    'verdict' => in_array('FAIL', array_column($checks, 'status'), true) ? 'NO-GO' : 'GO',
    'note' => '本脚本只输出门禁结论，不创建 Tag/Release；生产窗口与真实 Provider 对账仍需运维确认。',
];
$fullOut = str_starts_with($out, '/') ? $out : BASE_PATH . '/' . $out;
$dir = dirname($fullOut);
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "无法创建报告目录\n");
    exit(1);
}
file_put_contents($fullOut, (string) json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
printf("发布门禁：%s，报告：%s\n", $summary['verdict'], $out);
exit($summary['verdict'] === 'GO' ? 0 : 1);
