<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Audit;
use App\Core\Db;
use App\Core\Storage;
use App\Services\ArchiveDeletionService;
use App\Services\StorageBackendService;

final class Media
{
    public static function find(int $id): ?array
    {
        return Db::fetch('SELECT * FROM media WHERE id = ? LIMIT 1', [$id]);
    }

    public static function forMemorial(int $memorialId): array
    {
        return Db::fetchAll(
            'SELECT * FROM media WHERE memorial_id = ?
             ORDER BY sort_order ASC, id DESC',
            [$memorialId]
        );
    }

    public static function visible(int $memorialId, bool $includeMembersOnly): array
    {
        $visibility = $includeMembersOnly ? "('visitors','members')" : "('visitors')";
        return Db::fetchAll(
            "SELECT * FROM media WHERE memorial_id = ? AND status = 'active' AND visibility IN {$visibility}
             ORDER BY sort_order ASC, id DESC",
            [$memorialId]
        );
    }

    public static function photos(int $memorialId, int $limit = 6, bool $includeMembersOnly = false): array
    {
        $visibility = $includeMembersOnly ? "('visitors','members')" : "('visitors')";
        return Db::fetchAll(
            "SELECT * FROM media
             WHERE memorial_id = ? AND status = 'active' AND kind = 'photo' AND visibility IN {$visibility}
             ORDER BY sort_order ASC, id DESC LIMIT {$limit}",
            [$memorialId]
        );
    }

    public static function create(int $memorialId, int $uploaderId, array $file, string $kind, string $visibility, ?string $caption = null): int
    {
        $row = [
            'memorial_id' => $memorialId,
            'uploader_id' => $uploaderId,
            'kind' => $kind,
            'disk_path' => $file['disk_path'],
            'original_name' => $file['original_name'],
            'mime' => $file['mime'],
            'size_bytes' => $file['size_bytes'],
            'caption' => $caption ?: null,
            'visibility' => $visibility,
        ];
        if (isset($file['storage_driver'])) {
            $row['storage_driver'] = (string) $file['storage_driver'];
        }
        if (!empty($file['storage_backend_id'])) {
            $row['storage_backend_id'] = (int) $file['storage_backend_id'];
        }
        if (!empty($file['thumbnail_disk_path'])) {
            $row['thumbnail_disk_path'] = (string) $file['thumbnail_disk_path'];
        }
        if (!empty($file['transcoded_disk_path'])) {
            $row['transcoded_disk_path'] = (string) $file['transcoded_disk_path'];
        }
        if (isset($file['duration_sec'])) {
            $row['duration_sec'] = (int) $file['duration_sec'];
        }
        return Db::insert('media', $row);
    }

    public static function hide(int $id): void
    {
        Db::update('media', ['status' => 'hidden'], 'id = ?', [$id]);
    }

    public static function show(int $id): void
    {
        Db::update('media', ['status' => 'active'], 'id = ?', [$id]);
    }

    public static function setVisibility(int $id, string $visibility): void
    {
        if (!in_array($visibility, ['visitors', 'members'], true)) {
            return;
        }
        Db::update('media', ['visibility' => $visibility], 'id = ?', [$id]);
    }

    /**
     * 删除媒体：本地与远端对象使用与档案一致的幂等删除语义。
     * 远端结果未知/失败时保留数据库行并置 hidden，绝不误报“已彻底删除”。
     *
     * @return array{status:string,error_code?:?string,remote?:array<string,string>}
     */
    public static function delete(int $id): array
    {
        $media = self::find($id);
        if (!$media) {
            return ['status' => 'already'];
        }
        $paths = array_values(array_filter([
            (string) ($media['disk_path'] ?? ''),
            (string) ($media['thumbnail_disk_path'] ?? ''),
            (string) ($media['transcoded_disk_path'] ?? ''),
        ], static fn(string $p): bool => $p !== ''));

        foreach ($paths as $path) {
            $local = Storage::localDeleteResult($path);
            if ($local['status'] === 'invalid') {
                self::hide($id);
                Audit::log('media.delete_incomplete', 'media', $id, [
                    'error_code' => 'E_PATH_INVALID', 'path' => mb_substr($path, 0, 200),
                ]);
                return ['status' => 'failed', 'error_code' => 'E_PATH_INVALID'];
            }
        }

        $backend = !empty($media['storage_backend_id'])
            ? StorageBackendService::find((int) $media['storage_backend_id'])
            : null;
        $remote = ArchiveDeletionService::deleteRemoteObjects($paths, $backend);
        foreach ($remote as $remoteStatus) {
            if ($remoteStatus === 'failed' || $remoteStatus === 'unknown') {
                self::hide($id);
                Audit::log('media.delete_incomplete', 'media', $id, [
                    'error_code' => $remoteStatus === 'unknown' ? 'E_REMOTE_UNKNOWN' : 'E_REMOTE_FAILED',
                    'remote' => $remote,
                ]);
                return [
                    'status' => $remoteStatus === 'unknown' ? 'remote_pending' : 'failed',
                    'error_code' => $remoteStatus === 'unknown' ? 'E_REMOTE_UNKNOWN' : 'E_REMOTE_FAILED',
                    'remote' => $remote,
                ];
            }
        }

        Db::query('DELETE FROM media WHERE id = ?', [$id]);
        return ['status' => 'deleted', 'remote' => $remote];
    }

    public static function setCover(int $memorialId, int $mediaId): void
    {
        $memorial = Memorial::find($memorialId);
        if ($memorial) {
            Memorial::updateDeceased((int) ($memorial['person_id'] ?? $memorial['deceased_id']), ['cover_media_id' => $mediaId]);
        }
    }

    public static function countFor(int $memorialId): int
    {
        return (int) Db::value(
            "SELECT COUNT(*) FROM media WHERE memorial_id = ? AND status = 'active'",
            [$memorialId]
        );
    }
}
