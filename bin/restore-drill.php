#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.3 灾备恢复演练（真实恢复到隔离数据库 + 隔离文件目录）。
 *
 * 与 bin/restore-check.php 不同：本命令不是"检查通过即算恢复"，而是实际创建隔离数据库、
 * 导入 SQL、解密恢复文件、校验文件哈希、执行 Doctor 与只读业务抽查，并输出可复核报告。
 *
 * 安全约束：
 *  - 目标数据库名必须包含 restore_drill，且不得等于当前配置数据库；
 *  - 恢复目录必须位于系统临时目录或独立的 restore-drill 子目录，不得覆盖生产上传/核验目录；
 *  - 只读取备份目录，从不修改生产备份；不做生产 DROP/TRUNCATE；
 *  - 密钥只从 BACKUP_ENCRYPTION_KEY 读取，任何敏感内容不写入日志或报告。
 *
 * v2.1.6 专项 F：
 *  - tar 包在解压前经过 ArchiveSafety 纯内存校验，禁止链接/穿越/重复/超大条目；
 *  - 报告记录真实 RPO（备份时间点至演练时刻）与 RTO（演练总耗时）及达标判断；
 *  - --inject 提供故障注入，仅在隔离副本上生效，不修改源备份或生产库。
 *
 * 用法：
 *   BACKUP_ENCRYPTION_KEY=... php bin/restore-drill.php \
 *     --backup=/path/to/backup --database=jidian_restore_drill_20261129 \
 *     --restore-dir=/tmp/yunxutai-restore-drill-20261129 \
 *     [--inject=BEFORE_DB|AFTER_DB|AFTER_FILES|MISSING_FILE|HASH_MISMATCH|MIGRATION_MISMATCH|MISSING_KEY|DISK_FULL|CORRUPT_BACKUP]
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Services\Backup\ArchiveSafety;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$argv = $argv ?? [];
$options = getopt('', ['backup::', 'database::', 'restore-dir::', 'recreate', 'help', 'inject::', 'rpo-hours::', 'rto-hours::']);
if (in_array('--help', $argv, true) || in_array('-h', $argv, true) || isset($options['help'])) {
    fwrite(STDOUT, "用法：php bin/restore-drill.php --backup=<目录> --database=<隔离库名> --restore-dir=<目录> [--recreate] [--inject=<场景>]\n");
    exit(0);
}

$injection = (string) ($options['inject'] ?? '');
$validInjections = ['', 'BEFORE_DB', 'AFTER_DB', 'AFTER_FILES', 'MISSING_FILE', 'HASH_MISMATCH', 'MIGRATION_MISMATCH', 'MISSING_KEY', 'DISK_FULL', 'CORRUPT_BACKUP'];
if (!in_array($injection, $validInjections, true)) {
    fwrite(STDERR, "E_ARGS: 未知故障注入场景\n");
    exit(1);
}
$GLOBALS['injection'] = $injection;
$rpoEnv = getenv('BACKUP_RPO_MAX_HOURS');
$rtoEnv = getenv('BACKUP_RTO_MAX_HOURS');
$rpoTargetHours = max(1.0, (float) ($options['rpo-hours'] ?? ($rpoEnv !== false ? $rpoEnv : 24)));
$rtoTargetHours = max(1.0, (float) ($options['rto-hours'] ?? ($rtoEnv !== false ? $rtoEnv : 4)));

/** 演练子进程使用的环境变量；MISSING_KEY 注入会移除备份密钥。 */
function drillEnv(): array
{
    $env = getenv();
    if (($GLOBALS['injection'] ?? '') === 'MISSING_KEY') {
        unset($env['BACKUP_ENCRYPTION_KEY']);
    }
    return $env;
}

/** 故障注入点：仅产生可审计的演练失败，不修改生产或源备份。 */
function injectFailure(string $stage): void
{
    if (($GLOBALS['injection'] ?? '') === $stage) {
        drillFail('E_INJECTED', '故障注入：' . $stage);
    }
}

/** 有界解压 gzip，防止压缩炸弹（专项 F）。 */
function decompressGzBounded(string $path, string $dest): int
{
    $in = gzopen($path, 'rb');
    $out = fopen($dest, 'wb');
    if ($in === false || $out === false) {
        drillFail('E_DECOMPRESS', '无法打开压缩产物');
    }
    $total = 0;
    try {
        while (!gzeof($in)) {
            $chunk = gzread($in, 1048576);
            if ($chunk === false) {
                drillFail('E_DECOMPRESS', '解压读取失败');
            }
            $total += strlen($chunk);
            if ($total > ArchiveSafety::MAX_TOTAL_BYTES) {
                drillFail('E_ARCHIVE_BOMB', '解压数据量超过安全上限');
            }
            if (fwrite($out, $chunk) === false) {
                drillFail('E_DECOMPRESS', '解压写入失败');
            }
        }
    } finally {
        fclose($in);
        fclose($out);
    }
    return $total;
}

$stages = [];
$lastCode = 'E_UNKNOWN';
$startedAt = microtime(true);

function drillFail(string $code, string $message): never
{
    global $lastCode;
    $lastCode = $code;
    throw new RuntimeException($code . ': ' . $message);
}

/** @param callable():mixed $fn */
function drillStage(string $name, callable $fn): mixed
{
    $t = microtime(true);
    try {
        $result = $fn();
        $GLOBALS['stages'][] = ['stage' => $name, 'status' => 'ok', 'ms' => (int) round((microtime(true) - $t) * 1000)];
        return $result;
    } catch (Throwable $e) {
        $GLOBALS['stages'][] = ['stage' => $name, 'status' => 'failed', 'ms' => (int) round((microtime(true) - $t) * 1000), 'error' => $e->getMessage()];
        throw $e;
    }
}

/** 读取真实 Git HEAD 提交 SHA；无法读取时返回 null，绝不伪造。 */
function headCommit(): ?string
{
    $value = null;
    try {
        if (function_exists('exec')) {
            $out = [];
            $rc = 0;
            $value = @exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse HEAD 2>/dev/null', $out, $rc);
            if ($rc !== 0 || !is_string($value)) {
                $value = null;
            }
        } elseif (function_exists('proc_open')) {
            $pipes = [];
            $process = @proc_open(['git', '-C', BASE_PATH, 'rev-parse', 'HEAD'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($process)) {
                $text = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $value = proc_close($process) === 0 ? $text : null;
            }
        }
    } catch (Throwable $e) {
        $value = null;
    }
    if (!is_string($value)) {
        return null;
    }
    $sha = strtolower(trim($value));
    return preg_match('/^[0-9a-f]{40}$/', $sha) === 1 ? $sha : null;
}

/** 从本次演练真实阶段记录读取状态；缺失阶段返回空串。 */
function stageStatus(string $name): string
{
    foreach ($GLOBALS['stages'] ?? [] as $stage) {
        if (($stage['stage'] ?? null) === $name) {
            return (string) ($stage['status'] ?? '');
        }
    }
    return '';
}

/**
 * 仅依据本次演练实际产生的阶段记录派生校验标志：阶段缺失或失败即为 false。
 * manifest HMAC 由 backup_authentication 阶段（bin/restore-check.php）验证，
 * 该阶段结果无显式 manifest 标志，故以该阶段成功为准。
 *
 * @return array{backup_verified:bool,manifest_verified:bool,database_restore_verified:bool,file_restore_verified:bool,business_sample_verified:bool}
 */
function verificationFlags(array $snapshotDifferences): array
{
    $authenticated = stageStatus('backup_authentication') === 'ok';
    $decrypted = stageStatus('decrypt_artifacts') === 'ok';
    $imported = stageStatus('database_import') === 'ok';
    $filesRestored = stageStatus('file_restore') === 'ok';
    $filesChecked = stageStatus('file_hash_check') === 'ok';
    $businessSampled = stageStatus('business_snapshot') === 'ok';

    return [
        'backup_verified' => $authenticated && $decrypted,
        'manifest_verified' => $authenticated,
        'database_restore_verified' => $imported,
        'file_restore_verified' => $filesRestored && $filesChecked,
        'business_sample_verified' => $businessSampled && $snapshotDifferences === [],
    ];
}

function sortManifestKeys(array $data): array
{
    ksort($data);
    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $data[$key] = sortManifestKeys($value);
        }
    }
    return $data;
}

function manifestMacData(array $manifest): string
{
    unset($manifest['manifest_auth']);
    return (string) json_encode(sortManifestKeys($manifest), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** @return array{rc:int,out:string,err:string} */
function runCommand(array $command, array $env, ?string $stdinFile = null): array
{
    $descriptors = [
        0 => $stdinFile !== null ? ['file', $stdinFile, 'r'] : ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, null, $env);
    if (!is_resource($process)) {
        drillFail('E_EXEC', '无法启动命令：' . (string) ($command[0] ?? ''));
    }
    if ($stdinFile === null) {
        fclose($pipes[0]);
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['rc' => proc_close($process), 'out' => $out, 'err' => $err];
}

function snapshot(PDO $pdo): array
{
    $tables = [
        '用户账户' => 'users', '家庭' => 'families', '家庭成员' => 'family_members',
        '纪念人物' => 'family_persons', '档案' => 'archives', '档案版本' => 'archive_versions',
        '档案文件' => 'archive_files', 'AI 工作流' => 'ai_workflows', '订单' => 'ai_orders',
        '通知' => 'notifications',
    ];
    $result = [];
    foreach ($tables as $label => $table) {
        try {
            $result[$label] = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        } catch (Throwable $e) {
            $result[$label] = null; // 表不存在时记为不适用，不伪造为 0
        }
    }
    try {
        $result['订单金额汇总(分)'] = (int) $pdo->query('SELECT COALESCE(SUM(price_cents),0) FROM ai_orders')->fetchColumn();
    } catch (Throwable $e) {
        $result['订单金额汇总(分)'] = null;
    }
    foreach (['支付记录' => 'payments', '退款记录' => 'refunds'] as $label => $table) {
        try {
            $result[$label] = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        } catch (Throwable $e) {
            $result[$label] = null; // 当前 schema 未设独立支付/退款表
        }
    }
    return $result;
}

function connectDb(string $name): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        (string) config('db.host'), (int) config('db.port'), $name);
    return new PDO($dsn, (string) config('db.username'), (string) config('db.password'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

$rpoBasis = '备份 created_at -> 演练开始时刻(started_at) 的实测数据年龄';
$rtoBasis = '本次演练墙钟总耗时 total_ms（started_at -> finished_at）';

$reportBranch = '';
$branchOutput = [];
$branchCode = 0;
@exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse --abbrev-ref HEAD 2>/dev/null', $branchOutput, $branchCode);
if ($branchCode === 0 && isset($branchOutput[0]) && trim($branchOutput[0]) !== '') {
    $reportBranch = trim($branchOutput[0]);
}
$report = [
    'tool' => 'bin/restore-drill.php',
    'version' => APP_VERSION,
    'target_version' => APP_VERSION,
    'git_commit' => headCommit(),
    'branch' => $reportBranch,
    'run_id' => (string) (getenv('GITHUB_RUN_ID') ?: ''),
    'test_duration' => 0,
    'failure_reasons' => [],
    'started_at' => date(DATE_ATOM),
    'source_database' => (string) config('db.database'),
    'parameters' => ['backup' => $options['backup'] ?? null, 'database' => $options['database'] ?? null, 'restore_dir' => $options['restore-dir'] ?? null],
    'stages' => &$stages,
];

try {
    // ---------- 0. 参数与隔离约束 ----------
    $backupDir = (string) ($options['backup'] ?? '');
    $targetDb = (string) ($options['database'] ?? '');
    $restoreDirInput = (string) ($options['restore-dir'] ?? '');
    if ($backupDir === '' || $targetDb === '' || $restoreDirInput === '') {
        drillFail('E_ARGS', '必须提供 --backup、--database、--restore-dir');
    }
    $backupReal = realpath($backupDir);
    if ($backupReal === false || !is_dir($backupReal)) {
        drillFail('E_BACKUP_PATH', '备份目录不存在');
    }
    if (preg_match('/restore_drill/i', $targetDb) !== 1
        || preg_match('/^[a-z][a-z0-9_]*$/i', $targetDb) !== 1
        || strcasecmp($targetDb, (string) config('db.database')) === 0) {
        drillFail('E_ISOLATION', '目标数据库名必须包含 restore_drill 且不得等于生产/源数据库');
    }
    if (basename($restoreDirInput) === '' || preg_match('/restore[-_]?drill/i', basename($restoreDirInput)) !== 1) {
        drillFail('E_ISOLATION', '恢复目录名必须包含 restore-drill，避免覆盖生产目录');
    }
    $forbidden = [BASE_PATH . '/storage/uploads', BASE_PATH . '/storage/verifications', BASE_PATH . '/storage/backups'];
    $restoreReal = realpath($restoreDirInput);
    if ($restoreReal !== false && in_array($restoreReal, array_map('realpath', $forbidden), true)) {
        drillFail('E_ISOLATION', '恢复目录不得指向生产存储目录');
    }
    if ($restoreReal === false && !mkdir($restoreDirInput, 0700, true) && !is_dir($restoreDirInput)) {
        drillFail('E_RESTORE_DIR', '无法创建隔离恢复目录');
    }
    $restoreReal = (string) realpath($restoreDirInput);
    $artifactsDir = $restoreReal . '/artifacts';
    $restoredStorage = $restoreReal . '/restored-storage';
    foreach ([$artifactsDir, $restoredStorage] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            drillFail('E_RESTORE_DIR', '无法创建子目录：' . basename($dir));
        }
    }
    if ($injection === 'CORRUPT_BACKUP') {
        // 故障注入：只复制并篡改隔离副本，源备份始终保持只读。
        $copyDir = $restoreReal . '/injected-backup';
        if (!is_dir($copyDir) && !mkdir($copyDir, 0700, true) && !is_dir($copyDir)) {
            drillFail('E_INJECT', '无法创建注入副本目录');
        }
        foreach (glob($backupReal . '/*') ?: [] as $file) {
            if (is_file($file)) {
                copy($file, $copyDir . '/' . basename($file));
            }
        }
        $cipherFiles = glob($copyDir . '/*.enc') ?: [];
        if ($cipherFiles === []) {
            drillFail('E_INJECT', '注入副本中没有可篡改的加密产物（未加密备份请改用其它注入场景）');
        }
        $victim = (string) $cipherFiles[0];
        $bytes = (string) file_get_contents($victim);
        $bytes[0] = chr((ord($bytes[0]) + 1) % 256);
        file_put_contents($victim, $bytes);
        $backupReal = $copyDir;
    }
    $report['backup_id'] = basename($backupReal);
    $report['injection'] = $injection === '' ? null : $injection;
    $sourcePdo = connectDb((string) config('db.database'));
    $report['source_snapshot'] = drillStage('source_snapshot', static fn (): array => snapshot($sourcePdo));

    // ---------- 1. 备份认证（调用只读 restore-check） ----------
    $auth = drillStage('backup_authentication', static function () use ($backupReal): array {
        $check = runCommand([PHP_BINARY, BASE_PATH . '/bin/restore-check.php', $backupReal], drillEnv());
        if ($check['rc'] !== 0) {
            drillFail('E_AUTH', '备份认证失败：' . trim($check['out'] . ' ' . $check['err']));
        }
        return ['exit_code' => 0, 'summary' => trim($check['out'])];
    });
    $report['backup_authentication'] = $auth;
    injectFailure('BEFORE_DB');

    // ---------- 2. Manifest 校验与解密 ----------
    $decrypted = drillStage('decrypt_artifacts', static function () use ($backupReal, $artifactsDir): array {
        $raw = @file_get_contents($backupReal . '/manifest.json');
        $manifest = $raw === false ? null : json_decode($raw, true);
        if (!is_array($manifest)) {
            drillFail('E_MANIFEST', 'manifest.json 无法解析');
        }
        $version = (int) ($manifest['manifest_version'] ?? 0);
        if ($version < 1 || $version > 2) {
            drillFail('E_MANIFEST_VERSION', '不支持的 manifest 版本：' . $version);
        }
        $cipher = (string) ($manifest['encryption'] ?? '');
        $gcm = $cipher === 'aes-256-gcm';
        $legacy = $cipher === 'aes-256-cbc';
        $encKey = null;
        if ($gcm || $legacy) {
            $keyText = (string) ((drillEnv()['BACKUP_ENCRYPTION_KEY'] ?? '') ?: '');
            if ($keyText === '') {
                drillFail('E_KEY_MISSING', '备份已加密但未提供 BACKUP_ENCRYPTION_KEY');
            }
            if ($gcm) {
                $salt = base64_decode((string) ($manifest['salt'] ?? ''), true);
                $iterations = (int) ($manifest['iterations'] ?? 0);
                if ($salt === false || strlen($salt) !== 16 || $iterations < 1 || $iterations > 10000000
                    || (string) ($manifest['kdf'] ?? '') !== 'pbkdf2-hmac-sha256') {
                    drillFail('E_KDF', 'manifest KDF 参数无效');
                }
                $encKey = hash_pbkdf2('sha256', $keyText, $salt, $iterations, 32, true);
                $fingerprint = substr(hash_hmac('sha256', 'fingerprint', $encKey), 0, 16);
                if (!hash_equals((string) ($manifest['key_fingerprint'] ?? ''), $fingerprint)) {
                    drillFail('E_KEY_FINGERPRINT', '密钥指纹不匹配');
                }
                $authKey = hash_hmac('sha256', 'manifest-auth:v2|' . base64_encode($salt), $encKey, true);
                $mac = (string) ($manifest['manifest_auth'] ?? '');
                if (!hash_equals($mac, hash_hmac('sha256', manifestMacData($manifest), $authKey))) {
                    drillFail('E_MANIFEST_AUTH', 'manifest HMAC 认证失败');
                }
            } else {
                $encKey = hash('sha256', $keyText, true);
                if (!hash_equals(substr(hash('sha256', $keyText), 0, 16), (string) ($manifest['key_fingerprint'] ?? ''))) {
                    drillFail('E_KEY_FINGERPRINT', '旧版密钥指纹不匹配');
                }
            }
        }
        $files = $manifest['files'] ?? null;
        if (!is_array($files) || !isset($files['database.sql.gz'])) {
            drillFail('E_ARTIFACT', '缺少 database.sql.gz 条目');
        }
        $result = [];
        foreach ($files as $name => $meta) {
            $artifact = (string) $name;
            if (preg_match('/^[A-Za-z0-9._-]+$/', $artifact) !== 1 || str_starts_with($artifact, '.')) {
                drillFail('E_ARTIFACT', '非法产物名：' . $artifact);
            }
            $encrypted = $encKey !== null && is_array($meta) && ($meta['encrypted'] ?? false) === true;
            $source = $backupReal . '/' . $artifact . ($encrypted ? '.enc' : '');
            if (!is_file($source)) {
                drillFail('E_ARTIFACT_MISSING', '缺少产物：' . $artifact);
            }
            $cipherBytes = (int) filesize($source);
            $cipherSha = (string) hash_file('sha256', $source);
            if ($encrypted) {
                if (!hash_equals(strtolower((string) ($meta['enc_sha256'] ?? '')), strtolower($cipherSha))
                    || (int) ($meta['enc_bytes'] ?? -1) !== $cipherBytes) {
                    drillFail('E_CIPHER_HASH', $artifact . ' 密文哈希/长度不匹配');
                }
                $iv = base64_decode((string) ($meta['iv'] ?? ''), true);
                $need = $gcm ? 12 : 16;
                if ($iv === false || strlen($iv) !== $need) {
                    drillFail('E_IV', $artifact . ' IV 无效');
                }
                if ($gcm) {
                    $tag = base64_decode((string) ($meta['tag'] ?? ''), true);
                    if ($tag === false || strlen($tag) !== 16 || (string) ($meta['aad'] ?? '') !== $artifact) {
                        drillFail('E_GCM', $artifact . ' 认证标签/AAD 无效');
                    }
                    $plain = openssl_decrypt((string) file_get_contents($source), 'aes-256-gcm', $encKey, OPENSSL_RAW_DATA, $iv, $tag, $artifact);
                } else {
                    $plain = openssl_decrypt((string) file_get_contents($source), 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
                }
                if ($plain === false) {
                    drillFail('E_DECRYPT', $artifact . ' 解密失败');
                }
            } else {
                $plain = (string) file_get_contents($source);
            }
            if (!hash_equals(strtolower((string) ($meta['sha256'] ?? '')), strtolower(hash('sha256', $plain)))
                || (int) ($meta['bytes'] ?? -1) !== strlen($plain)) {
                drillFail('E_PLAIN_HASH', $artifact . ' 明文哈希/长度不匹配');
            }
            $dest = $artifactsDir . '/' . $artifact;
            if (file_put_contents($dest, $plain) === false) {
                drillFail('E_WRITE', '无法写入解密产物：' . $artifact);
            }
            @chmod($dest, 0600);
            $result[$artifact] = ['bytes' => strlen($plain), 'sha256' => hash('sha256', $plain), 'encrypted' => $encrypted];
        }
        return [
            'manifest_version' => $version,
            'cipher' => $cipher,
            'backup_created_at' => $manifest['created_at'] ?? null,
            'database_type' => $manifest['database_type'] ?? null,
            'schema_version' => $manifest['schema_version'] ?? null,
            'backup_status' => $manifest['backup_status'] ?? null,
            'file_count' => $manifest['file_count'] ?? null,
            'total_bytes' => $manifest['total_bytes'] ?? null,
            'artifacts' => $result,
        ];
    });
    $report['decrypt_artifacts'] = $decrypted;

    // ---------- 3. 隔离数据库创建与导入 ----------
    $importResult = drillStage('database_import', static function () use ($sourcePdo, $targetDb, $artifactsDir, $options): array {
        $exists = (int) $sourcePdo->query("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = " . $sourcePdo->quote($targetDb))->fetchColumn();
        if ($exists > 0 && !isset($options['recreate'])) {
            drillFail('E_DB_EXISTS', '隔离数据库已存在；请使用新的库名或 --recreate');
        }
        if ($exists > 0) {
            // 仅允许删除名称含 restore_drill 的隔离库，绝不触碰生产库。
            $sourcePdo->exec('DROP DATABASE `' . str_replace('`', '', $targetDb) . '`');
        }
        $sourcePdo->exec('CREATE DATABASE `' . str_replace('`', '', $targetDb) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $gzPath = $artifactsDir . '/database.sql.gz';
        $sqlFile = $artifactsDir . '/database.sql';
        decompressGzBounded($gzPath, $sqlFile);
        $env = getenv();
        $env['MYSQL_PWD'] = (string) config('db.password');
        $command = [
            'mysql', '--default-character-set=utf8mb4',
            '--host=' . (string) config('db.host'), '--port=' . (int) config('db.port'),
            '--user=' . (string) config('db.username'), $targetDb,
        ];
        $result = runCommand($command, $env, $sqlFile);
        @unlink($sqlFile);
        if ($result['rc'] !== 0) {
            drillFail('E_DB_IMPORT', '隔离数据库导入失败：' . trim($result['err']));
        }
        return ['database' => $targetDb, 'exit_code' => 0];
    });
    $report['database_import'] = $importResult;
    injectFailure('AFTER_DB');
    $restorePdo = connectDb($targetDb);

    // ---------- 4. 文件恢复 ----------
    $fileRestore = drillStage('file_restore', static function () use ($artifactsDir, $restoredStorage): array {
        injectFailure('DISK_FULL');
        $restored = [];
        foreach (['uploads.tar.gz', 'verifications.tar.gz'] as $archive) {
            $path = $artifactsDir . '/' . $archive;
            if (!is_file($path)) {
                continue; // 备份未包含该可选目录
            }
            $plainTar = $artifactsDir . '/' . $archive . '.plain';
            decompressGzBounded($path, $plainTar);
            if ((int) filesize($plainTar) > 536870912) {
                drillFail('E_ARCHIVE_BOMB', $archive . ' 解压后 tar 超过内存校验上限（512 MiB）');
            }
            $bytes = (string) file_get_contents($plainTar);
            @unlink($plainTar);
            try {
                $inspection = ArchiveSafety::validate($bytes);
                $written = ArchiveSafety::extract($bytes, $restoredStorage);
            } catch (RuntimeException $e) {
                drillFail('E_ARCHIVE_UNSAFE', $archive . ' 安全校验失败：' . $e->getMessage());
            }
            $restored[] = [
                'archive' => $archive,
                'entries' => count($inspection['entries']),
                'written' => count($written),
                'total_bytes' => $inspection['total_bytes'],
            ];
        }
        return ['archives' => $restored];
    });
    $report['file_restore'] = $fileRestore;
    injectFailure('AFTER_FILES');

    // ---------- 5. 文件哈希与数据库记录比对 ----------
    $hashCheck = drillStage('file_hash_check', static function () use ($restorePdo, $restoredStorage, $injection): array {
        $base = $restoredStorage . '/uploads';
        $rows = $restorePdo->query('SELECT storage_key, sha256, file_size FROM archive_files')->fetchAll();
        if ($injection === 'MISSING_FILE' || $injection === 'HASH_MISMATCH') {
            $victim = $base . '/' . ltrim((string) ($rows[0]['storage_key'] ?? ''), '/');
            if (!is_file($victim)) {
                drillFail('E_INJECT', '注入目标文件不存在，无法验证哈希检测');
            }
            if ($injection === 'MISSING_FILE') {
                unlink($victim);
            } else {
                file_put_contents($victim, (string) file_get_contents($victim) . 'x', FILE_APPEND);
            }
        }
        $checked = 0;
        $matched = 0;
        $mismatches = [];
        foreach ($rows as $row) {
            $path = $base . '/' . ltrim((string) $row['storage_key'], '/');
            if (!is_file($path)) {
                $mismatches[] = ['storage_key' => $row['storage_key'], 'reason' => 'file_missing'];
                continue;
            }
            $actual = (string) hash_file('sha256', $path);
            $checked++;
            if (hash_equals(strtolower((string) $row['sha256']), strtolower($actual))
                && (int) $row['file_size'] === (int) filesize($path)) {
                $matched++;
            } else {
                $mismatches[] = ['storage_key' => $row['storage_key'], 'reason' => 'hash_or_size_mismatch'];
            }
        }
        // 恢复目录中的实际文件数（用于发现数据库无记录的孤儿文件）
        $diskFiles = 0;
        if (is_dir($base)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile()) {
                    $diskFiles++;
                }
            }
        }
        if ($mismatches !== []) {
            drillFail('E_FILE_HASH', '文件哈希/大小不匹配：' . json_encode(array_slice($mismatches, 0, 5), JSON_UNESCAPED_UNICODE));
        }
        return [
            'db_records' => count($rows),
            'checked' => $checked,
            'matched' => $matched,
            'match_rate' => $checked === 0 ? 'n/a（备份中无档案文件记录）' : '100%',
            'disk_files' => $diskFiles,
        ];
    });
    $report['file_hash_check'] = $hashCheck;

    // ---------- 6. Doctor（隔离库） ----------
    $doctor = drillStage('doctor', static function () use ($targetDb): array {
        $env = getenv();
        $env['DB_DATABASE'] = $targetDb;
        $env['APP_ENV'] = 'testing';
        $result = runCommand([PHP_BINARY, BASE_PATH . '/bin/doctor.php'], $env);
        if ($result['rc'] !== 0) {
            drillFail('E_DOCTOR', 'Doctor 存在阻断项：' . trim($result['out'] . ' ' . $result['err']));
        }
        return ['exit_code' => 0, 'summary' => trim($result['out'])];
    });
    $report['doctor'] = $doctor;

    // ---------- 7. 迁移版本检查 ----------
    $migrations = drillStage('migration_status', static function () use ($targetDb, $decrypted, $restorePdo, $injection): array {
        $env = getenv();
        $env['DB_DATABASE'] = $targetDb;
        $result = runCommand([PHP_BINARY, BASE_PATH . '/bin/migrate-v2.php', '--status'], $env);
        if ($result['rc'] !== 0) {
            drillFail('E_MIGRATION_STATUS', '无法读取迁移状态');
        }
        if (stripos($result['out'], 'pending') !== false || stripos($result['out'], 'missing') !== false) {
            drillFail('E_MIGRATION_PENDING', '恢复库存在未完成迁移');
        }
        $restoredVersion = $restorePdo->query("SELECT version FROM schema_migrations WHERE status = 'applied' ORDER BY version DESC LIMIT 1")->fetch();
        $actualVersion = $restoredVersion === null ? null : (string) $restoredVersion['version'];
        $expectedVersion = $decrypted['schema_version'] ?? null;
        if ($expectedVersion !== null && $actualVersion !== $expectedVersion) {
            drillFail('E_SCHEMA_VERSION', '恢复库迁移版本与备份清单不一致：' . var_export($actualVersion, true));
        }
        if (($decrypted['backup_status'] ?? null) !== 'completed') {
            drillFail('E_BACKUP_STATUS', '备份清单未标记 completed，不得视为可恢复备份');
        }
        if ($injection === 'MIGRATION_MISMATCH') {
            drillFail('E_INJECTED', '故障注入：MIGRATION_MISMATCH');
        }
        return ['exit_code' => 0, 'schema_version' => $actualVersion, 'summary' => trim($result['out'])];
    });
    $report['migration_status'] = $migrations;

    // ---------- 8. 只读业务抽查 ----------
    $restoredSnapshot = drillStage('business_snapshot', static fn (): array => snapshot($restorePdo));
    $report['restored_snapshot'] = $restoredSnapshot;
    $differences = [];
    foreach ($report['source_snapshot'] as $key => $value) {
        $restoredValue = $restoredSnapshot[$key] ?? null;
        if ($value !== $restoredValue) {
            $differences[$key] = ['source' => $value, 'restored' => $restoredValue];
        }
    }
    $report['snapshot_differences'] = $differences;
    if ($differences !== []) {
        drillFail('E_SNAPSHOT_MISMATCH', '恢复前后业务统计不一致：' . json_encode($differences, JSON_UNESCAPED_UNICODE));
    }

    // ---------- 9. 报表与清理 ----------
    $totalMs = (int) round((microtime(true) - $startedAt) * 1000);
    $report['status'] = 'PASS';
    $report['error_code'] = null;
    $report['test_duration'] = round($totalMs / 1000, 3);
    $report['failure_reasons'] = [];
    $report['total_ms'] = $totalMs;
    $report['finished_at'] = date(DATE_ATOM);
    foreach (verificationFlags($differences) as $key => $value) {
        $report[$key] = $value;
    }
    $backupCreatedAt = $decrypted['backup_created_at'] ?? null;
    $createdTimestamp = is_string($backupCreatedAt) ? strtotime($backupCreatedAt) : false;
    $rpoSeconds = $createdTimestamp === false ? null : max(0, time() - $createdTimestamp);
    $rtoSeconds = (int) ceil($totalMs / 1000);
    $rpoTargetSeconds = (int) round($rpoTargetHours * 3600);
    $rtoTargetSeconds = (int) round($rtoTargetHours * 3600);
    $report['backup_created_at'] = $backupCreatedAt;
    $report['rpo_seconds_measured'] = $rpoSeconds;
    $report['rpo_target_seconds'] = $rpoTargetSeconds;
    $report['rpo_met'] = $rpoSeconds !== null && $rpoSeconds <= $rpoTargetSeconds;
    $report['rto_seconds'] = $rtoSeconds;
    $report['rto_target_seconds'] = $rtoTargetSeconds;
    $report['rto_met'] = $rtoSeconds <= $rtoTargetSeconds;
    $report['backup_objects'] = [
        'database_type' => $decrypted['database_type'] ?? null,
        'schema_version' => $decrypted['schema_version'] ?? null,
        'file_count' => $decrypted['file_count'] ?? null,
        'total_bytes' => $decrypted['total_bytes'] ?? null,
        'archive_inspection' => $fileRestore['archives'] ?? [],
    ];
    $report['rpo_note'] = 'RPO 以备份 created_at 至本次演练开始时刻的数据年龄实测；生产故障真实数据丢失范围需结合异地备份与故障时间复核';
    $report['rpo_calculation_basis'] = $rpoBasis;
    $report['rto_calculation_basis'] = $rtoBasis;
    $report['generated_at'] = date(DATE_ATOM);

    $json = (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    file_put_contents($restoreReal . '/restore-drill-report.json', $json);
    $md = "# 灾备恢复演练报告\n\n"
        . "- 状态：PASS\n- 备份：`" . basename($backupReal) . "`\n- 隔离库：`{$targetDb}`\n"
        . "- 总耗时：{$totalMs} ms（RTO 实测 {$report['rto_seconds']} 秒 / 目标 {$rtoTargetSeconds} 秒，达标：" . ($report['rto_met'] ? '是' : '否') . "）\n"
        . "- RPO 实测：" . var_export($report['rpo_seconds_measured'], true) . " 秒 / 目标 {$rpoTargetSeconds} 秒，达标：" . ($report['rpo_met'] ? '是' : '否') . "\n"
        . "- 故障注入：" . ($injection === '' ? '无' : $injection) . "\n"
        . "- 文件哈希匹配：" . ($hashCheck['match_rate'] ?? 'n/a') . "\n\n"
        . "## 阶段耗时\n\n| 阶段 | 结果 | 耗时(ms) |\n|---|---|---|\n";
    foreach ((array) ($GLOBALS['stages'] ?? []) as $s) {
        $md .= '| ' . $s['stage'] . ' | ' . $s['status'] . ' | ' . $s['ms'] . " |\n";
    }
    $md .= "\n## 业务统计\n\n| 项目 | 源库 | 恢复库 |\n|---|---|---|\n";
    foreach ($report['source_snapshot'] as $key => $value) {
        $md .= '| ' . $key . ' | ' . var_export($value, true) . ' | ' . var_export($restoredSnapshot[$key] ?? null, true) . " |\n";
    }
    file_put_contents($restoreReal . '/restore-drill-report.md', $md);

    // 清理解密后的明文产物（含数据库明文），保留隔离库、恢复文件与审计报告。
    foreach (glob($artifactsDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($artifactsDir);

    fwrite(STDOUT, "PASS 恢复演练完成，报告：" . $restoreReal . "/restore-drill-report.md\n");
    exit(0);
} catch (Throwable $e) {
    $totalMs = (int) round((microtime(true) - $startedAt) * 1000);
    $report['status'] = 'FAIL';
    $report['error_code'] = $lastCode;
    $report['error'] = $e->getMessage();
    $report['failure_reasons'] = [$lastCode . ': ' . mb_substr($e->getMessage(), 0, 200)];
    $report['test_duration'] = round($totalMs / 1000, 3);
    $report['total_ms'] = $totalMs;
    $report['finished_at'] = date(DATE_ATOM);
    foreach (verificationFlags((array) ($report['snapshot_differences'] ?? [])) as $key => $value) {
        $report[$key] = $value;
    }
    $report['rpo_calculation_basis'] = $rpoBasis;
    $report['rto_calculation_basis'] = $rtoBasis;
    $report['generated_at'] = date(DATE_ATOM);
    $dir = realpath((string) ($options['restore-dir'] ?? ''));
    if ($dir !== false && is_writable($dir)) {
        file_put_contents($dir . '/restore-drill-report.json', (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
    fwrite(STDERR, 'FAIL [' . $lastCode . '] ' . $e->getMessage() . "\n");
    exit(1);
}
