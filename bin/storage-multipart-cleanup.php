#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v3.2.0 Phase 2.1：清理过期/中止失败的 COS Multipart 上传。
 * 只处理 storage_multipart_uploads 中已过期或 ABORTING 的任务；绝不触碰 COMPLETED 任务或业务对象。
 *
 * 用法：php bin/storage-multipart-cleanup.php [--limit=20] [--json]
 * 退出码：0=无失败；1=存在清理失败（保留可重试状态）。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\CosMultipartService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}
$options = getopt('', ['limit::', 'json']);
$limit = max(1, min(200, (int) ($options['limit'] ?? 20)));
try {
    $stats = CosMultipartService::cleanupExpired($limit);
    if (isset($options['json'])) {
        echo json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    } else {
        echo '过期 Multipart 扫描=' . $stats['scanned'] . ' 已清理=' . $stats['expired'] . ' 失败=' . $stats['failed'] . "\n";
    }
    exit($stats['failed'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
