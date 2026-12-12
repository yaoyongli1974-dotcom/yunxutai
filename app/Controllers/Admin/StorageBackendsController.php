<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\StorageBackendService;
use App\Services\StorageMigrationService;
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
            try {
                $edit = StorageBackendService::find($editId);
            } catch (RuntimeException $e) {
                // 凭据解密失败时只提示该后端，不影响整页列表。
                Flash::error('该存储凭据无法解密（' . $e->getMessage() . '），请检查 SETTINGS_ENCRYPTION_KEY 后重新保存密钥。');
                $edit = null;
            }
            if ($edit !== null) {
                unset($edit['access_key'], $edit['secret_key'], $edit['access_key_encrypted'], $edit['secret_key_encrypted']);
            }
        }
        $summary = StorageMigrationService::summary();
        $tasks = Db::fetchAll(
            'SELECT id, task_key, resource_type, resource_id, component, status, error_code, detail,
                    attempts, cleanup_attempts, updated_at
             FROM storage_object_migrations
             ORDER BY updated_at DESC LIMIT 20'
        );
        return View::render('admin/storage-backends', [
            'backends' => StorageBackendService::listSafe(),
            'edit' => $edit,
            'providers' => StorageBackendService::providers(),
            'legacyReady' => \App\Core\ObjectStorage::isEnabled(),
            'poolActive' => StorageRouter::hasPool(),
            'migrationSummary' => $summary,
            'migrationTasks' => $tasks,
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

    public function retryMigration(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();
        $taskId = (int) ($request->post['task_id'] ?? 0);
        if ($taskId <= 0) {
            Flash::error('任务 ID 无效。');
            return Response::redirect('/admin/storage-backends');
        }
        $task = Db::fetch('SELECT id FROM storage_object_migrations WHERE id = ? LIMIT 1', [$taskId]);
        if ($task === null) {
            Flash::error('迁移任务不存在。');
            return Response::redirect('/admin/storage-backends');
        }
        $result = StorageMigrationService::recover($taskId);
        if ($result['ok']) {
            Flash::success('迁移任务已重新推进并完成。');
        } else {
            Flash::error('重试未完成：' . (string) ($result['error'] ?? '未知错误') . '，请查看任务状态。');
        }
        return Response::redirect('/admin/storage-backends');
    }

    public function cancelMigration(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();
        $taskId = (int) ($request->post['task_id'] ?? 0);
        if ($taskId <= 0) {
            Flash::error('任务 ID 无效。');
            return Response::redirect('/admin/storage-backends');
        }
        $result = StorageMigrationService::cancelTasks(['id' => $taskId], true);
        if ($result['cancelled'] > 0) {
            Flash::success('迁移任务已安全终止；源对象保留，数据库归属未改变。');
        } elseif ($result['pending'] > 0) {
            Flash::success('已登记终止请求，任务将在安全检查点停止。');
        } elseif ($result['blocked'] > 0) {
            Flash::error('该任务已提交归属，不能终止；请完成源清理或进入人工核验。');
        } else {
            Flash::error('没有可终止的任务。');
        }
        return Response::redirect('/admin/storage-backends');
    }

    public function resolveMigration(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();
        $taskId = (int) ($request->post['task_id'] ?? 0);
        $resolution = strtolower(trim((string) ($request->post['resolution'] ?? '')));
        if ($taskId <= 0 || !in_array($resolution, ['requeue', 'skip'], true)) {
            Flash::error('任务或处置方式无效。');
            return Response::redirect('/admin/storage-backends');
        }
        $result = StorageMigrationService::resolveManualReview(
            $taskId,
            $resolution,
            (int) (Auth::user()['id'] ?? 0)
        );
        if ($result['ok']) {
            Flash::success($resolution === 'requeue'
                ? '任务已重新排队，将在下一次恢复时继续。'
                : '任务已标记跳过；源对象保留，数据库归属未改变。');
        } else {
            Flash::error('处置失败：' . (string) ($result['error'] ?? '未知错误'));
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
