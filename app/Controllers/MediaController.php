<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Core\Storage;
use App\Models\Media;
use App\Models\Memorial;

final class MediaController
{
    public function show(Request $request, string $id): Response
    {
        $media = Media::find((int) $id);
        if ($media === null || $media['status'] !== 'active') {
            throw new HttpException(404, '文件不存在');
        }

        $memorial = Memorial::find((int) $media['memorial_id']);
        if ($memorial === null || !Policy::canViewMedia($media, $memorial, Auth::user())) {
            throw new HttpException(404, '文件不存在');
        }

        $diskPath = (string) $media['disk_path'];
        $storageDriver = (string) ($media['storage_driver'] ?? 'local');
        if (($request->query['quality'] ?? '') === 'mobile' && !empty($media['transcoded_disk_path'])) {
            $transcoded = Storage::absolute((string) $media['transcoded_disk_path']);
            if ($transcoded !== null) {
                $diskPath = (string) $media['transcoded_disk_path'];
                $storageDriver = 'local';
            }
        }

        $disposition = $media['kind'] === 'document'
            ? 'attachment'
            : 'inline';
        $backend = $storageDriver === 's3' && !empty($media['storage_backend_id'])
            ? \App\Services\StorageBackendService::find((int) $media['storage_backend_id'])
            : null;
        return Storage::serveMediaResponse(
            $diskPath,
            $storageDriver,
            (string) $media['mime'],
            (string) $media['original_name'],
            $disposition,
            $backend
        );
    }

    public function thumb(Request $request, string $id): Response
    {
        $media = Media::find((int) $id);
        if ($media === null || $media['status'] !== 'active' || empty($media['thumbnail_disk_path'])) {
            throw new HttpException(404, '缩略图不存在');
        }
        $memorial = Memorial::find((int) $media['memorial_id']);
        if ($memorial === null || !Policy::canViewMedia($media, $memorial, Auth::user())) {
            throw new HttpException(404, '缩略图不存在');
        }
        $path = Storage::absolute((string) $media['thumbnail_disk_path']);
        if ($path === null) {
            throw new HttpException(404, '缩略图不存在');
        }
        return Response::file($path, 'image/jpeg', 200, [
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'no-store, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
