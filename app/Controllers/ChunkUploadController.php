<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\ChunkUploadService;

final class ChunkUploadController
{
    public function init(Request $request): Response
    {
        Csrf::verify($request);
        $user = Auth::user();
        try {
            $res = ChunkUploadService::init(
                $user,
                (string) $request->input('target_type', ''),
                $request->int('target_id'),
                $request->post
            );
            return Response::json(['ok' => true] + $res, 201);
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function status(Request $request, string $uid): Response
    {
        $user = Auth::user();
        try {
            $res = ChunkUploadService::status($user, $uid);
            return Response::json(['ok' => true] + $res);
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function part(Request $request, string $uid): Response
    {
        Csrf::verify($request);
        $user = Auth::user();
        $file = $request->file('chunk');
        if ($file === null) {
            return Response::json(['ok' => false, 'error' => '缺少分片数据'], 422);
        }
        try {
            $res = ChunkUploadService::uploadPart($user, $uid, $request->int('chunk_index', -1), $file);
            return Response::json(['ok' => true] + $res);
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function complete(Request $request, string $uid): Response
    {
        Csrf::verify($request);
        $user = Auth::user();
        try {
            $res = ChunkUploadService::complete($user, $uid);
            return Response::json(['ok' => true] + $res);
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function abort(Request $request, string $uid): Response
    {
        Csrf::verify($request);
        $user = Auth::user();
        try {
            ChunkUploadService::abort($user, $uid);
            return Response::json(['ok' => true]);
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }
}
