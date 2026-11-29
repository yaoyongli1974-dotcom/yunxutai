#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.3 监控告警闭环入口：采集指标 → 规则判断 → 去重 → 发送 → 记录 → 恢复通知。
 * 用法：php bin/alert-dispatcher.php [--snapshot=/path/snapshot.json] [--state=...] [--log=...] [--channel=log|webhook|none]
 * 退出码：0=无发送失败；1=存在告警发送失败（不把发送失败当成功）；2=采集失败。
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$argv = $argv ?? [];
$options = getopt('', ['snapshot::', 'state::', 'log::', 'channel::', 'help']);
if (in_array('--help', $argv, true) || isset($options['help'])) {
    fwrite(STDOUT, "用法：php bin/alert-dispatcher.php [--snapshot=文件] [--state=文件] [--log=文件] [--channel=log|webhook|none]\n");
    exit(0);
}
foreach (['state' => 'ALERT_STATE_FILE', 'log' => 'ALERT_LOG_FILE', 'channel' => 'ALERT_CHANNEL'] as $opt => $env) {
    if (isset($options[$opt]) && is_string($options[$opt])) {
        putenv($env . '=' . $options[$opt]);
    }
}

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\Alert\AlertDispatcher;
use App\Services\Monitoring\MetricsCollector;

try {
    $snapshotJson = null;
    if (isset($options['snapshot']) && is_string($options['snapshot'])) {
        $snapshotJson = @file_get_contents($options['snapshot']);
        if ($snapshotJson === false) {
            throw new RuntimeException('无法读取快照文件');
        }
    }
    $collected = MetricsCollector::collect($snapshotJson);
    $summary = AlertDispatcher::run($collected);
    fwrite(STDOUT, (string) json_encode([
        'captured_at' => $collected['captured_at'],
        'metrics_count' => count($collected['metrics']),
        'channel' => $summary['channel'],
        'firing_rules' => $summary['firing_rules'],
        'sent' => $summary['sent'],
        'failed' => $summary['failed'],
        'results' => $summary['results'],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
    exit($summary['failed'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR ' . get_class($e) . ': ' . hash('sha256', $e->getMessage()) . "\n");
    exit(2);
}
