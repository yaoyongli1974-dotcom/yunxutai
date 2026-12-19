#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v3.2.0 Phase 2.1：腾讯云 COS 只读诊断（不输出密钥、不读取私有文件内容、不绕过业务权限）。
 *
 * 用法：php bin/cos-diagnose.php [--json] [--recent=20] [--window=3600]
 * 退出码：0=配置完整且可只读汇总；1=配置不完整或诊断失败。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Core\ObjectStorage;
use App\Services\CosMultipartService;
use App\Services\StorageOperationLog;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}
$options = getopt('', ['json', 'recent::', 'window::']);
$recent = max(1, min(100, (int) ($options['recent'] ?? 10)));
$window = max(60, min(86400, (int) ($options['window'] ?? 3600)));

$s3 = (array) config('storage.s3', []);
$required = ['endpoint', 'bucket', 'access_key', 'secret_key'];
$missing = [];
foreach ($required as $field) {
    if (trim((string) ($s3[$field] ?? '')) === '') {
        $missing[] = $field;
    }
}
$enabled = false;
$error = '';
try {
    $enabled = ObjectStorage::isEnabled();
} catch (Throwable $e) {
    $error = $e->getMessage();
}
$providers = \App\Services\StorageBackendService::providers();
$metrics = StorageOperationLog::aggregate($window);
$incomplete = CosMultipartService::listIncomplete(50);
$stale = 0;
$now = time();
foreach ($incomplete as $row) {
    if (strtotime((string) ($row['expires_at'] ?? '')) < $now) {
        $stale++;
    }
}
$migrationAnomalies = 0;
try {
    $migrationAnomalies = (int) Db::value(
        "SELECT COUNT(*) FROM storage_object_migrations WHERE status NOT IN ('completed','cancelled','skipped') AND updated_at < DATE_SUB(NOW(), INTERVAL 3600 SECOND)"
    );
} catch (Throwable) {
}
$recentEvents = StorageOperationLog::recent($recent);
$failures = array_values(array_filter($recentEvents, static fn (array $e): bool => in_array($e['result'] ?? '', ['failed', 'mismatch'], true)));
$output = [
    'tool' => 'bin/cos-diagnose.php',
    'generated_at' => date(DATE_ATOM),
    'provider' => 'cos',
    'storage_driver' => (string) config('storage.driver', 'local'),
    'enabled' => $enabled,
    'config_complete' => $missing === [],
    'missing_config_fields' => $missing,
    'config_error' => $error,
    'provider_status' => [
        'real_provider_verified' => (bool) ($providers['cos']['real_provider_verified'] ?? false),
        'production_approved' => (bool) ($providers['cos']['production_approved'] ?? false),
    ],
    'metrics' => $metrics,
    'incomplete_multipart' => count($incomplete),
    'stale_multipart' => $stale,
    'migration_stalled' => $migrationAnomalies,
    'recent_failures' => $failures,
    'recent_events_count' => count($recentEvents),
];
if (isset($options['json'])) {
    echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} else {
    echo 'COS 诊断：' . ($output['config_complete'] ? '配置完整' : '配置缺失（' . implode(',', $missing) . '）')
        . ' driver=' . $output['storage_driver']
        . ' enabled=' . ($enabled ? 'yes' : 'no')
        . ' incomplete_multipart=' . $output['incomplete_multipart']
        . ' stale_multipart=' . $output['stale_multipart']
        . ' migration_stalled=' . $output['migration_stalled']
        . ' recent_failures=' . count($failures) . "\n";
}
exit($output['config_complete'] ? 0 : 1);
