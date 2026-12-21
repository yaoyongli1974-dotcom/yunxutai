<?php
declare(strict_types=1);

namespace App\Api\Controllers;

use App\Api\Api;
use App\Api\ApiException;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Api\Input;
use App\Services\CosMultipartUploadService;

/**
 * v3.2.0 Phase 2.1.2：小程序/API COS Multipart 业务上传入口。
 * 所有端点经 api-auth（Bearer token），业务权限与租户归属由 service 复用现有授权链校验。
 */
final class CosMultipartUploadController
{
    /** @return array<string,mixed> */
    private function user(): array
    {
        $user = Auth::user();
        if ($user === null) {
            throw ApiException::unauthorized('请先登录');
        }
        return $user;
    }

    public function create(Request $request): Response
    {
        try {
            return Api::ok(CosMultipartUploadService::create($this->user(), Input::int($request, 'business_id'), [
                'filename' => Input::string($request, 'filename'),
                'mime_type' => Input::string($request, 'mime_type'),
                'file_size' => Input::int($request, 'file_size'),
                'expected_sha256' => Input::string($request, 'expected_sha256'),
            ]));
        } catch (HttpException $e) {
            throw new ApiException('request_failed', $e->getMessage(), $e->getStatusCode());
        }
    }

    public function status(Request $request, string $uploadKey): Response
    {
        try {
            return Api::ok(CosMultipartUploadService::status($this->user(), $uploadKey));
        } catch (HttpException $e) {
            throw new ApiException('request_failed', $e->getMessage(), $e->getStatusCode());
        }
    }

    public function parts(Request $request, string $uploadKey): Response
    {
        try {
            return Api::ok(CosMultipartUploadService::parts($this->user(), $uploadKey));
        } catch (HttpException $e) {
            throw new ApiException('request_failed', $e->getMessage(), $e->getStatusCode());
        }
    }

    public function part(Request $request, string $uploadKey, string $partNumber): Response
    {
        try {
            $content = (string) file_get_contents('php://input');
            if ($content === '') {
                throw new HttpException(422, '分片内容不能为空');
            }
            return Api::ok(CosMultipartUploadService::uploadPart(
                $this->user(), $uploadKey, (int) $partNumber, $content
            ));
        } catch (HttpException $e) {
            throw new ApiException('request_failed', $e->getMessage(), $e->getStatusCode());
        }
    }

    public function complete(Request $request, string $uploadKey): Response
    {
        try {
            return Api::ok(CosMultipartUploadService::complete($this->user(), $uploadKey));
        } catch (HttpException $e) {
            throw new ApiException('request_failed', $e->getMessage(), $e->getStatusCode());
        }
    }

    public function abort(Request $request, string $uploadKey): Response
    {
        try {
            return Api::ok(CosMultipartUploadService::abort($this->user(), $uploadKey));
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }
    }
}
