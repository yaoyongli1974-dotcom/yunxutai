<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\ObjectStorage;
use App\Core\Storage;
use RuntimeException;
use Throwable;

/**
 * 跨存储后端迁移状态机（v2.8）。
 *
 * 设计目标：
 * - 每个 (资源, 组件, 源后端, 目标后端) 一条持久任务，重复执行幂等；
 * - 主档案与原始副本是两条独立任务，任何一个失败都不得提交数据库归属；
 * - 只有目标对象“实际读回内容”的大小与 SHA-256 与源一致才允许更新归属；
 * - 数据库归属使用行锁 + 条件更新 + 影响行数校验，提交不明确时绝不删除源对象；
 * - 源对象删除失败/结果未知进入 source_cleanup_pending，可重试，不计为完成；
 * - 所有关键阶段写审计，支持按单条/批次恢复。
 *
 * 状态机（storage_object_migrations.status）：
 *   pending -> source_verified -> target_uploaded -> target_verified
 *           -> metadata_committed -> [source_cleanup_pending] -> completed
 *   失败：retryable_failed（可重试） / manual_review_required（需人工核验）
 */
final class StorageMigrationService
{
    public const MAIN = 'main';
    public const ORIGINAL = 'original';

    public const TERMINAL = ['completed', 'skipped', 'cancelled'];
    /** 可被 resume/retry 继续推进的状态 */
    public const RESUMABLE = [
        'pending', 'source_verified', 'target_uploaded', 'target_verified',
        'metadata_committed', 'source_cleanup_pending', 'retryable_failed',
    ];

    private const LOCK_SECONDS = 900;
    private const MAX_CLEANUP_ATTEMPTS = 5;

    /** @return array<string,string> */
    public static function statusLabels(): array
    {
        return [
            'pending' => '待处理',
            'source_verified' => '源已校验',
            'target_uploaded' => '目标已上传',
            'target_verified' => '目标已校验',
            'metadata_committed' => '归属已提交',
            'source_cleanup_pending' => '源清理待处理',
            'completed' => '已完成',
            'retryable_failed' => '可重试失败',
            'manual_review_required' => '需人工核验',
            'skipped' => '已跳过',
            'cancelled' => '已安全终止',
        ];
    }

    public static function taskKey(string $type, int $resourceId, string $component, int $fromId, int $toId): string
    {
        return sprintf('%s:%d:%s:%d>%d', $type, $resourceId, $component, $fromId, $toId);
    }

    /**
     * 幂等创建任务；并发下唯一键冲突时复用已存在任务。
     *
     * @return array<string,mixed>
     */
    public static function ensureTask(
        string $type,
        int $resourceId,
        string $component,
        int $fromId,
        int $toId,
        string $batchId = ''
    ): array {
        $key = self::taskKey($type, $resourceId, $component, $fromId, $toId);
        $row = Db::fetch('SELECT * FROM storage_object_migrations WHERE task_key = ? LIMIT 1', [$key]);
        if ($row !== null) {
            if ($batchId !== '' && (string) $row['batch_id'] === '') {
                Db::update('storage_object_migrations', ['batch_id' => $batchId], 'id = ?', [(int) $row['id']]);
                $row['batch_id'] = $batchId;
            }
            return $row;
        }
        $descriptor = self::descriptor($type);
        $meta = self::resourceRow($type, $resourceId);
        $diskPath = $meta === null ? '' : self::componentDiskPath($descriptor, $meta, $component);
        $from = StorageBackendService::find($fromId);
        $to = StorageBackendService::find($toId);
        try {
            Db::insert('storage_object_migrations', [
                'task_key' => $key,
                'batch_id' => $batchId,
                'resource_type' => $type,
                'resource_id' => $resourceId,
                'component' => $component,
                'source_backend_id' => $fromId,
                'target_backend_id' => $toId,
                'source_key' => $diskPath === '' ? sprintf('#%s:%d:%s', $type, $resourceId, $component) : ObjectStorage::objectKey($diskPath, $from),
                'target_key' => $diskPath === '' ? sprintf('#%s:%d:%s', $type, $resourceId, $component) : ObjectStorage::objectKey($diskPath, $to),
                'disk_path' => $diskPath,
                'expected_size' => $diskPath === '' ? 0 : (int) (self::componentExpected($descriptor, $meta, $component)['size']),
                'expected_sha256' => $diskPath === '' ? null : self::componentExpected($descriptor, $meta, $component)['sha256'],
                'status' => 'pending',
            ]);
        } catch (Throwable $e) {
            // 并发创建：唯一键冲突视为成功，复用先创建的任务。
            $row = Db::fetch('SELECT * FROM storage_object_migrations WHERE task_key = ? LIMIT 1', [$key]);
            if ($row === null) {
                throw $e;
            }
            return $row;
        }
        $created = Db::fetch('SELECT * FROM storage_object_migrations WHERE task_key = ? LIMIT 1', [$key]) ?? [];
        if ($created !== []) {
            Audit::log('storage.backends.task_created', 'storage_object_migration', (int) $created['id'], [
                'task_key' => $key,
                'resource_type' => $type,
                'resource_id' => $resourceId,
                'component' => $component,
                'from_backend' => $fromId,
                'to_backend' => $toId,
            ]);
        }
        return $created;
    }

    /**
     * 列出需要迁移的资源 ID（主档案 + 原始副本由资源级流程统一编排）。
     *
     * @return list<int>
     */
    public static function candidateResourceIds(string $type, int $fromId, int $limit): array
    {
        $descriptor = self::descriptor($type);
        $rows = Db::fetchAll(
            sprintf(
                'SELECT id FROM %s WHERE storage_backend_id = ? AND storage_driver = \'s3\' AND %s ORDER BY id ASC LIMIT %d',
                $descriptor['table'],
                $descriptor['active_filter'],
                max(1, min(500, $limit))
            ),
            [$fromId]
        );
        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * 迁移一个资源（主档案 + 原始副本）。返回结构化结果。
     *
     * @param array{delete_source?:bool,verify_only?:bool,batch_id?:string} $opts
     * @return array{ok:bool,status:string,error:?string,components:array<string,mixed>}
     */
    public static function processResource(string $type, int $resourceId, int $fromId, int $toId, array $opts = []): array
    {
        $deleteSource = (bool) ($opts['delete_source'] ?? false);
        $verifyOnly = (bool) ($opts['verify_only'] ?? false);
        $batchId = (string) ($opts['batch_id'] ?? '');
        $descriptor = self::descriptor($type);
        $row = self::resourceRow($type, $resourceId);
        if ($row === null) {
            return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_RESOURCE_MISSING', 'components' => []];
        }
        $from = StorageBackendService::find($fromId);
        $to = StorageBackendService::find($toId);
        if ($from === null || $to === null) {
            return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_BACKEND_MISSING', 'components' => []];
        }
        if ((string) $to['status'] !== 'active') {
            return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_TARGET_NOT_ACTIVE', 'components' => []];
        }
        $currentBackend = $row['storage_backend_id'] === null ? null : (int) $row['storage_backend_id'];
        $components = [];
        foreach (self::components($descriptor, $row) as $component) {
            $task = self::ensureTask($type, $resourceId, $component['component'], $fromId, $toId, $batchId);
            if ($task === []) {
                $components[$component['component']] = ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_TASK_CREATE'];
                continue;
            }
            $result = self::runTask($task, $component, $from, $to, $verifyOnly);
            $components[$component['component']] = $result;
            if ((string) $result['status'] === 'cancelled') {
                return ['ok' => false, 'status' => 'cancelled', 'error' => 'E_CANCELLED', 'components' => $components];
            }
        }

        if ($verifyOnly) {
            $ok = $components !== [] && array_reduce(
                $components,
                static fn (bool $carry, array $item): bool => $carry && $item['ok'],
                true
            );
            return ['ok' => $ok, 'status' => $ok ? 'target_verified' : 'retryable_failed', 'error' => $ok ? null : 'E_VERIFY_FAILED', 'components' => $components];
        }

        // 人工跳过是终态：不再推进该资源，避免把未迁移组件误当成可提交归属。
        foreach ($components as $result) {
            if ((string) $result['status'] === 'skipped') {
                return ['ok' => false, 'status' => 'skipped', 'error' => 'E_COMPONENT_SKIPPED', 'components' => $components];
            }
        }

        // 只有所有组件都达到 target_verified/metadata_committed/completed 才允许提交归属。
        $allVerified = true;
        foreach ($components as $result) {
            if (!$result['ok'] || !in_array($result['status'], ['target_verified', 'metadata_committed', 'source_cleanup_pending', 'completed'], true)) {
                $allVerified = false;
                break;
            }
        }
        if (!$allVerified) {
            return ['ok' => false, 'status' => 'retryable_failed', 'error' => 'E_COMPONENT_NOT_VERIFIED', 'components' => $components];
        }

        // 安全终止：提交归属前必须重新检查终止请求，绝不能在上传完成后继续写归属或删源。
        // 只有尚未提交归属的任务才响应终止；已提交/待清理任务必须继续完成清理，避免源对象泄漏。
        $preCommitStatuses = ['pending', 'source_verified', 'target_uploaded', 'target_verified', 'retryable_failed'];
        foreach ($components as $name => $result) {
            $task = Db::fetch(
                'SELECT id, status, cancel_requested_at FROM storage_object_migrations WHERE task_key = ? LIMIT 1',
                [self::taskKey($type, $resourceId, (string) $name, $fromId, $toId)]
            );
            if ($task === null) {
                continue;
            }
            $taskStatus = (string) $task['status'];
            if ($taskStatus === 'cancelled'
                || (in_array($taskStatus, $preCommitStatuses, true) && $task['cancel_requested_at'] !== null)) {
                if ($taskStatus !== 'cancelled') {
                    self::cancelTask((int) $task['id'], '提交归属前收到终止请求');
                }
                return [
                    'ok' => false,
                    'status' => 'cancelled',
                    'error' => 'E_CANCELLED',
                    'components' => $components,
                ];
            }
        }

        if ($currentBackend === $toId) {
            // 上次已提交归属（可发生在提交后中断）：只补齐任务状态，不重复写库。
            self::markCommitted($type, $resourceId, $fromId, $toId);
            $commitStatus = 'already_committed';
        } elseif ($currentBackend !== $fromId) {
            self::markManualReview($type, $resourceId, $fromId, $toId, 'E_CONCURRENT_MIGRATION', '数据库归属已不是源后端，可能有并发迁移');
            return [
                'ok' => false,
                'status' => 'manual_review_required',
                'error' => 'E_CONCURRENT_MIGRATION',
                'components' => $components,
            ];
        } else {
            $committed = self::commitOwnership($type, $resourceId, $fromId, $toId);
            if (!$committed['ok']) {
                self::markManualReview($type, $resourceId, $fromId, $toId, (string) $committed['error'], '归属提交未生效');
                return ['ok' => false, 'status' => 'manual_review_required', 'error' => $committed['error'], 'components' => $components];
            }
            $commitStatus = 'committed';
        }

        // 源清理请求可能来自本次 --delete-source，也可能来自此前已持久化的清理状态。
        // 后一种情况必须继续推进清理，绝不能因为本次没带 --delete-source 就假报 completed。
        $cleanupRequested = $deleteSource;
        $taskRows = [];
        foreach ($components as $name => $result) {
            $task = Db::fetch(
                'SELECT * FROM storage_object_migrations WHERE task_key = ? LIMIT 1',
                [self::taskKey($type, $resourceId, (string) $name, $fromId, $toId)]
            );
            if ($task === null) {
                continue;
            }
            $taskRows[$name] = $task;
            if ((string) ($task['source_cleanup_status'] ?? 'not_requested') !== 'not_requested') {
                $cleanupRequested = true;
            }
        }

        if ($cleanupRequested) {
            $cleanup = [];
            $ok = true;
            foreach ($taskRows as $name => $task) {
                if (!$deleteSource && (string) $task['source_cleanup_status'] === 'not_requested') {
                    continue;
                }
                $cleanup[$name] = self::cleanupTask((int) $task['id']);
                if (!$cleanup[$name]['ok']) {
                    $ok = false;
                }
            }
            return [
                'ok' => $ok,
                'status' => $ok ? 'completed' : 'source_cleanup_pending',
                'error' => $ok ? null : 'E_SOURCE_CLEANUP_PENDING',
                'components' => $components,
                'cleanup' => $cleanup,
                'commit' => $commitStatus,
            ];
        }

        // 默认保留源数据：目标校验 + 归属提交完成即视为迁移完成（mirror）。
        foreach ($components as $name => $result) {
            Db::update('storage_object_migrations', [
                'status' => 'completed',
                'completed_at' => date('Y-m-d H:i:s'),
            ], "task_key = ? AND status IN ('target_verified','metadata_committed','source_cleanup_pending')
                AND source_cleanup_status = 'not_requested'", [
                self::taskKey($type, $resourceId, (string) $name, $fromId, $toId),
            ]);
        }
        Audit::log('storage.backends.migrated', $descriptor['table'], $resourceId, [
            'from_backend' => $fromId,
            'to_backend' => $toId,
            'keep_source' => true,
            'commit' => $commitStatus,
        ]);

        return ['ok' => true, 'status' => 'completed', 'error' => null, 'components' => $components, 'commit' => $commitStatus];
    }

    /**
     * 推进单条任务到 target_verified（不上媒体归属）。
     *
     * @param array<string,mixed> $task
     * @param array<string,mixed> $component
     * @param array<string,mixed> $from
     * @param array<string,mixed> $to
     * @return array{ok:bool,status:string,error:?string,detail:?string}
     */
    public static function runTask(array $task, array $component, array $from, array $to, bool $verifyOnly): array
    {
        $taskId = (int) $task['id'];
        if ((string) $task['status'] === 'cancelled') {
            return ['ok' => false, 'status' => 'cancelled', 'error' => 'E_CANCELLED', 'detail' => '任务已安全终止'];
        }
        if (in_array((string) $task['status'], self::TERMINAL, true)) {
            return ['ok' => true, 'status' => (string) $task['status'], 'error' => null, 'detail' => 'already_terminal'];
        }
        if (!self::claim($taskId)) {
            return ['ok' => false, 'status' => 'running', 'error' => 'E_TASK_LOCKED', 'detail' => '另一个进程正在处理该任务'];
        }
        $task = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ? LIMIT 1', [$taskId]) ?? $task;
        Audit::log('storage.backends.task_started', 'storage_object_migration', $taskId, [
            'status' => (string) $task['status'],
            'mode' => $verifyOnly ? 'verify_only' : 'advance',
        ]);
        if (self::cancelIfRequested($taskId)) {
            return ['ok' => false, 'status' => 'cancelled', 'error' => 'E_CANCELLED', 'detail' => '收到终止请求'];
        }
        try {
            return $verifyOnly
                ? self::verifyTaskObjects($task, $component, $from, $to)
                : self::advanceTask($task, $component, $from, $to);
        } catch (Throwable $e) {
            self::failTask($taskId, 'E_UNEXPECTED', mb_substr($e->getMessage(), 0, 200));
            return ['ok' => false, 'status' => 'retryable_failed', 'error' => 'E_UNEXPECTED', 'detail' => mb_substr($e->getMessage(), 0, 200)];
        } finally {
            Db::update('storage_object_migrations', ['locked_until' => null], 'id = ?', [$taskId]);
        }
    }

    /**
     * 校验源对象与目标对象内容（只读，不上传、不写归属）。
     *
     * @param array<string,mixed> $task
     * @param array<string,mixed> $component
     * @param array<string,mixed> $from
     * @param array<string,mixed> $to
     * @return array{ok:bool,status:string,error:?string,detail:?string}
     */
    private static function verifyTaskObjects(array $task, array $component, array $from, array $to): array
    {
        $source = self::resolveSource($component, $from, $task);
        if (!$source['ok']) {
            return self::failTask((int) $task['id'], (string) $source['error'], (string) ($source['detail'] ?? ''), true);
        }
        $expected = self::expectedFor($task, $component);
        if ($expected['sha256'] !== '' && !hash_equals($expected['sha256'], (string) $source['sha256'])) {
            return self::failTask((int) $task['id'], 'E_SOURCE_CHECKSUM_MISMATCH', '源对象内容与数据库摘要不一致', true);
        }
        $target = ObjectStorage::verifyObject((string) $component['disk_path'], $to);
        $ok = $target['status'] === 'verified'
            && (int) $target['size'] === (int) $source['size']
            && hash_equals((string) $source['sha256'], (string) $target['sha256']);
        Db::update('storage_object_migrations', [
            'actual_size' => (int) $target['size'],
            'actual_sha256' => $target['sha256'],
            'status' => $ok ? 'target_verified' : 'retryable_failed',
            'error_code' => $ok ? null : ('E_TARGET_' . strtoupper((string) $target['status'])),
            'detail' => $ok ? null : mb_substr((string) $target['error'], 0, 300),
            'verified_at' => $ok ? date('Y-m-d H:i:s') : null,
        ], 'id = ?', [(int) $task['id']]);
        if ($ok) {
            Audit::log('storage.backends.target_verified', 'storage_object_migration', (int) $task['id'], [
                'size' => (int) $target['size'],
                'sha256' => $target['sha256'],
                'mode' => 'verify_only',
            ]);
        }
        return [
            'ok' => $ok,
            'status' => $ok ? 'target_verified' : 'retryable_failed',
            'error' => $ok ? null : 'E_TARGET_VERIFY',
            'detail' => $ok ? null : (string) $target['error'],
        ];
    }

    /**
     * 正向推进：源校验 -> 目标上传 -> 目标回读校验。
     *
     * @param array<string,mixed> $task
     * @param array<string,mixed> $component
     * @param array<string,mixed> $from
     * @param array<string,mixed> $to
     * @return array{ok:bool,status:string,error:?string,detail:?string}
     */
    private static function advanceTask(array $task, array $component, array $from, array $to): array
    {
        $taskId = (int) $task['id'];
        $status = (string) $task['status'];

        // 1) 源校验
        if (in_array($status, ['pending', 'retryable_failed'], true)) {
            $source = self::resolveSource($component, $from, $task);
            if (!$source['ok']) {
                return self::failTask($taskId, (string) $source['error'], (string) ($source['detail'] ?? ''), (string) $source['error'] === 'E_SOURCE_MISSING');
            }
            $expected = self::expectedFor($task, $component);
            if ($expected['sha256'] !== '' && !hash_equals($expected['sha256'], (string) $source['sha256'])) {
                return self::failTask($taskId, 'E_SOURCE_CHECKSUM_MISMATCH', '源对象内容与数据库摘要不一致', true);
            }
            Db::update('storage_object_migrations', [
                'expected_size' => (int) $source['size'],
                'expected_sha256' => (string) $source['sha256'],
                'status' => 'source_verified',
                'error_code' => null,
                'detail' => null,
                'started_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$taskId]);
            $status = 'source_verified';
            $task['expected_sha256'] = (string) $source['sha256'];
            $task['expected_size'] = (int) $source['size'];
        }

        // 2) 目标上传（已存在且内容一致时幂等跳过）
        if (in_array($status, ['source_verified', 'target_uploaded'], true)) {
            $existing = ObjectStorage::verifyObject((string) $component['disk_path'], $to);
            $expectedSha = (string) ($task['expected_sha256'] ?? '');
            $expectedSize = (int) ($task['expected_size'] ?? 0);
            if ($existing['status'] === 'verified'
                && (int) $existing['size'] === $expectedSize
                && ($expectedSha === '' || hash_equals($expectedSha, (string) $existing['sha256']))) {
                Db::update('storage_object_migrations', [
                    'status' => 'target_verified',
                    'actual_size' => (int) $existing['size'],
                    'actual_sha256' => $existing['sha256'],
                    'verified_at' => date('Y-m-d H:i:s'),
                ], 'id = ?', [$taskId]);
                return ['ok' => true, 'status' => 'target_verified', 'error' => null, 'detail' => 'already_uploaded'];
            }

            if (self::cancelIfRequested($taskId)) {
                return ['ok' => false, 'status' => 'cancelled', 'error' => 'E_CANCELLED', 'detail' => '收到终止请求'];
            }
            $source = self::resolveSource($component, $from, $task);
            if (!$source['ok']) {
                return self::failTask($taskId, (string) $source['error'], (string) ($source['detail'] ?? ''), true);
            }
            $localFile = (string) $source['local_path'];
            $cleanupLocal = (bool) $source['temporary'];
            try {
                ObjectStorage::putObject((string) $component['disk_path'], $localFile, (string) $component['mime'], $to);
            } catch (Throwable $e) {
                return self::failTask($taskId, 'E_TARGET_UPLOAD', mb_substr($e->getMessage(), 0, 200));
            } finally {
                if ($cleanupLocal && is_file($localFile)) {
                    @unlink($localFile);
                }
            }
            Db::update('storage_object_migrations', ['status' => 'target_uploaded'], 'id = ?', [$taskId]);
            Audit::log('storage.backends.target_uploaded', 'storage_object_migration', $taskId, [
                'target_backend' => (int) $task['target_backend_id'],
                'size' => $expectedSize,
            ]);
            $status = 'target_uploaded';
        }

        // 3) 目标回读校验：实际字节 + SHA-256，绝不把 ETag 当作内容摘要
        if ($status === 'target_uploaded') {
            $target = ObjectStorage::verifyObject((string) $component['disk_path'], $to);
            $expectedSha = (string) ($task['expected_sha256'] ?? '');
            $expectedSize = (int) ($task['expected_size'] ?? 0);
            if ($target['status'] !== 'verified') {
                return self::failTask($taskId, 'E_TARGET_VERIFY', '目标对象无法读回：' . $target['status']);
            }
            if ((int) $target['size'] !== $expectedSize) {
                return self::failTask($taskId, 'E_TARGET_SIZE_MISMATCH', sprintf('目标 %d 字节，期望 %d 字节', (int) $target['size'], $expectedSize));
            }
            if ($expectedSha !== '' && !hash_equals($expectedSha, (string) $target['sha256'])) {
                return self::failTask($taskId, 'E_TARGET_CHECKSUM_MISMATCH', '目标对象内容 SHA-256 与源不一致');
            }
            Db::update('storage_object_migrations', [
                'actual_size' => (int) $target['size'],
                'actual_sha256' => $target['sha256'],
                'status' => 'target_verified',
                'verified_at' => date('Y-m-d H:i:s'),
                'error_code' => null,
                'detail' => null,
            ], 'id = ?', [$taskId]);
            return ['ok' => true, 'status' => 'target_verified', 'error' => null, 'detail' => null];
        }

        if ($status === 'target_verified') {
            return ['ok' => true, 'status' => 'target_verified', 'error' => null, 'detail' => null];
        }

        if (in_array($status, ['metadata_committed', 'source_cleanup_pending'], true)) {
            return ['ok' => true, 'status' => $status, 'error' => null, 'detail' => null];
        }

        return self::failTask($taskId, 'E_STATE_UNKNOWN', '无法识别的任务状态：' . $status, true);
    }

    /**
     * 清理源对象（只在归属已提交且目标已校验后允许）。
     *
     * @return array{ok:bool,status:string,error:?string}
     */
    public static function cleanupTask(int $taskId): array
    {
        $task = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ? LIMIT 1', [$taskId]);
        if ($task === null) {
            return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_TASK_MISSING'];
        }
        $status = (string) $task['status'];
        if (!in_array($status, ['metadata_committed', 'source_cleanup_pending', 'completed'], true)) {
            return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_NOT_COMMITTED'];
        }
        if ($status === 'completed' && (string) $task['source_cleanup_status'] === 'not_requested') {
            return ['ok' => true, 'status' => 'completed', 'error' => null];
        }
        $from = StorageBackendService::find((int) $task['source_backend_id']);
        if ($from === null) {
            return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_SOURCE_BACKEND_MISSING'];
        }
        if (!self::claim($taskId)) {
            return ['ok' => false, 'status' => 'running', 'error' => 'E_TASK_LOCKED'];
        }
        try {
            // 归属一旦提交，终止请求不再生效：必须继续完成源清理，否则源对象会永久泄漏。
            // 未提交任务的终止由 cancelTasks / 提交前安全检查点负责。
            // 删除前先确认目标仍然完整；目标不可读时绝不删除源。
            $target = StorageBackendService::find((int) $task['target_backend_id']);
            if ($target === null) {
                return self::failCleanup($taskId, 'E_TARGET_BACKEND_MISSING');
            }
            $verify = ObjectStorage::verifyObject((string) $task['disk_path'], $target);
            if ($verify['status'] !== 'verified'
                || (int) $verify['size'] !== (int) $task['expected_size']
                || (string) $verify['sha256'] !== (string) $task['expected_sha256']) {
                return self::failCleanup($taskId, 'E_TARGET_NOT_VERIFIED');
            }
            $result = ObjectStorage::deleteObjectResult((string) $task['disk_path'], $from);
            $cleanupStatus = (string) $result['status'];
            if ($cleanupStatus === 'unknown') {
                // 结果未知：用 HEAD 复核，绝不当作删除成功。
                $head = ObjectStorage::headObject((string) $task['disk_path'], $from);
                $cleanupStatus = $head['status'] === 'missing' ? 'not_found' : 'unknown';
            }
            if (in_array($cleanupStatus, ['deleted', 'not_found'], true)) {
                Db::update('storage_object_migrations', [
                    'status' => 'completed',
                    'source_cleanup_status' => $cleanupStatus,
                    'cleanup_attempts' => (int) $task['cleanup_attempts'] + 1,
                    'completed_at' => date('Y-m-d H:i:s'),
                    'error_code' => null,
                    'detail' => null,
                ], 'id = ?', [$taskId]);
                Audit::log('storage.backends.source_cleanup', 'storage_object_migration', $taskId, [
                    'source_key' => (string) $task['source_key'],
                    'result' => $cleanupStatus,
                    'from_backend' => (int) $task['source_backend_id'],
                ]);
                return ['ok' => true, 'status' => 'completed', 'error' => null];
            }
            return self::failCleanup($taskId, 'E_SOURCE_DELETE_' . strtoupper($cleanupStatus));
        } finally {
            Db::update('storage_object_migrations', ['locked_until' => null], 'id = ?', [$taskId]);
        }
    }

    /**
     * 批次/单条恢复入口：把可恢复任务继续推进（含清理阶段）。
     *
     * @param array{type?:string,from?:int,to?:int,batch?:string,id?:int,limit?:int,delete_source?:bool,failed_only?:bool} $filter
     * @return array{processed:int,completed:int,failed:int,results:list<array<string,mixed>>}
     */
    public static function resume(array $filter): array
    {
        $limit = max(1, min(500, (int) ($filter['limit'] ?? 50)));
        $statuses = !empty($filter['failed_only']) ? ['retryable_failed'] : self::RESUMABLE;
        $sql = 'SELECT * FROM storage_object_migrations WHERE status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
        $params = $statuses;
        if (!empty($filter['from'])) {
            $sql .= ' AND source_backend_id = ?';
            $params[] = (int) $filter['from'];
        }
        if (!empty($filter['to'])) {
            $sql .= ' AND target_backend_id = ?';
            $params[] = (int) $filter['to'];
        }
        if (!empty($filter['batch'])) {
            $sql .= ' AND batch_id = ?';
            $params[] = (string) $filter['batch'];
        }
        if (!empty($filter['type'])) {
            $sql .= ' AND resource_type = ?';
            $params[] = (string) $filter['type'];
        }
        if (!empty($filter['id'])) {
            $sql .= ' AND id = ?';
            $params[] = (int) $filter['id'];
        }
        $sql .= ' ORDER BY id ASC LIMIT ' . $limit;
        $tasks = Db::fetchAll($sql, $params);

        $processed = 0;
        $completed = 0;
        $failed = 0;
        $results = [];
        foreach ($tasks as $task) {
            $processed++;
            $type = (string) $task['resource_type'];
            $resourceId = (int) $task['resource_id'];
            $fromId = (int) $task['source_backend_id'];
            $toId = (int) $task['target_backend_id'];
            $result = self::processResource($type, $resourceId, $fromId, $toId, [
                'delete_source' => (bool) ($filter['delete_source'] ?? false),
                'batch_id' => (string) ($task['batch_id'] ?? ''),
            ]);
            if ($result['ok']) {
                $completed++;
            } else {
                $failed++;
            }
            $results[] = ['task_id' => (int) $task['id'], 'resource_id' => $resourceId] + $result;
        }
        return ['processed' => $processed, 'completed' => $completed, 'failed' => $failed, 'results' => $results];
    }

    /**
     * 将 retryable_failed 重置为 pending，允许重试。
     *
     * @param array{from?:int,to?:int,batch?:string,id?:int,limit?:int} $filter
     */
    public static function resetRetryable(array $filter): int
    {
        $limit = max(1, min(500, (int) ($filter['limit'] ?? 200)));
        $sql = "SELECT id FROM storage_object_migrations WHERE status = 'retryable_failed'";
        $params = [];
        if (!empty($filter['from'])) {
            $sql .= ' AND source_backend_id = ?';
            $params[] = (int) $filter['from'];
        }
        if (!empty($filter['to'])) {
            $sql .= ' AND target_backend_id = ?';
            $params[] = (int) $filter['to'];
        }
        if (!empty($filter['batch'])) {
            $sql .= ' AND batch_id = ?';
            $params[] = (string) $filter['batch'];
        }
        if (!empty($filter['id'])) {
            $sql .= ' AND id = ?';
            $params[] = (int) $filter['id'];
        }
        $sql .= ' ORDER BY id ASC LIMIT ' . $limit;
        $ids = array_map(static fn (array $row): int => (int) $row['id'], Db::fetchAll($sql, $params));
        if ($ids === []) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return Db::update('storage_object_migrations', [
            'status' => 'pending',
            'error_code' => null,
            'detail' => null,
            'locked_until' => null,
        ], "id IN ({$in}) AND status = 'retryable_failed'", $ids);
    }

    /**
     * 人工核验后显式处置 manual_review_required 任务。
     *
     * - requeue：清空错误/锁/终止请求，回到 pending，等待下一次 resume/retry；
     * - skip：仅当资源归属仍在源后端时允许，标记 skipped 并保留源对象，避免误判为已迁移。
     *
     * @return array{ok:bool,status:string,error:?string}
     */
    public static function resolveManualReview(int $taskId, string $resolution, ?int $actorId = null): array
    {
        $resolution = strtolower(trim($resolution));
        if (!in_array($resolution, ['requeue', 'skip'], true)) {
            return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_RESOLUTION_INVALID'];
        }
        $task = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ? LIMIT 1', [$taskId]);
        if ($task === null) {
            return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_TASK_MISSING'];
        }
        if ((string) $task['status'] !== 'manual_review_required') {
            return ['ok' => false, 'status' => (string) $task['status'], 'error' => 'E_NOT_MANUAL_REVIEW'];
        }

        if ($resolution === 'skip') {
            $type = (string) $task['resource_type'];
            if (in_array($type, ['archive_file', 'media'], true)) {
                $resource = self::resourceRow($type, (int) $task['resource_id']);
                $fromId = (int) $task['source_backend_id'];
                $current = $resource === null || $resource['storage_backend_id'] === null
                    ? null
                    : (int) $resource['storage_backend_id'];
                if ($resource === null || $current !== $fromId) {
                    return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_OWNERSHIP_COMMITTED'];
                }
            }
            $affected = Db::update('storage_object_migrations', [
                'status' => 'skipped',
                'error_code' => null,
                'detail' => '人工核验后标记跳过；源对象保留',
                'locked_until' => null,
                'cancel_requested_at' => null,
                'completed_at' => date('Y-m-d H:i:s'),
            ], "id = ? AND status = 'manual_review_required'", [$taskId]);
            if ($affected !== 1) {
                return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_STATE_CHANGED'];
            }
            Audit::log('storage.backends.manual_review_skipped', 'storage_object_migration', $taskId, [
                'resource_type' => (string) $task['resource_type'],
                'resource_id' => (int) $task['resource_id'],
                'component' => (string) $task['component'],
                'from_backend' => (int) $task['source_backend_id'],
                'to_backend' => (int) $task['target_backend_id'],
            ], $actorId);
            return ['ok' => true, 'status' => 'skipped', 'error' => null];
        }

        $affected = Db::update('storage_object_migrations', [
            'status' => 'pending',
            'error_code' => null,
            'detail' => '人工核验后重新排队',
            'locked_until' => null,
            'cancel_requested_at' => null,
        ], "id = ? AND status = 'manual_review_required'", [$taskId]);
        if ($affected !== 1) {
            return ['ok' => false, 'status' => 'manual_review_required', 'error' => 'E_STATE_CHANGED'];
        }
        Audit::log('storage.backends.manual_review_requeued', 'storage_object_migration', $taskId, [
            'resource_type' => (string) $task['resource_type'],
            'resource_id' => (int) $task['resource_id'],
            'component' => (string) $task['component'],
            'from_backend' => (int) $task['source_backend_id'],
            'to_backend' => (int) $task['target_backend_id'],
        ], $actorId);
        return ['ok' => true, 'status' => 'pending', 'error' => null];
    }

    /**
     * 请求安全终止迁移任务。
     *
     * 只允许终止尚未提交数据库归属的任务；已提交归属的任务必须继续完成清理或人工处理。
     * 运行中的任务不会在外部对象操作中途被打断，而是在下一个安全检查点停止。
     *
     * @param array{id?:int,batch?:string,from?:int,to?:int,type?:string,limit?:int} $filter
     * @return array{requested:int,cancelled:int,pending:int,blocked:int}
     */
    public static function cancelTasks(array $filter, bool $apply = false): array
    {
        $preCommit = ['pending', 'source_verified', 'target_uploaded', 'target_verified', 'retryable_failed'];
        $sql = 'SELECT id, status, locked_until FROM storage_object_migrations WHERE status IN ('
            . implode(',', array_fill(0, count($preCommit), '?')) . ')';
        $params = $preCommit;
        if (!empty($filter['id'])) {
            $sql .= ' AND id = ?';
            $params[] = (int) $filter['id'];
        }
        if (!empty($filter['batch'])) {
            $sql .= ' AND batch_id = ?';
            $params[] = (string) $filter['batch'];
        }
        if (!empty($filter['from'])) {
            $sql .= ' AND source_backend_id = ?';
            $params[] = (int) $filter['from'];
        }
        if (!empty($filter['to'])) {
            $sql .= ' AND target_backend_id = ?';
            $params[] = (int) $filter['to'];
        }
        if (!empty($filter['type'])) {
            $sql .= ' AND resource_type = ?';
            $params[] = (string) $filter['type'];
        }
        $limit = max(1, min(500, (int) ($filter['limit'] ?? 200)));
        $sql .= ' ORDER BY id ASC LIMIT ' . $limit;
        $rows = Db::fetchAll($sql, $params);

        $blockedSql = "SELECT COUNT(*) FROM storage_object_migrations
            WHERE status IN ('metadata_committed','source_cleanup_pending','completed')";
        $blockedParams = [];
        if (!empty($filter['id'])) {
            $blockedSql .= ' AND id = ?';
            $blockedParams[] = (int) $filter['id'];
        }
        if (!empty($filter['batch'])) {
            $blockedSql .= ' AND batch_id = ?';
            $blockedParams[] = (string) $filter['batch'];
        }
        $blocked = (int) Db::value($blockedSql, $blockedParams);

        $result = ['requested' => count($rows), 'cancelled' => 0, 'pending' => 0, 'blocked' => $blocked];
        if (!$apply) {
            return $result;
        }
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $locked = $row['locked_until'] !== null && strtotime((string) $row['locked_until']) > time();
            if ($locked) {
                Db::update('storage_object_migrations', [
                    'cancel_requested_at' => $now,
                    'detail' => '已登记终止请求，等待安全检查点',
                ], "id = ? AND status IN ('pending','source_verified','target_uploaded','target_verified','retryable_failed')", [$id]);
                $result['pending']++;
                continue;
            }
            self::cancelTask($id, '用户请求安全终止');
            $result['cancelled']++;
        }
        return $result;
    }

    /** 在安全检查点执行终止；返回 true 表示任务已终止或已收到终止请求。 */
    private static function cancelIfRequested(int $taskId): bool
    {
        $row = Db::fetch('SELECT status, cancel_requested_at FROM storage_object_migrations WHERE id = ? LIMIT 1', [$taskId]);
        if ($row === null) {
            return false;
        }
        if ((string) $row['status'] === 'cancelled') {
            return true;
        }
        if ($row['cancel_requested_at'] === null) {
            return false;
        }
        // 归属提交后终止请求不再生效：必须继续完成源清理，避免源对象泄漏。
        if (in_array((string) $row['status'], ['metadata_committed', 'source_cleanup_pending', 'completed'], true)) {
            return false;
        }
        self::cancelTask($taskId, '安全检查点收到终止请求');
        return true;
    }

    private static function cancelTask(int $taskId, string $reason): void
    {
        Db::update('storage_object_migrations', [
            'status' => 'cancelled',
            'error_code' => 'E_CANCELLED',
            'detail' => mb_substr($reason, 0, 300),
            'locked_until' => null,
            'cancel_requested_at' => date('Y-m-d H:i:s'),
        ], "id = ? AND status IN ('pending','source_verified','target_uploaded','target_verified','retryable_failed')", [$taskId]);
        Audit::log('storage.backends.cancelled', 'storage_object_migration', $taskId, ['reason' => $reason]);
    }

    /**
     * 任务汇总（含待清理、需人工核验、未知来源删除结果）。
     *
     * @return array<string,mixed>
     */
    public static function summary(?int $fromId = null, ?int $toId = null, ?string $batch = null): array
    {
        $sql = 'SELECT status, source_cleanup_status, COUNT(*) AS total FROM storage_object_migrations WHERE 1 = 1';
        $params = [];
        if ($fromId !== null && $fromId > 0) {
            $sql .= ' AND source_backend_id = ?';
            $params[] = $fromId;
        }
        if ($toId !== null && $toId > 0) {
            $sql .= ' AND target_backend_id = ?';
            $params[] = $toId;
        }
        if ($batch !== null && $batch !== '') {
            $sql .= ' AND batch_id = ?';
            $params[] = $batch;
        }
        $sql .= ' GROUP BY status, source_cleanup_status ORDER BY status';
        $rows = Db::fetchAll($sql, $params);
        $byStatus = [];
        $cleanup = ['pending' => 0, 'unknown' => 0, 'failed' => 0, 'deleted' => 0, 'not_found' => 0];
        $total = 0;
        foreach ($rows as $row) {
            $count = (int) $row['total'];
            $total += $count;
            $byStatus[(string) $row['status']] = ($byStatus[(string) $row['status']] ?? 0) + $count;
            $cs = (string) $row['source_cleanup_status'];
            if (isset($cleanup[$cs])) {
                $cleanup[$cs] += $count;
            }
        }
        return [
            'total' => $total,
            'by_status' => $byStatus,
            'cleanup' => $cleanup,
            'source_cleanup_pending' => $cleanup['pending'] + $cleanup['unknown'] + $cleanup['failed'],
            'manual_review_required' => $byStatus['manual_review_required'] ?? 0,
            'labels' => self::statusLabels(),
        ];
    }

    /** 单条/批次恢复：重置失败任务后继续推进。 */
    public static function recover(int $taskId): array
    {
        $task = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ? LIMIT 1', [$taskId]);
        if ($task === null) {
            return ['ok' => false, 'error' => 'E_TASK_MISSING'];
        }
        if ((string) $task['status'] === 'retryable_failed') {
            Db::update('storage_object_migrations', ['status' => 'pending', 'error_code' => null, 'detail' => null], 'id = ?', [$taskId]);
        }
        return self::processResource(
            (string) $task['resource_type'],
            (int) $task['resource_id'],
            (int) $task['source_backend_id'],
            (int) $task['target_backend_id'],
            ['delete_source' => false, 'batch_id' => (string) $task['batch_id']]
        );
    }

    // ------------------------------------------------------------------
    // 内部实现
    // ------------------------------------------------------------------

    /** @return array<string,string> */
    private static function descriptor(string $type): array
    {
        return match ($type) {
            'archive_file' => [
                'table' => 'archive_files',
                'key_column' => 'storage_key',
                'original_column' => 'original_storage_key',
                'mime_column' => 'mime_type',
                'size_column' => 'file_size',
                'sha_column' => 'sha256',
                'original_size_column' => 'original_size',
                'original_sha_column' => 'original_sha256',
                'active_filter' => "deletion_status = 'active'",
            ],
            'media' => [
                'table' => 'media',
                'key_column' => 'disk_path',
                'original_column' => '',
                'mime_column' => 'mime',
                'size_column' => 'size_bytes',
                'sha_column' => '',
                'original_size_column' => '',
                'original_sha_column' => '',
                'active_filter' => "status <> 'hidden'",
            ],
            default => throw new RuntimeException('E_UNSUPPORTED_RESOURCE_TYPE：' . $type),
        };
    }

    /** @return array<string,mixed>|null */
    private static function resourceRow(string $type, int $id): ?array
    {
        $descriptor = self::descriptor($type);
        return Db::fetch(sprintf('SELECT * FROM %s WHERE id = ? LIMIT 1', $descriptor['table']), [$id]);
    }

    /**
     * @param array<string,string> $descriptor
     * @param array<string,mixed> $row
     * @return list<array{component:string,disk_path:string,mime:string,expected_size:int,expected_sha256:?string}>
     */
    private static function components(array $descriptor, array $row): array
    {
        $out = [[
            'component' => self::MAIN,
            'disk_path' => (string) $row[$descriptor['key_column']],
            'mime' => (string) ($row[$descriptor['mime_column']] ?? 'application/octet-stream'),
            'expected_size' => (int) ($row[$descriptor['size_column']] ?? 0),
            'expected_sha256' => $descriptor['sha_column'] !== '' && !empty($row[$descriptor['sha_column']])
                ? (string) $row[$descriptor['sha_column']]
                : null,
        ]];
        if ($descriptor['original_column'] !== '' && !empty($row[$descriptor['original_column']])) {
            $out[] = [
                'component' => self::ORIGINAL,
                'disk_path' => (string) $row[$descriptor['original_column']],
                'mime' => (string) ($row[$descriptor['mime_column']] ?? 'application/octet-stream'),
                'expected_size' => (int) ($row[$descriptor['original_size_column']] ?? 0),
                'expected_sha256' => !empty($row[$descriptor['original_sha_column']])
                    ? (string) $row[$descriptor['original_sha_column']]
                    : null,
            ];
        }
        return $out;
    }

    /** @param array<string,string> $descriptor @param array<string,mixed> $row */
    private static function componentDiskPath(array $descriptor, array $row, string $component): string
    {
        return $component === self::ORIGINAL
            ? (string) ($row[$descriptor['original_column']] ?? '')
            : (string) ($row[$descriptor['key_column']] ?? '');
    }

    /**
     * @param array<string,string> $descriptor
     * @param array<string,mixed> $row
     * @return array{size:int,sha256:?string}
     */
    private static function componentExpected(array $descriptor, array $row, string $component): array
    {
        if ($component === self::ORIGINAL) {
            return [
                'size' => (int) ($row[$descriptor['original_size_column']] ?? 0),
                'sha256' => !empty($row[$descriptor['original_sha_column']]) ? (string) $row[$descriptor['original_sha_column']] : null,
            ];
        }
        return [
            'size' => (int) ($row[$descriptor['size_column']] ?? 0),
            'sha256' => $descriptor['sha_column'] !== '' && !empty($row[$descriptor['sha_column']]) ? (string) $row[$descriptor['sha_column']] : null,
        ];
    }

    /**
     * @param array<string,mixed> $task
     * @param array<string,mixed> $component
     * @return array{size:int,sha256:string}
     */
    private static function expectedFor(array $task, array $component): array
    {
        $sha = (string) ($task['expected_sha256'] ?? '');
        if ($sha === '' && !empty($component['expected_sha256'])) {
            $sha = (string) $component['expected_sha256'];
        }
        return [
            'size' => (int) ($task['expected_size'] ?? $component['expected_size'] ?? 0),
            'sha256' => $sha,
        ];
    }

    /**
     * 解析源文件：优先本地磁盘；本地缺失时从源后端流式下载到临时文件并校验。
     * 绝不在源缺失时“跳过上传仍标记成功”。
     *
     * @param array<string,mixed> $component
     * @param array<string,mixed> $from
     * @param array<string,mixed> $task
     * @return array{ok:bool,local_path:string,size:int,sha256:string,temporary:bool,error?:string,detail?:string}
     */
    private static function resolveSource(array $component, array $from, array $task): array
    {
        $diskPath = (string) $component['disk_path'];
        $abs = Storage::absolute($diskPath);
        if ($abs !== null && is_file($abs) && is_readable($abs)) {
            $size = (int) filesize($abs);
            $sha = (string) hash_file('sha256', $abs);
            if ($sha === '') {
                return ['ok' => false, 'local_path' => '', 'size' => 0, 'sha256' => '', 'temporary' => false, 'error' => 'E_SOURCE_UNREADABLE'];
            }
            return ['ok' => true, 'local_path' => $abs, 'size' => $size, 'sha256' => $sha, 'temporary' => false];
        }
        $tmp = tempnam(sys_get_temp_dir(), 'yxtmig');
        if ($tmp === false) {
            return ['ok' => false, 'local_path' => '', 'size' => 0, 'sha256' => '', 'temporary' => false, 'error' => 'E_TEMP_UNAVAILABLE'];
        }
        $download = ObjectStorage::getObjectResult($diskPath, $from, $tmp);
        if ($download['status'] === 'disabled') {
            @unlink($tmp);
            return ['ok' => false, 'local_path' => '', 'size' => 0, 'sha256' => '', 'temporary' => false, 'error' => 'E_SOURCE_MISSING', 'detail' => '本地源缺失且源后端未启用'];
        }
        if ($download['status'] !== 'verified' || $download['size'] === null || $download['sha256'] === null) {
            @unlink($tmp);
            return [
                'ok' => false,
                'local_path' => '',
                'size' => 0,
                'sha256' => '',
                'temporary' => false,
                'error' => $download['status'] === 'missing' ? 'E_SOURCE_MISSING' : 'E_SOURCE_UNREADABLE',
                'detail' => (string) $download['error'],
            ];
        }
        return ['ok' => true, 'local_path' => $tmp, 'size' => (int) $download['size'], 'sha256' => (string) $download['sha256'], 'temporary' => true];
    }

    /**
     * 提交数据库归属：短事务 + 行锁 + 条件更新 + 影响行数校验。
     *
     * @return array{ok:bool,error:?string}
     */
    private static function commitOwnership(string $type, int $resourceId, int $fromId, int $toId): array
    {
        $descriptor = self::descriptor($type);
        try {
            return Db::transaction(static function () use ($descriptor, $type, $resourceId, $fromId, $toId): array {
                $locked = Db::fetch(
                    sprintf('SELECT * FROM %s WHERE id = ? LIMIT 1 FOR UPDATE', $descriptor['table']),
                    [$resourceId]
                );
                if ($locked === null) {
                    return ['ok' => false, 'error' => 'E_RESOURCE_MISSING'];
                }
                $current = $locked['storage_backend_id'] === null ? null : (int) $locked['storage_backend_id'];
                if ($current !== $fromId) {
                    return ['ok' => false, 'error' => 'E_CONCURRENT_MIGRATION'];
                }
                $update = [
                    'storage_backend_id' => $toId,
                    'storage_driver' => 's3',
                ];
                if ($type === 'archive_file') {
                    $update['object_key'] = ObjectStorage::objectKey((string) $locked['storage_key'], StorageBackendService::find($toId));
                    $update['remote_sync_status'] = 'synced';
                }
                $affected = Db::update(
                    $descriptor['table'],
                    $update,
                    'id = ? AND storage_backend_id = ?',
                    [$resourceId, $fromId]
                );
                if ($affected !== 1) {
                    throw new RuntimeException('E_DB_UPDATE_NOT_APPLIED');
                }
                Db::update('storage_object_migrations', [
                    'status' => 'metadata_committed',
                    'committed_at' => date('Y-m-d H:i:s'),
                ], "resource_type = ? AND resource_id = ? AND source_backend_id = ? AND target_backend_id = ?
                    AND status IN ('pending','source_verified','target_uploaded','target_verified','retryable_failed')", [
                    $type,
                    $resourceId,
                    $fromId,
                    $toId,
                ]);
                return ['ok' => true, 'error' => null];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'E_DB_COMMIT：' . mb_substr($e->getMessage(), 0, 120)];
        }
    }

    /** 已提交归属后补齐任务状态（幂等）。 */
    private static function markCommitted(string $type, int $resourceId, int $fromId, int $toId): void
    {
        Db::update('storage_object_migrations', [
            'status' => 'metadata_committed',
            'committed_at' => date('Y-m-d H:i:s'),
        ], 'resource_type = ? AND resource_id = ? AND source_backend_id = ? AND target_backend_id = ? AND status IN (\'target_verified\',\'retryable_failed\')', [
            $type,
            $resourceId,
            $fromId,
            $toId,
        ]);
    }

    private static function markManualReview(string $type, int $resourceId, int $fromId, int $toId, string $code, string $detail): void
    {
        Db::update('storage_object_migrations', [
            'status' => 'manual_review_required',
            'error_code' => mb_substr($code, 0, 64),
            'detail' => mb_substr($detail, 0, 500),
        ], 'resource_type = ? AND resource_id = ? AND source_backend_id = ? AND target_backend_id = ? AND status <> \'completed\'', [
            $type,
            $resourceId,
            $fromId,
            $toId,
        ]);
    }

    /**
     * @return array{ok:false,status:string,error:string,detail?:string}
     */
    private static function failTask(int $taskId, string $code, string $detail = '', bool $manualWhenSource = false): array
    {
        $status = $manualWhenSource ? 'manual_review_required' : 'retryable_failed';
        if ($code === 'E_SOURCE_MISSING' || $code === 'E_SOURCE_CHECKSUM_MISMATCH') {
            $status = 'manual_review_required';
        }
        Db::update('storage_object_migrations', [
            'status' => $status,
            'error_code' => mb_substr($code, 0, 64),
            'detail' => $detail === '' ? null : mb_substr($detail, 0, 500),
        ], 'id = ?', [$taskId]);
        Audit::log('storage.backends.migrate_failed', 'storage_object_migration', $taskId, [
            'error_code' => mb_substr($code, 0, 64),
            'detail' => mb_substr($detail, 0, 300),
        ]);
        return ['ok' => false, 'status' => $status, 'error' => $code, 'detail' => $detail];
    }

    /**
     * @return array{ok:false,status:string,error:string}
     */
    private static function failCleanup(int $taskId, string $code): array
    {
        $task = Db::fetch('SELECT * FROM storage_object_migrations WHERE id = ? LIMIT 1', [$taskId]);
        $attempts = $task === null ? 1 : (int) $task['cleanup_attempts'] + 1;
        $status = $attempts >= self::MAX_CLEANUP_ATTEMPTS ? 'manual_review_required' : 'source_cleanup_pending';
        Db::update('storage_object_migrations', [
            'status' => $status,
            'source_cleanup_status' => $code === 'E_SOURCE_DELETE_UNKNOWN' ? 'unknown' : 'failed',
            'cleanup_attempts' => $attempts,
            'error_code' => mb_substr($code, 0, 64),
            'detail' => '源对象清理未完成，已保留待重试',
        ], 'id = ?', [$taskId]);
        Audit::log('storage.backends.source_cleanup_pending', 'storage_object_migration', $taskId, [
            'error_code' => mb_substr($code, 0, 64),
            'attempts' => $attempts,
        ]);
        return ['ok' => false, 'status' => $status, 'error' => $code];
    }

    /** 轻量任务占用：避免同一任务被并发进程重复推进。 */
    private static function claim(int $taskId): bool
    {
        $affected = Db::update('storage_object_migrations', [
            'locked_until' => date('Y-m-d H:i:s', time() + self::LOCK_SECONDS),
            'attempts' => (int) Db::value('SELECT attempts FROM storage_object_migrations WHERE id = ?', [$taskId]) + 1,
        ], 'id = ? AND (locked_until IS NULL OR locked_until < NOW())', [$taskId]);
        return $affected === 1;
    }
}
