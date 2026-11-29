<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 B 子进程：用同一 business_key 预约 Provider 请求。
 * 用法：php tests/concurrency/provider-request-reserve.php KEY OUTPUT_FILE
 */
define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\Ai\ProcessingException;
use App\Services\Ai\ProviderRequestRegistry;

$key = (string) ($argv[1] ?? '');
$out = (string) ($argv[2] ?? '');
if ($key === '' || $out === '') {
    fwrite(STDERR, "参数错误\n");
    exit(2);
}
try {
    $row = ProviderRequestRegistry::start($key, 'test-provider', 'text');
    $line = 'OK:' . $row['request_id'];
} catch (ProcessingException $e) {
    $line = 'BLOCKED:' . $e->category;
} catch (Throwable $e) {
    $line = 'ERROR:' . get_class($e);
}
file_put_contents($out, $line . "\n", FILE_APPEND | LOCK_EX);
exit(0);
