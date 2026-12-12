#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 备份数据库与上传目录。
 * 用法：php bin/backup.php [--keep=14] [--no-uploads]
 * 产物：storage/backups/YYYYmmdd-HHMMSS/{database.sql.gz,uploads.tar.gz,verifications.tar.gz,manifest.json}
 * 配置 BACKUP_ENCRYPTION_KEY 后产物落盘为 *.enc（AES-256-GCM 认证加密），明文随即删除；
 * 密钥经 PBKDF2-HMAC-SHA256 派生，manifest.json 由 HMAC-SHA256 认证，防止篡改；
 * 旧 AES-256-CBC 备份仍可由 bin/restore-check.php 读取，但新备份不再产生 CBC 产物。
 * 异地存储策略见 docs/deployment.md，本脚本不自动上传。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Services\Backup\BackupInventory;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['keep::', 'no-uploads']);
$keep = max(1, (int) ($options['keep'] ?? 14));
$includeUploads = !isset($options['no-uploads']);

$backupRoot = BASE_PATH . '/storage/backups';
$stamp = date('Ymd-His');
$target = $backupRoot . '/' . $stamp;

if (!is_dir($target) && !mkdir($target, 0750, true) && !is_dir($target)) {
    fwrite(STDERR, "无法创建备份目录：{$target}\n");
    exit(1);
}

echo "备份开始：{$target}\n";

/** MySQL 8+ 的 mysqldump 在 MariaDB 服务器上会查询 COLUMN_STATISTICS，需要关闭该选项；MariaDB/旧版客户端不支持该参数。 */
function mysqldumpNeedsNoColumnStatistics(): bool
{
    $version = shell_exec('mysqldump --version 2>/dev/null');
    if (!is_string($version) || stripos($version, 'mariadb') !== false) {
        return false;
    }
    return preg_match('/\b(?:8|9)\.\d+\.\d+/', $version) === 1;
}

/** manifest 认证数据的规范化表示：递归排序键，排除认证字段本身。 */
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

function run(array $command, array $env, ?string $stdoutFile = null): int
{
    $descriptors = [
        1 => $stdoutFile !== null ? ['file', $stdoutFile, 'w'] : ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, null, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('无法启动命令：' . $command[0]);
    }
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if ($stdoutFile === null) {
        fclose($pipes[1]);
    }
    $code = proc_close($process);
    if ($code !== 0) {
        throw new RuntimeException(trim($stderr) !== '' ? trim($stderr) : '命令失败：' . implode(' ', $command));
    }
    return $code;
}

try {
    $dumpPath = $target . '/database.sql';
    $env = getenv();
    $env['MYSQL_PWD'] = (string) config('db.password');

    $command = [
        'mysqldump',
    ];
    if (mysqldumpNeedsNoColumnStatistics()) {
        $command[] = '--column-statistics=0';
    }
    $command = array_merge($command, [
        '--single-transaction',
        '--quick',
        '--skip-lock-tables',
        '--default-character-set=utf8mb4',
        '--host=' . config('db.host'),
        '--port=' . config('db.port'),
        '--user=' . config('db.username'),
        (string) config('db.database'),
    ]);
    run($command, $env, $dumpPath);
    echo "  数据库已导出：" . filesize($dumpPath) . " 字节\n";

    $gzipEnv = getenv();
    run(['gzip', '-9', '-f', '-n', $dumpPath], $gzipEnv);
    echo "  已压缩：database.sql.gz\n";

    if ($includeUploads) {
        $uploads = BASE_PATH . '/storage/uploads';
        if (is_dir($uploads)) {
            run(['tar', '-czf', $target . '/uploads.tar.gz', '-C', BASE_PATH . '/storage', 'uploads'], getenv());
            echo "  上传目录已归档：" . filesize($target . '/uploads.tar.gz') . " 字节\n";
        } else {
            echo "  跳过上传目录（不存在）\n";
        }

        $verifications = BASE_PATH . '/storage/verifications';
        if (is_dir($verifications)) {
            run(['tar', '-czf', $target . '/verifications.tar.gz', '-C', BASE_PATH . '/storage', 'verifications'], getenv());
            echo "  核验材料已归档：" . filesize($target . '/verifications.tar.gz') . " 字节（含敏感个人信息，必须加密保管）\n";
        }

        // v2.8：对象存储中的独有对象不在本地 uploads 归档内。执行过 --delete-source 后，
        // 远端桶可能成为唯一副本，必须依赖桶版本/复制/备份，不能把本备份当作完整灾备。
        try {
            $poolBackends = (int) Db::value(
                "SELECT COUNT(*) FROM storage_backends WHERE status IN ('active','draining')"
            );
        } catch (\Throwable $e) {
            $poolBackends = 0;
        }
        if ($poolBackends > 0) {
            echo "  警告：检测到 {$poolBackends} 个对象存储后端；本备份只包含本地 uploads，不包含远端桶对象。\n";
            echo "        若迁移时使用过 --delete-source，请确认桶已启用版本控制/跨区复制/独立备份，否则备份不完整。\n";
        }
    }

    // 统一备份对象清单（专项 F）：列明数据库、用户上传、核验材料、AI 产物与资产元数据。
    // 清单只记录相对路径与哈希，不记录密钥或私密正文；加密备份时 manifest 本身也受 HMAC 保护。
    $inventory = BackupInventory::collect();
    $manifestPath = $target . '/config-snapshot.json';
    if (file_put_contents($manifestPath, (string) json_encode(BackupInventory::configSnapshot(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
        throw new RuntimeException('写入配置快照失败');
    }
    @chmod($manifestPath, 0600);

    // 所有产物落盘后再计算校验和并写入 manifest。
    // v2.1.2：AES-256-GCM 认证加密 + HMAC 认证 manifest；密钥不写入 manifest。
    $encryptionKey = (string) (getenv('BACKUP_ENCRYPTION_KEY') ?: '');
    if ($encryptionKey !== '' && strlen($encryptionKey) < 16) {
        throw new RuntimeException('BACKUP_ENCRYPTION_KEY 至少需要 16 个字符');
    }
    $keyVersion = (string) (getenv('BACKUP_KEY_VERSION') ?: 'v1');
    $encrypted = $encryptionKey !== '';
    $encKey = '';
    $authKey = '';
    $salt = '';
    $iterations = 0;
    if ($encrypted) {
        // 非低熵口令直接作密钥：PBKDF2-HMAC-SHA256 派生，salt/iterations 随 manifest 保存，便于轮换。
        $salt = random_bytes(16);
        $iterations = 120000;
        $encKey = hash_pbkdf2('sha256', $encryptionKey, $salt, $iterations, 32, true);
        $authKey = hash_hmac('sha256', 'manifest-auth:v2|' . base64_encode($salt), $encKey, true);
    }
    $manifest = [
        'manifest_version' => 2,
        'backup_id' => $stamp,
        'created_at' => date(DATE_ATOM),
        'app_version' => APP_VERSION,
        'database' => config('db.database'),
        'database_type' => BackupInventory::databaseType((string) Db::value('SELECT VERSION()')),
        'db_version' => (string) Db::value('SELECT VERSION()'),
        'schema_version' => BackupInventory::latestMigration(),
        'php' => PHP_VERSION,
        'backup_objects' => $inventory['objects'],
        'file_manifest' => $inventory['files'],
        'file_count' => $inventory['file_count'],
        'total_bytes' => $inventory['total_bytes'],
        'backup_status' => 'completed',
        'uploads' => $includeUploads,
        'encryption' => $encrypted ? 'aes-256-gcm' : null,
        'key_version' => $encrypted ? $keyVersion : null,
        'kdf' => $encrypted ? 'pbkdf2-hmac-sha256' : null,
        'salt' => $encrypted ? base64_encode($salt) : null,
        'iterations' => $encrypted ? $iterations : null,
        'key_fingerprint' => $encrypted ? substr(hash_hmac('sha256', 'fingerprint', $encKey), 0, 16) : null,
        'restore_compatibility' => ['min_app_version' => 'v2.1.2', 'cipher' => $encrypted ? 'aes-256-gcm' : 'none'],
        'files' => [],
    ];
    $files = [];
    foreach (['database.sql.gz', 'uploads.tar.gz', 'verifications.tar.gz', 'config-snapshot.json'] as $artifact) {
        $path = $target . '/' . $artifact;
        if (!is_file($path)) {
            continue;
        }
        $plaintext = (string) file_get_contents($path);
        $meta = [
            'sha256' => hash('sha256', $plaintext),
            'bytes' => strlen($plaintext),
        ];
        if ($encrypted) {
            $iv = random_bytes(12); // GCM nonce：每次备份/每个产物安全随机，禁止复用
            $tag = '';
            $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $encKey, OPENSSL_RAW_DATA, $iv, $tag, $artifact, 16);
            if ($ciphertext === false || strlen($tag) !== 16) {
                throw new RuntimeException('备份认证加密失败：' . $artifact);
            }
            if (file_put_contents($path . '.enc', $ciphertext) === false) {
                throw new RuntimeException('写入加密产物失败：' . $artifact);
            }
            @chmod($path . '.enc', 0600);
            @unlink($path);
            $meta['encrypted'] = true;
            $meta['iv'] = base64_encode($iv);
            $meta['tag'] = base64_encode($tag);
            $meta['aad'] = $artifact;
            $meta['enc_sha256'] = hash('sha256', $ciphertext);
            $meta['enc_bytes'] = strlen($ciphertext);
        }
        $files[$artifact] = $meta;
    }
    $manifest['files'] = $files;
    if ($encrypted) {
        $manifest['manifest_auth'] = hash_hmac('sha256', manifestMacData($manifest), $authKey);
    }
    if (file_put_contents($target . '/manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
        throw new RuntimeException('写入 manifest 失败');
    }
    @chmod($target . '/manifest.json', 0600);

    // 清理旧备份
    $entries = glob($backupRoot . '/*', GLOB_ONLYDIR) ?: [];
    sort($entries);
    $obsolete = array_slice($entries, 0, max(0, count($entries) - $keep));
    foreach ($obsolete as $dir) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
        echo "  已清理旧备份：{$dir}\n";
    }

    // 校验数据库连接仍可用（备份后自检）
    Db::value('SELECT 1');
    echo "备份完成：{$target}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '备份失败：' . $e->getMessage() . "\n");
    exit(1);
}
