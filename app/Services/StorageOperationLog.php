<?php
declare(strict_types=1);

namespace App\Services;

/**
 * 对象存储结构化运行日志与只读聚合（v3.2.0 Phase 2.1）。
 *
 * 只记录白名单字段；不记录 AK/SK、完整签名 URL、私有文件内容或未脱敏对象键。
 * 日志为 JSONL，追加写入 storage/logs/storage-operations.jsonl；聚合只读最近时间窗口。
 */
final class StorageOperationLog
{
    private const ALLOWED_RESULTS = ['ok', 'failed', 'retry', 'aborted', 'verified', 'mismatch'];

    /** @param array<string,mixed> $context */
    public static function record(
        string $operation,
        string $provider,
        string $result,
        int $httpStatus,
        string $providerErrorCode,
        int $retryCount,
        int $durationMs,
        string $diskPath = '',
        array $context = []
    ): array {
        $event = [
            'event_id' => bin2hex(random_bytes(8)),
            'request_id' => (string) ($GLOBALS['request_id'] ?? ''),
            'tenant_id' => isset($context['tenant_id']) ? (int) $context['tenant_id'] : null,
            'file_id' => isset($context['file_id']) ? (int) $context['file_id'] : null,
            'object_key_hash' => $diskPath !== '' ? hash('sha256', $diskPath) : null,
            'operation' => preg_replace('/[^a-z0-9_.-]/', '', strtolower($operation)) ?: 'unknown',
            'provider' => preg_replace('/[^a-z0-9_-]/', '', strtolower($provider)) ?: 'unknown',
            'http_status' => max(0, min(999, $httpStatus)),
            'provider_error_code' => substr(preg_replace('/[^A-Za-z0-9_.-]/', '', $providerErrorCode) ?: '', 0, 64),
            'retry_count' => max(0, $retryCount),
            'duration_ms' => max(0, $durationMs),
            'result' => in_array($result, self::ALLOWED_RESULTS, true) ? $result : 'failed',
            'recorded_at' => date(DATE_ATOM),
        ];
        $path = self::path();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        return $event;
    }

    public static function path(): string
    {
        return (string) config('storage.operation_log_path', dirname(__DIR__, 2) . '/storage/logs/storage-operations.jsonl');
    }

    /**
     * 只读聚合最近窗口内的存储事件，输出可注入 AlertDispatcher 的指标。
     *
     * @return array<string,int|float>
     */
    public static function aggregate(?int $windowSeconds = 3600, ?int $now = null): array
    {
        $now ??= time();
        $since = $now - max(60, $windowSeconds ?? 3600);
        $path = self::path();
        $metrics = [
            'cos_operation_total' => 0,
            'cos_operation_failures' => 0,
            'cos_upload_failures' => 0,
            'cos_download_failures' => 0,
            'cos_delete_failures' => 0,
            'cos_head_failures' => 0,
            'cos_auth_failures' => 0,
            'cos_timeouts' => 0,
            'cos_5xx_errors' => 0,
            'cos_retry_total' => 0,
            'cos_retry_exhausted' => 0,
            'cos_checksum_mismatch' => 0,
            'cos_multipart_stale' => 0,
            'cos_migration_stalled' => 0,
            'cos_orphan_objects' => 0,
        ];
        if (is_file($path)) {
            $handle = @fopen($path, 'rb');
            if ($handle !== false) {
                while (($line = fgets($handle)) !== false) {
                    $row = json_decode(trim($line), true);
                    if (!is_array($row)) {
                        continue;
                    }
                    $ts = strtotime((string) ($row['recorded_at'] ?? ''));
                    if ($ts === false || $ts < $since) {
                        continue;
                    }
                    $result = (string) ($row['result'] ?? '');
                    $op = (string) ($row['operation'] ?? '');
                    $code = (string) ($row['provider_error_code'] ?? '');
                    $http = (int) ($row['http_status'] ?? 0);
                    $retries = (int) ($row['retry_count'] ?? 0);
                    $metrics['cos_operation_total']++;
                    $metrics['cos_retry_total'] += $retries;
                    if ($result === 'failed' || $result === 'mismatch') {
                        $metrics['cos_operation_failures']++;
                        if (str_contains($op, 'put') || str_contains($op, 'upload')) {
                            $metrics['cos_upload_failures']++;
                        }
                        if (str_contains($op, 'get') || str_contains($op, 'download')) {
                            $metrics['cos_download_failures']++;
                        }
                        if (str_contains($op, 'delete') || str_contains($op, 'abort')) {
                            $metrics['cos_delete_failures']++;
                        }
                        if (str_contains($op, 'head')) {
                            $metrics['cos_head_failures']++;
                        }
                    }
                    if ($http === 401 || $http === 403 || str_contains(strtolower($code), 'accessdenied')
                        || str_contains(strtolower($code), 'signature')) {
                        $metrics['cos_auth_failures']++;
                    }
                    if (str_contains(strtolower($code), 'timeout') || $code === 'ETIMEDOUT') {
                        $metrics['cos_timeouts']++;
                    }
                    if ($http >= 500 && $http <= 599) {
                        $metrics['cos_5xx_errors']++;
                    }
                    if ($result === 'failed' && $retries > 0 && ($http >= 500 || str_contains(strtolower($code), 'timeout'))) {
                        $metrics['cos_retry_exhausted']++;
                    }
                    if ($result === 'mismatch') {
                        $metrics['cos_checksum_mismatch']++;
                    }
                }
                fclose($handle);
            }
        }
        // 从数据库补充 Multipart 滞留与迁移卡住数量；表缺失时安全返回 0。
        try {
            $metrics['cos_multipart_stale'] = (int) \App\Core\Db::value(
                "SELECT COUNT(*) FROM storage_multipart_uploads
                 WHERE state NOT IN ('COMPLETED','ABORTED','EXPIRED')
                   AND expires_at IS NOT NULL AND expires_at < NOW()"
            );
        } catch (\Throwable) {
        }
        try {
            $metrics['cos_migration_stalled'] = (int) \App\Core\Db::value(
                "SELECT COUNT(*) FROM storage_object_migrations
                 WHERE status NOT IN ('completed','cancelled','skipped')
                   AND updated_at < DATE_SUB(NOW(), INTERVAL 3600 SECOND)"
            );
        } catch (\Throwable) {
        }
        return $metrics;
    }

    /** @return list<array<string,mixed>> 最近 N 条事件（只读，已脱敏字段） */
    public static function recent(int $limit = 20): array
    {
        $path = self::path();
        if (!is_file($path)) {
            return [];
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $out = [];
        foreach (array_slice($lines, -max(1, min(500, $limit))) as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $out[] = $row;
            }
        }
        return array_reverse($out);
    }
}
