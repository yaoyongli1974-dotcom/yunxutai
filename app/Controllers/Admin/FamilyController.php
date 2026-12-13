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

/** 后台家族空间管理：检索、查看详情、暂停/恢复（不动家族内部数据）。 */
final class FamilyController
{
    private const STATUSES = ['active', 'suspended', 'archived'];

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
            $where .= ' AND (f.name LIKE ? OR f.slug LIKE ?)';
            $params[] = $like;
            $params[] = $like;
        }
        if ($filters['status'] !== '') {
            $where .= ' AND f.status = ?';
            $params[] = $filters['status'];
        }

        $total = (int) Db::value("SELECT COUNT(*) FROM families f WHERE {$where}", $params);
        $paginator = Paginator::fromRequest($request, $total, 20);
        $families = Db::fetchAll(
            "SELECT f.*, u.display_name AS owner_name,
                    (SELECT COUNT(*) FROM family_members fm WHERE fm.family_id = f.id AND fm.status = 'active') AS member_count
             FROM families f LEFT JOIN users u ON u.id = f.owner_user_id
             WHERE {$where} ORDER BY f.created_at DESC, f.id DESC
             LIMIT {$paginator->perPage} OFFSET {$paginator->offset}",
            $params
        );

        return View::render('admin/families/index', [
            'title' => '家族管理',
            'noindex' => true,
            'active' => 'families',
            'families' => $families,
            'filters' => $filters,
            'paginator' => $paginator,
            'query' => array_filter($filters, static fn (string $v): bool => $v !== ''),
        ]);
    }

    public function show(Request $request, string $id): Response
    {
        $this->guard();
        return $this->renderShow((int) $id);
    }

    public function suspend(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();
        $family = $this->findFamily((int) $id);

        $reason = trim((string) $request->input('reason', ''));
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            return $this->renderShow((int) $id, ['reason' => '暂停理由需为 5–500 字，并说明已核实的事实依据'], ['reason' => $reason], 422);
        }
        if ((string) $family['status'] === 'suspended') {
            Flash::info('该家族已处于暂停状态。');
            return Response::redirect('/admin/families/' . (int) $family['id']);
        }

        Db::update('families', ['status' => 'suspended'], 'id = ?', [(int) $family['id']]);
        Audit::log('admin.family.suspend', 'family', (int) $family['id'], [
            'reason' => $reason, 'admin_id' => (int) $admin['id'],
        ]);
        Flash::success('家族空间已暂停，成员将暂时无法访问家族页面。');
        return Response::redirect('/admin/families/' . (int) $family['id']);
    }

    public function restore(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();
        $family = $this->findFamily((int) $id);

        if ((string) $family['status'] === 'active') {
            Flash::info('该家族已处于正常状态。');
            return Response::redirect('/admin/families/' . (int) $family['id']);
        }

        Db::update('families', ['status' => 'active'], 'id = ?', [(int) $family['id']]);
        Audit::log('admin.family.restore', 'family', (int) $family['id'], [
            'admin_id' => (int) $admin['id'],
        ]);
        Flash::success('家族空间已恢复正常。');
        return Response::redirect('/admin/families/' . (int) $family['id']);
    }

    private function renderShow(int $id, array $errors = [], array $old = [], int $status = 200): Response
    {
        $family = $this->findFamily($id);
        $counts = [
            'members' => (int) Db::value("SELECT COUNT(*) FROM family_members WHERE family_id = ? AND status = 'active'", [$id]),
            'persons' => (int) Db::value('SELECT COUNT(*) FROM family_persons WHERE family_id = ? AND deleted_at IS NULL', [$id]),
            'archives' => (int) Db::value("SELECT COUNT(*) FROM archives WHERE family_id = ? AND status <> 'deleted'", [$id]),
            'events' => (int) Db::value("SELECT COUNT(*) FROM family_events WHERE family_id = ? AND status = 'active'", [$id]),
        ];
        $recentMembers = Db::fetchAll(
            "SELECT fm.role, fm.status, fm.joined_at, u.display_name, u.email
             FROM family_members fm JOIN users u ON u.id = fm.user_id
             WHERE fm.family_id = ? ORDER BY FIELD(fm.role,'owner','admin','genealogy_editor','archive_editor','member','guest'), fm.id
             LIMIT 20",
            [$id]
        );

        return View::render('admin/families/show', [
            'title' => '家族 · ' . $family['name'],
            'noindex' => true,
            'active' => 'families',
            'family' => $family,
            'counts' => $counts,
            'recentMembers' => $recentMembers,
            'errors' => $errors,
            'old' => $old,
        ], 'layout', $status);
    }

    private function findFamily(int $id): array
    {
        $family = Db::fetch(
            'SELECT f.*, u.display_name AS owner_name FROM families f
             LEFT JOIN users u ON u.id = f.owner_user_id WHERE f.id = ? LIMIT 1',
            [$id]
        );
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        return $family;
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
