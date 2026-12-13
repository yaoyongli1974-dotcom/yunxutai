<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\ArchiveService;

/** 后台档案管理：检索档案、查看详情、处置删除申请（不直接越权操作家族内部数据）。 */
final class ArchiveController
{
    private const STATUSES = ['active', 'archived', 'delete_requested', 'deleted'];

    public function index(Request $request): Response
    {
        $this->guard();

        $filters = [
            'q' => trim((string) $request->input('q', '')),
            'status' => (string) $request->input('status', ''),
        ];
        if (!in_array($filters['status'], self::STATUSES, true)) {
            $filters['status'] = '';
        }
        if (mb_strlen($filters['q']) > 80) {
            $filters['q'] = mb_substr($filters['q'], 0, 80);
        }

        $where = '1=1';
        $params = [];
        if ($filters['q'] !== '') {
            $like = '%' . $filters['q'] . '%';
            $where .= ' AND a.title LIKE ?';
            $params[] = $like;
        }
        if ($filters['status'] !== '') {
            $where .= ' AND a.status = ?';
            $params[] = $filters['status'];
        }

        $total = (int) Db::value("SELECT COUNT(*) FROM archives a WHERE {$where}", $params);
        $paginator = Paginator::fromRequest($request, $total, 20);
        $archives = Db::fetchAll(
            "SELECT a.*, f.name AS family_name, u.display_name AS creator_name
             FROM archives a
             LEFT JOIN families f ON f.id = a.family_id
             LEFT JOIN users u ON u.id = a.created_by
             WHERE {$where} ORDER BY a.created_at DESC, a.id DESC
             LIMIT {$paginator->perPage} OFFSET {$paginator->offset}",
            $params
        );

        return View::render('admin/archives/index', [
            'title' => '档案管理',
            'noindex' => true,
            'active' => 'archives',
            'archives' => $archives,
            'filters' => $filters,
            'paginator' => $paginator,
            'query' => array_filter($filters, static fn (string $v): bool => $v !== ''),
        ]);
    }

    public function show(Request $request, string $id): Response
    {
        $this->guard();
        $archive = Db::fetch(
            'SELECT a.*, f.name AS family_name, u.display_name AS creator_name
             FROM archives a LEFT JOIN families f ON f.id = a.family_id
             LEFT JOIN users u ON u.id = a.created_by WHERE a.id = ? LIMIT 1',
            [(int) $id]
        );
        if ($archive === null) {
            throw new HttpException(404, '档案不存在');
        }
        $files = Db::fetchAll('SELECT * FROM archive_files WHERE archive_id = ? ORDER BY id LIMIT 50', [(int) $id]);

        return View::render('admin/archives/show', [
            'title' => '档案 · ' . $archive['title'],
            'noindex' => true,
            'active' => 'archives',
            'archive' => $archive,
            'files' => $files,
        ]);
    }

    /** 处置删除申请：approve=1 通过（标记删除并入队清理），approve=0 驳回恢复在用。 */
    public function decideDelete(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();
        $archive = Db::fetch('SELECT * FROM archives WHERE id = ? LIMIT 1', [(int) $id]);
        if ($archive === null) {
            throw new HttpException(404, '档案不存在');
        }
        if ((string) $archive['status'] !== 'delete_requested') {
            Flash::error('该档案没有待处理的删除申请。');
            return Response::redirect('/admin/archives/' . (int) $id);
        }

        $approve = $request->bool('approve');
        ArchiveService::approveDeleteAsAdmin((int) $id, $approve, (int) $admin['id']);
        Audit::log($approve ? 'admin.archive.delete.approve' : 'admin.archive.delete.reject', 'archive', (int) $id, [
            'admin_id' => (int) $admin['id'], 'family_id' => (int) $archive['family_id'],
        ]);

        Flash::success($approve ? '删除申请已通过，档案将进入清理流程。' : '删除申请已驳回，档案恢复正常。');
        return Response::redirect('/admin/archives/' . (int) $id);
    }

    private function guard(): array
    {
        $admin = Auth::user();
        if ($admin === null || ($admin['role'] ?? '') !== 'admin') {
            throw new HttpException(403, '没有访问权限');
        }
        return $admin;
    }
}
