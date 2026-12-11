<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\ObjectStorage;
use App\Core\Storage;

/**
 * 统一删除编排（v2.7.1）。
 *
 * 目标：本地文件、对象存储对象、数据库记录与容量统计按同一状态机推进，
 * 任何入口（档案清理任务、控制器、后台 CLI）不得各自 unlink/调用 S3 SDK。
 *
 * 状态机（archive_deletion_tasks）：
 *   pending -> deleting -> completed
 *                       -> remote_pending（结果未知，可重试）
 *                       -> failed（明确失败，可重试直到上限）
 *
 * 关键约束：
 * - 本地文件缺失视为已达成目标（幂等），但会记录 missing；
 * - 远端超时/网络错误为 unknown，不得当作删除成功；
 * - 只有本地与远端都确认完成（或远端未启用）才删除 archive_files 行，
 *   因此容量只在彻底删除后释放一次；
 * - 远端失败时资源保持 deletion_status=deleting，对用户与下载接口不可见，但不误报“已彻底删除”。
 */
final class ArchiveDeletionService
{
    public const MAX_RETRY = 10;

    /**
     * 删除单个档案文件（幂等）。返回任务状态。
     *
     * @return array{status:string,retry_count:int,error_code:?string,local:array<string,string>,remote:array<string,string>}
     */
    public static function purgeArchiveFile(
        int $fileId,
        string $storageKey,
        ?string $originalKey = null,
        string $reason = 'archive_cleanup',
        ?int $actorId = null
    ): array {
        if ($fileId <= 0) {
            throw new HttpException(422, '缺少待删除文件标识');
        }

        $file = Db::fetch('SELECT * FROM archive_files WHERE id = ? LIMIT 1', [$fileId]);
        $archiveId = $file === null ? 0 : (int) $file['archive_id'];
        $familyId = $archiveId > 0
            ? (int) (Db::value('SELECT family_id FROM archives WHERE id = ? LIMIT 1', [$archiveId]) ?? 0)
            : 0;
        $backend = null;
        $backendMissing = false;
        if ($file !== null) {
            $storageKey = (string) $file['storage_key'];
            $originalKey = $file['original_storage_key'] !== null ? (string) $file['original_storage_key'] : $originalKey;
            if (!empty($file['storage_backend_id'])) {
                $backend = StorageBackendService::find((int) $file['storage_backend_id']);
                // fail-closed：后端记录丢失时绝不能回退旧 storage.s3.*，否则可能在错误的桶删除对象。
                $backendMissing = $backend === null;
            }
        }
        $remoteEnabled = ObjectStorage::isEnabled($backend);
        self::assertSafeKey($storageKey);
        if ($originalKey !== null && $originalKey !== '') {
            self::assertSafeKey($originalKey);
        }

        $task = Db::fetch(
            "SELECT * FROM archive_deletion_tasks WHERE resource_type = 'archive_file' AND resource_id = ? LIMIT 1",
            [$fileId]
        );
        if ($task !== null && (string) $task['deletion_status'] === 'completed') {
            return self::taskResult($task, ['status' => 'already'], ['status' => 'already']);
        }
        if ($task === null) {
            Db::insert('archive_deletion_tasks', [
                'resource_type' => 'archive_file',
                'resource_id' => $fileId,
                'owner_type' => 'family',
                'owner_id' => $familyId,
                'storage_key' => $storageKey,
                'object_key' => ($remoteEnabled && !$backendMissing) ? ObjectStorage::objectKey($storageKey, $backend) : null,
                'deletion_status' => 'pending',
                'local_status' => 'pending',
                'remote_status' => $remoteEnabled ? 'pending' : 'disabled',
            ]);
            $task = Db::fetch(
                "SELECT * FROM archive_deletion_tasks WHERE resource_type = 'archive_file' AND resource_id = ? LIMIT 1",
                [$fileId]
            );
        }

        if ($backendMissing) {
            return self::failTask((int) $task['id'], 'E_BACKEND_MISSING', 0, [], [], $reason, $actorId, $archiveId);
        }

        if ($file !== null && (string) $file['deletion_status'] !== 'deleting') {
            Db::update('archive_files', ['deletion_status' => 'deleting'], 'id = ?', [$fileId]);
        }
        Db::update('archive_deletion_tasks', [
            'deletion_status' => 'deleting',
            'local_status' => 'deleting',
            'remote_status' => $remoteEnabled ? 'deleting' : 'disabled',
            'last_error_code' => null,
        ], 'id = ?', [(int) $task['id']]);

        $local = [];
        $local[$storageKey] = Storage::localDeleteResult($storageKey)['status'];
        if ($originalKey !== null && $originalKey !== '') {
            $local[$originalKey] = Storage::localDeleteResult($originalKey)['status'];
        }
        if (in_array('invalid', $local, true)) {
            return self::failTask((int) $task['id'], 'E_PATH_INVALID', 0, $local, [], $reason, $actorId, $archiveId);
        }

        $remote = self::deleteRemoteObjects(array_values(array_filter([$storageKey, $originalKey])), $backend);
        $remoteFailed = false;
        foreach ($remote as $status) {
            if ($status === 'failed' || $status === 'unknown') {
                $remoteFailed = true;
                break;
            }
        }
        if ($remoteFailed) {
            $unknown = in_array('unknown', $remote, true);
            return self::failTask(
                (int) $task['id'],
                $unknown ? 'E_REMOTE_UNKNOWN' : 'E_REMOTE_FAILED',
                0,
                $local,
                $remote,
                $reason,
                $actorId,
                $archiveId,
                $unknown ? 'remote_pending' : 'failed'
            );
        }

        // 本地与远端均达成目标：短事务内删除记录并结束任务，容量随行删除一次性释放。
        Db::transaction(static function () use ($fileId, $task, $local, $remote, $reason, $actorId, $archiveId, $remoteEnabled): void {
            Db::query('DELETE FROM archive_file_processing WHERE archive_file_id = ?', [$fileId]);
            Db::query('DELETE FROM archive_files WHERE id = ?', [$fileId]);
            Db::update('archive_deletion_tasks', [
                'deletion_status' => 'completed',
                'local_status' => 'deleted',
                'remote_status' => $remoteEnabled ? 'deleted' : 'disabled',
                'last_error_code' => null,
                'next_retry_at' => null,
                'completed_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [(int) $task['id']]);
            Audit::log('archive.file.deleted', 'archive_file', $fileId, [
                'archive_id' => $archiveId,
                'reason' => mb_substr($reason, 0, 120),
                'local' => $local,
                'remote' => $remote,
            ], $actorId);
        });

        StorageQuotaService::refreshUsage('family', $familyId);
        return self::taskResult(
            Db::fetch('SELECT * FROM archive_deletion_tasks WHERE id = ? LIMIT 1', [(int) $task['id']]) ?? [],
            $local,
            $remote
        );
    }

    /**
     * 处理到期重试任务（cron 调用）。
     *
     * @return array{processed:int,completed:int,pending:int,failed:int}
     */
    public static function processPending(int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));
        $rows = Db::fetchAll(
            "SELECT resource_id FROM archive_deletion_tasks
             WHERE deletion_status IN ('pending','remote_pending','failed')
               AND (next_retry_at IS NULL OR next_retry_at <= NOW())
             ORDER BY id ASC LIMIT {$limit}"
        );
        $stats = ['processed' => 0, 'completed' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $stats['processed']++;
            try {
                $result = self::purgeArchiveFile((int) $row['resource_id'], '', null, 'retry');
                $status = (string) $result['status'];
                if ($status === 'completed') {
                    $stats['completed']++;
                } elseif ($status === 'failed') {
                    $stats['failed']++;
                } else {
                    $stats['pending']++;
                }
            } catch (\Throwable $e) {
                error_log('archive deletion retry failed [file_id=' . (int) $row['resource_id'] . ']: ' . $e->getMessage());
                $stats['failed']++;
            }
        }
        return $stats;
    }

    /**
     * 幂等删除一组远端对象。未启用对象存储时返回 disabled。
     *
     * @param list<string> $diskPaths
     * @return array<string,string> 键为 disk path，值为 deleted|not_found|failed|unknown|disabled
     */
    public static function deleteRemoteObjects(array $diskPaths, ?array $backend = null): array
    {
        if (!ObjectStorage::isEnabled($backend)) {
            return array_fill_keys($diskPaths, 'disabled');
        }
        $out = [];
        foreach ($diskPaths as $path) {
            $result = ObjectStorage::deleteObjectResult($path, $backend);
            $out[$path] = (string) $result['status'];
        }
        return $out;
    }

    private static function assertSafeKey(string $key): void
    {
        if ($key === '' || str_contains($key, '..') || str_starts_with($key, '/') || str_contains($key, "\0")) {
            throw new HttpException(422, '非法的存储路径');
        }
    }

    /**
     * @param array<string,string> $local
     * @param array<string,string> $remote
     * @return array{status:string,retry_count:int,error_code:?string,local:array<string,string>,remote:array<string,string>}
     */
    private static function failTask(
        int $taskId,
        string $errorCode,
        int $ownerId,
        array $local,
        array $remote,
        string $reason,
        ?int $actorId,
        int $archiveId,
        string $status = 'failed'
    ): array {
        $task = Db::fetch('SELECT * FROM archive_deletion_tasks WHERE id = ? LIMIT 1', [$taskId]);
        $retry = (int) ($task['retry_count'] ?? 0) + 1;
        $terminal = $retry >= self::MAX_RETRY;
        $next = $terminal ? null : date('Y-m-d H:i:s', time() + min(3600, 60 * (2 ** min(6, $retry))));
        Db::update('archive_deletion_tasks', [
            'deletion_status' => $status,
            'local_status' => $local === [] ? 'pending' : (in_array('invalid', $local, true) ? 'invalid' : 'deleted'),
            'remote_status' => self::aggregateRemote($remote),
            'retry_count' => $retry,
            'last_error_code' => $errorCode,
            'next_retry_at' => $next,
        ], 'id = ?', [$taskId]);
        Audit::log('archive.file_delete_failed', 'archive_file', (int) ($task['resource_id'] ?? 0), [
            'archive_id' => $archiveId,
            'reason' => mb_substr($reason, 0, 120),
            'error_code' => $errorCode,
            'retry' => $retry,
            'local' => $local,
            'remote' => $remote,
        ], $actorId);

        return [
            'status' => $terminal ? 'failed' : $status,
            'retry_count' => $retry,
            'error_code' => $errorCode,
            'local' => $local,
            'remote' => $remote,
        ];
    }

    /** @param array<string,string> $remote */
    private static function aggregateRemote(array $remote): string
    {
        if ($remote === []) {
            return ObjectStorage::isEnabled() ? 'pending' : 'disabled';
        }
        if (in_array('unknown', $remote, true)) {
            return 'unknown';
        }
        if (in_array('failed', $remote, true)) {
            return 'failed';
        }
        if (in_array('deleted', $remote, true) || in_array('not_found', $remote, true)) {
            return 'deleted';
        }
        return 'disabled';
    }

    /**
     * @param array<string,mixed> $task
     * @param array<string,string> $local
     * @param array<string,string> $remote
     * @return array{status:string,retry_count:int,error_code:?string,local:array<string,string>,remote:array<string,string>}
     */
    private static function taskResult(array $task, array $local, array $remote): array
    {
        return [
            'status' => (string) ($task['deletion_status'] ?? 'completed'),
            'retry_count' => (int) ($task['retry_count'] ?? 0),
            'error_code' => $task['last_error_code'] !== null ? (string) $task['last_error_code'] : null,
            'local' => $local,
            'remote' => $remote,
        ];
    }
}
