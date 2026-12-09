#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 定时清理已结案且满留存期的核验证件原件（保留 SHA-256 哈希与审核记录）。
 * 用法：php bin/purge-verified-proofs.php [--days=30] [--dry-run]
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\VerificationSecurityService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$days = 30;
$dryRun = false;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--days=')) {
        $days = max(1, (int) substr($arg, 7));
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    }
}

$res = VerificationSecurityService::purgeExpiredProofs($days, $dryRun);
echo json_encode($res, JSON_UNESCAPED_UNICODE) . PHP_EOL;
