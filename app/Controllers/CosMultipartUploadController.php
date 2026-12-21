<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\CosMultipartUploadService;

/**
 * v3.2.0 Phase 2.1.2：Web 端 COS Multipart 业务上传入口。
 * 与现有 ChunkUploadController 一样使用 Session 登录 + CSRF；所有业务校验在 Service 内复用现有授权链。
 */
final class CosMultipartUploadController
{
    public function create(Request $request): Response
    {
        Csrf::verify($request);
        try {
            $res = CosMultipartUploadService::create(Auth::user(), \App\Api\Input::int($request, 'business_id'), [
                'filename' => \App\Api\Input::string($request, 'filename'),
                'mime_type' => \App\Api\Input::string($request, 'mime_type'),
                'file_size' => \App\Api\Input::int($request, 'file_size'),
                'expected_sha256' => \App\Api\Input::string($request, 'expected_sha256'),
            ]);
            return Response::json(['ok' => true] + $res, 201);
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function status(Request $request, string $uploadKey): Response
    {
        try {
            return Response::json(['ok' => true] + CosMultipartUploadService::status(Auth::user(), $uploadKey));
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function parts(Request $request, string $uploadKey): Response
    {
        try {
            return Response::json(['ok' => true] + CosMultipartUploadService::parts(Auth::user(), $uploadKey));
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function part(Request $request, string $uploadKey, string $partNumber): Response
    {
        Csrf::verify($request);
        $content = (string) file_get_contents('php://input');
        if ($content === '') {
            return Response::json(['ok' => false, 'error' => '分片内容不能为空'], 422);
        }
        try {
            $res = CosMultipartUploadService::uploadPart(Auth::user(), $uploadKey, (int) $partNumber, $content);
            return Response::json(['ok' => true] + $res);
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function complete(Request $request, string $uploadKey): Response
    {
        Csrf::verify($request);
        try {
            return Response::json(['ok' => true] + CosMultipartUploadService::complete(Auth::user(), $uploadKey));
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function abort(Request $request, string $uploadKey): Response
    {
        Csrf::verify($request);
        try {
            return Response::json(['ok' => true] + CosMultipartUploadService::abort(Auth::user(), $uploadKey));
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }
}
