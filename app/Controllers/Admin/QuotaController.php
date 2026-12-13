<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\StorageQuotaService;

/** 后台存储配额管理：只读查看个人/家族空间使用与套餐情况。 */
final class QuotaController
{
    private const OWNER_TYPES = ['user', 'family'];

    public function index(Request $request): Response
    {
        $this->guard();

        $filters = [
            'q' => trim((string) $request->input('q', '')),
            'owner_type' => (string) $request->input('owner_type', ''),
        ];
        if (!in_array($filters['owner_type'], self::OWNER_TYPES, true)) {
            $filters['owner_type'] = '';
        }
        if (mb_strlen($filters['q']) > 80) {
            $filters['q'] = mb_substr($filters['q'], 0, 80);
        }

        $where = '1=1';
        $params = [];
        if ($filters['owner_type'] !== '') {
            $where .= ' AND owner_type = ?';
            $params[] = $filters['owner_type'];
        }
        if ($filters['q'] !== '') {
            $where .= ' AND CAST(owner_id AS CHAR) = ?';
            $params[] = $filters['q'];
        }

        $total = (int) Db::value("SELECT COUNT(*) FROM storage_quotas WHERE {$where}", $params);
        $paginator = Paginator::fromRequest($request, $total, 20);
        $rows = Db::fetchAll(
            "SELECT * FROM storage_quotas WHERE {$where}
             ORDER BY used_bytes DESC, id DESC LIMIT {$paginator->perPage} OFFSET {$paginator->offset}",
            $params
        );

        // 归集所有权属名称，便于后台识别
        $labels = $this->resolveLabels($rows);

        return View::render('admin/quotas/index', [
            'title' => '存储配额',
            'noindex' => true,
            'active' => 'quotas',
            'quotas' => $rows,
            'labels' => $labels,
            'filters' => $filters,
            'paginator' => $paginator,
            'query' => array_filter($filters, static fn (string $v): bool => $v !== ''),
        ]);
    }

    public function show(Request $request, string $type, string $id): Response
    {
        $this->guard();
        $ownerType = in_array($type, self::OWNER_TYPES, true) ? $type : 'user';
        $ownerId = (int) $id;
        $quota = StorageQuotaService::getQuota($ownerType, $ownerId);
        $label = $this->resolveLabels([['owner_type' => $ownerType, 'owner_id' => $ownerId]]);

        return View::render('admin/quotas/show', [
            'title' => '存储配额详情',
            'noindex' => true,
            'active' => 'quotas',
            'quota' => $quota,
            'label' => $label[$ownerType . ':' . $ownerId] ?? ('#' . $ownerId),
        ]);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,string>
     */
    private function resolveLabels(array $rows): array
    {
        $userIds = [];
        $familyIds = [];
        foreach ($rows as $row) {
            if (($row['owner_type'] ?? '') === 'user') {
                $userIds[] = (int) $row['owner_id'];
            } else {
                $familyIds[] = (int) $row['owner_id'];
            }
        }
        $labels = [];
        if ($userIds !== []) {
            $in = implode(',', array_fill(0, count($userIds), '?'));
            foreach (Db::fetchAll("SELECT id, display_name, email FROM users WHERE id IN ({$in})", $userIds) as $u) {
                $labels['user:' . (int) $u['id']] = (string) $u['display_name'] . '（' . (string) $u['email'] . '）';
            }
        }
        if ($familyIds !== []) {
            $in = implode(',', array_fill(0, count($familyIds), '?'));
            foreach (Db::fetchAll("SELECT id, name FROM families WHERE id IN ({$in})", $familyIds) as $f) {
                $labels['family:' . (int) $f['id']] = '家族 · ' . (string) $f['name'];
            }
        }
        return $labels;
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
