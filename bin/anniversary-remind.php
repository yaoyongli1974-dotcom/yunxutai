#!/usr/bin/env php
<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\AnniversaryReminderService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', ['date::', 'days::', 'dry-run']);
$date = isset($options['date']) && is_string($options['date']) ? trim($options['date']) : null;
$dryRun = isset($options['dry-run']);

$leadDays = [7, 0];
if (isset($options['days']) && is_string($options['days']) && trim($options['days']) !== '') {
    $leadDays = array_values(array_filter(
        array_map(static fn (string $v): int => (int) trim($v), explode(',', $options['days'])),
        static fn (int $d): bool => $d >= 0 && $d <= 60
    ));
}

$result = AnniversaryReminderService::dispatchDueReminders($date, $leadDays, $dryRun);
echo json_encode([
    'date' => $result['date'],
    'lead_days' => $leadDays,
    'dry_run' => $result['dry_run'],
    'matched' => $result['matched'],
    'sent' => $result['sent'],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
