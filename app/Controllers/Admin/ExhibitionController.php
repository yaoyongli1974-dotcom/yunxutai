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
use App\Services\ExhibitionService;

/** 后台展馆运营：检索展览、查看、下线（处置违规对外展览）。 */
final class ExhibitionController
{
    private const STATUSES = ['draft', 'review', 'published', 'offline'];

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
            $where .= ' AND e.title LIKE ?';
            $params[] = '%' . $filters['q'] . '%';
        }
        if ($filters['status'] !== '') {
            $where .= ' AND e.status = ?';
            $params[] = $filters['status'];
        }

        $total = (int) Db::value("SELECT COUNT(*) FROM exhibitions e WHERE {$where}", $params);
        $paginator = Paginator::fromRequest($request, $total, 20);
        $exhibitions = Db::fetchAll(
            "SELECT e.*, f.name AS family_name, u.display_name AS creator_name
             FROM exhibitions e LEFT JOIN families f ON f.id = e.family_id
             LEFT JOIN users u ON u.id = e.created_by
             WHERE {$where} ORDER BY e.created_at DESC, e.id DESC
             LIMIT {$paginator->perPage} OFFSET {$paginator->offset}",
            $params
        );

        return View::render('admin/exhibitions/index', [
            'title' => '展馆管理',
            'noindex' => true,
            'active' => 'exhibitions',
            'exhibitions' => $exhibitions,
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

    /** 强制下线：以平台运营权将展览置为 offline，绕过家族角色限制。 */
    public function offline(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();
        $exhibition = $this->findExhibition((int) $id);

        $reason = trim((string) $request->input('reason', ''));
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            return $this->renderShow((int) $id, ['reason' => '下线理由需为 5–500 字'], ['reason' => $reason], 422);
        }
        Db::update('exhibitions', ['status' => 'offline'], 'id = ?', [(int) $exhibition['id']]);
        Audit::log('admin.exhibition.offline', 'exhibition', (int) $exhibition['id'], [
            'reason' => $reason, 'admin_id' => (int) $admin['id'], 'family_id' => (int) $exhibition['family_id'],
        ]);
        Flash::success('展览已强制下线，访客将不可访问。');
        return Response::redirect('/admin/exhibitions/' . (int) $exhibition['id']);
    }

    private function renderShow(int $id, array $errors = [], array $old = [], int $status = 200): Response
    {
        $exhibition = $this->findExhibition($id);
        return View::render('admin/exhibitions/show', [
            'title' => '展览 · ' . $exhibition['title'],
            'noindex' => true,
            'active' => 'exhibitions',
            'exhibition' => $exhibition,
            'items' => ExhibitionService::items($id),
            'errors' => $errors,
            'old' => $old,
        ], 'layout', $status);
    }

    private function findExhibition(int $id): array
    {
        $exhibition = Db::fetch(
            'SELECT e.*, f.name AS family_name, u.display_name AS creator_name
             FROM exhibitions e LEFT JOIN families f ON f.id = e.family_id
             LEFT JOIN users u ON u.id = e.created_by WHERE e.id = ? LIMIT 1',
            [$id]
        );
        if ($exhibition === null) {
            throw new HttpException(404, '展览不存在');
        }
        return $exhibition;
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
