<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\StorageBackendService;
use App\Services\StorageRouter;
use RuntimeException;

/**
 * 管理后台 · 存储池（多对象存储扩容）。
 *
 * 按 priority 依次写满一个后端再切换下一个（fill-first）。
 * 密钥加密落库；页面只显示“已配置”。
 */
final class StorageBackendsController
{
    public function index(Request $request): Response
    {
        $this->guard();
        $edit = null;
        $editId = (int) ($request->query['edit'] ?? 0);
        if ($editId > 0) {
            $edit = StorageBackendService::find($editId);
            if ($edit !== null) {
                unset($edit['access_key'], $edit['secret_key'], $edit['access_key_encrypted'], $edit['secret_key_encrypted']);
            }
        }
        return View::render('admin/storage-backends', [
            'backends' => StorageBackendService::listSafe(),
            'edit' => $edit,
            'providers' => StorageBackendService::providers(),
            'legacyReady' => \App\Core\ObjectStorage::isEnabled(),
            'poolActive' => StorageRouter::hasPool(),
        ]);
    }

    public function save(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();
        $id = (int) ($request->post['id'] ?? 0);
        try {
            StorageBackendService::save($request->post, $id > 0 ? $id : null, (int) (Auth::user()['id'] ?? 0));
            Flash::success($id > 0 ? '存储配置已更新。' : '存储已加入存储池。');
        } catch (RuntimeException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/admin/storage-backends');
    }

    public function status(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $this->guard();
        try {
            StorageBackendService::setStatus((int) $id, (string) ($request->post['status'] ?? ''), (int) (Auth::user()['id'] ?? 0));
            Flash::success('存储状态已更新。');
        } catch (RuntimeException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/admin/storage-backends');
    }

    public function delete(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $this->guard();
        try {
            StorageBackendService::delete((int) $id, (int) (Auth::user()['id'] ?? 0));
            Flash::success('存储已移除。');
        } catch (RuntimeException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/admin/storage-backends');
    }

    public function test(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $this->guard();
        $result = StorageBackendService::test((int) $id);
        if ($result['status'] === 'healthy') {
            Flash::success('连接正常（HTTP ' . (int) $result['http_code'] . '）。');
        } else {
            Flash::error('连接失败：' . $result['message']);
        }
        return Response::redirect('/admin/storage-backends');
    }

    private function guard(): void
    {
        if (!Auth::isAdmin()) {
            throw new HttpException(403, '无权访问');
        }
    }
}
