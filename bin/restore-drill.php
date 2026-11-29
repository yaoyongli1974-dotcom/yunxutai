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
 * 用法：
 *   BACKUP_ENCRYPTION_KEY=... php bin/restore-drill.php \
 *     --backup=/path/to/backup --database=jidian_restore_drill_20261129 \
 *     --restore-dir=/tmp/yunxutai-restore-drill-20261129
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$argv = $argv ?? [];
$options = getopt('', ['backup::', 'database::', 'restore-dir::', 'recreate', 'help']);
if (in_array('--help', $argv, true) || in_array('-h', $argv, true) || isset($options['help'])) {
    fwrite(STDOUT, "用法：php bin/restore-drill.php --backup=<目录> --database=<隔离库名> --restore-dir=<目录> [--recreate]\n");
    exit(0);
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

$report = [
    'tool' => 'bin/restore-drill.php',
    'version' => APP_VERSION,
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
    $report['backup_id'] = basename($backupReal);
    $sourcePdo = connectDb((string) config('db.database'));
    $report['source_snapshot'] = drillStage('source_snapshot', static fn (): array => snapshot($sourcePdo));

    // ---------- 1. 备份认证（调用只读 restore-check） ----------
    $auth = drillStage('backup_authentication', static function () use ($backupReal): array {
        $env = getenv();
        $check = runCommand([PHP_BINARY, BASE_PATH . '/bin/restore-check.php', $backupReal], $env);
        if ($check['rc'] !== 0) {
            drillFail('E_AUTH', '备份认证失败：' . trim($check['out'] . ' ' . $check['err']));
        }
        return ['exit_code' => 0, 'summary' => trim($check['out'])];
    });
    $report['backup_authentication'] = $auth;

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
            $keyText = (string) (getenv('BACKUP_ENCRYPTION_KEY') ?: '');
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
        $in = gzopen($gzPath, 'rb');
        $out = fopen($sqlFile, 'wb');
        if ($in === false || $out === false) {
            drillFail('E_DB_IMPORT', '无法解压数据库备份');
        }
        while (!gzeof($in)) {
            $chunk = gzread($in, 1048576);
            if ($chunk === false || fwrite($out, $chunk) === false) {
                drillFail('E_DB_IMPORT', '解压数据库备份时读写失败');
            }
        }
        fclose($in);
        fclose($out);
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
    $restorePdo = connectDb($targetDb);

    // ---------- 4. 文件恢复 ----------
    $fileRestore = drillStage('file_restore', static function () use ($artifactsDir, $restoredStorage): array {
        $restored = [];
        foreach (['uploads.tar.gz', 'verifications.tar.gz'] as $archive) {
            $path = $artifactsDir . '/' . $archive;
            if (!is_file($path)) {
                continue; // 备份未包含该可选目录
            }
            $result = runCommand(['tar', '-xzf', $path, '-C', $restoredStorage], getenv());
            if ($result['rc'] !== 0) {
                drillFail('E_FILE_RESTORE', $archive . ' 解压失败：' . trim($result['err']));
            }
            $restored[] = $archive;
        }
        return ['archives' => $restored];
    });
    $report['file_restore'] = $fileRestore;

    // ---------- 5. 文件哈希与数据库记录比对 ----------
    $hashCheck = drillStage('file_hash_check', static function () use ($restorePdo, $restoredStorage): array {
        $base = $restoredStorage . '/uploads';
        $rows = $restorePdo->query('SELECT storage_key, sha256, file_size FROM archive_files')->fetchAll();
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
    $migrations = drillStage('migration_status', static function () use ($targetDb): array {
        $env = getenv();
        $env['DB_DATABASE'] = $targetDb;
        $result = runCommand([PHP_BINARY, BASE_PATH . '/bin/migrate-v2.php', '--status'], $env);
        if ($result['rc'] !== 0) {
            drillFail('E_MIGRATION_STATUS', '无法读取迁移状态');
        }
        if (stripos($result['out'], 'pending') !== false || stripos($result['out'], 'missing') !== false) {
            drillFail('E_MIGRATION_PENDING', '恢复库存在未完成迁移');
        }
        return ['exit_code' => 0, 'summary' => trim($result['out'])];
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
    $report['total_ms'] = $totalMs;
    $report['finished_at'] = date(DATE_ATOM);
    $report['rto_seconds'] = intdiv($totalMs, 1000);
    $report['rpo_note'] = 'RPO 需由备份 created_at 与故障时间计算；本演练不自动判定达标';
    $report['backup_created_at'] = $decrypted['backup_created_at'] ?? null;

    $json = (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    file_put_contents($restoreReal . '/restore-drill-report.json', $json);
    $md = "# 灾备恢复演练报告\n\n"
        . "- 状态：PASS\n- 备份：`" . basename($backupReal) . "`\n- 隔离库：`{$targetDb}`\n"
        . "- 总耗时：{$totalMs} ms（RTO 实测 {$report['rto_seconds']} 秒）\n"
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
    $report['total_ms'] = $totalMs;
    $report['finished_at'] = date(DATE_ATOM);
    $dir = realpath((string) ($options['restore-dir'] ?? ''));
    if ($dir !== false && is_writable($dir)) {
        file_put_contents($dir . '/restore-drill-report.json', (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
    fwrite(STDERR, 'FAIL [' . $lastCode . '] ' . $e->getMessage() . "\n");
    exit(1);
}
