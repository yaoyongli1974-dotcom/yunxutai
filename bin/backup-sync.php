#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 异地加密备份同步工具（兼容 AWS S3 / 阿里云 OSS / 腾讯云 COS / Cloudflare R2 / MinIO）。
 * 用法：php bin/backup-sync.php [--file=/path/to/backup.tar.gz] [--dry-run]
 * 环境变量：BACKUP_S3_ENDPOINT, BACKUP_S3_BUCKET, BACKUP_S3_REGION,
 *          BACKUP_S3_ACCESS_KEY, BACKUP_S3_SECRET_KEY, BACKUP_S3_PREFIX, BACKUP_ENCRYPTION_KEY
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\Backup\S3SyncClient;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$file = '';
$dryRun = false;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--file=')) {
        $file = substr($arg, 7);
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    }
}

if ($file === '') {
    $candidates = glob(BASE_PATH . '/storage/backups/*.{tar.gz,zip,sql.gz,enc}', GLOB_BRACE) ?: [];
    usort($candidates, static fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));
    $file = $candidates[0] ?? '';
}

if ($file === '' || !is_file($file)) {
    fwrite(STDERR, "未找到可同步的本地备份文件，请先运行 php bin/backup.php 或使用 --file= 指定文件。\n");
    exit(1);
}

$res = S3SyncClient::syncFile($file, [
    'endpoint' => (string) (getenv('BACKUP_S3_ENDPOINT') ?: ''),
    'bucket' => (string) (getenv('BACKUP_S3_BUCKET') ?: ''),
    'region' => (string) (getenv('BACKUP_S3_REGION') ?: 'us-east-1'),
    'access_key' => (string) (getenv('BACKUP_S3_ACCESS_KEY') ?: ''),
    'secret_key' => (string) (getenv('BACKUP_S3_SECRET_KEY') ?: ''),
    'prefix' => (string) (getenv('BACKUP_S3_PREFIX') ?: 'yunxutai-backups'),
    'encryption_key' => (string) (getenv('BACKUP_ENCRYPTION_KEY') ?: ''),
], $dryRun);

echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
exit($res['status'] === 'failed' ? 2 : 0);
