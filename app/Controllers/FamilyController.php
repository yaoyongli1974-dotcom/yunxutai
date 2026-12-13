<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\DualApprovalService;
use App\Services\FamilyAnnualChronicleService;
use App\Services\FamilyPersonService;
use App\Services\FamilySearchService;
use App\Services\FamilyService;
use App\Services\MigrationMapService;

final class FamilyController
{
    public function index(Request $request): Response
    {
        $user = Auth::user();
        return View::render('family/index', [
            'title' => '我的家族',
            'families' => FamilyService::forUser($user),
            'restorableFamilies' => FamilyService::restorableForUser($user),
            'noindex' => true,
        ]);
    }

    public function create(Request $request): Response
    {
        return View::render('family/create', [
            'title' => '创建家族',
            'errors' => [], 'old' => [], 'noindex' => true,
        ]);
    }

    public function store(Request $request): Response
    {
        Csrf::verify($request);
        $slug = strtolower(trim((string) $request->input('slug', '')));
        if ($slug === '') {
            $slug = 'family-' . substr(bin2hex(random_bytes(5)), 0, 10);
        }
        try {
            $id = FamilyService::create(
                Auth::user(),
                (string) $request->input('name', ''),
                $slug,
                [
                    'surname' => $request->input('surname', ''),
                    'description' => $request->input('description', ''),
                    'origin_place' => $request->input('origin_place', ''),
                    'privacy' => $request->input('privacy', 'private'),
                ]
            );
        } catch (HttpException $e) {
            return View::render('family/create', [
                'title' => '创建家族',
                'errors' => [$e->getMessage()], 'old' => $request->post, 'noindex' => true,
            ], 'layout', $e->getStatusCode());
        }
        Flash::success('家族已创建。创建者默认为家族负责人。');
        return Response::redirect('/families/' . $id);
    }

    /** @param array<string,mixed> $user */
    private function family(Request $request, string $id, string $capability): array
    {
        $familyId = (int) $id;
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can($capability, ['family_id' => $familyId, 'family' => $family], Auth::user())) {
            throw new HttpException(404, '家族不存在');
        }
        return $family;
    }

    public function show(Request $request, string $id): Response
    {
        $family = $this->family($request, $id, 'family.view');
        $familyId = (int) $family['id'];
        $user = Auth::user();
        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        $relatedMemorials = Db::fetchAll(
            "SELECT * FROM memorials WHERE family_id = ? AND status = 'active' ORDER BY id",
            [$familyId]
        );
        $relatedMemorials = array_values(array_filter(
            $relatedMemorials,
            static fn (array $memorial): bool => Policy::canView($memorial, $user)
        ));
        return View::render('family/show', [
            'title' => (string) $family['name'],
            'family' => $family,
            'role' => $role,
            'canManage' => Policy::can('family.manage', ['family_id' => $familyId, 'family' => $family], $user),
            'counts' => [
                'members' => (int) Db::value("SELECT COUNT(*) FROM family_members WHERE family_id = ? AND status = 'active'", [$familyId]),
                'persons' => (int) Db::value('SELECT COUNT(*) FROM family_persons WHERE family_id = ? AND deleted_at IS NULL', [$familyId]),
                'archives' => (int) Db::value("SELECT COUNT(*) FROM archives WHERE family_id = ? AND status <> 'deleted'", [$familyId]),
                'events' => (int) Db::value("SELECT COUNT(*) FROM family_events WHERE family_id = ? AND status = 'active'", [$familyId]),
            ],
            'pending' => (int) Db::value("SELECT COUNT(*) FROM person_relationships WHERE family_id = ? AND status = 'pending'", [$familyId]),
            'relatedMemorials' => $relatedMemorials,
            'noindex' => true,
        ]);
    }

    public function edit(Request $request, string $id): Response
    {
        $family = $this->family($request, $id, 'family.manage');
        return View::render('family/edit', [
            'title' => '编辑家族资料', 'family' => $family, 'errors' => [], 'noindex' => true,
        ]);
    }

    public function update(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $family = $this->family($request, $id, 'family.manage');
        try {
            $proposalId = FamilyService::update(Auth::user(), (int) $family['id'], [
                'name' => $request->input('name', ''),
                'surname' => $request->input('surname', ''),
                'description' => $request->input('description', ''),
                'origin_place' => $request->input('origin_place', ''),
                'privacy' => $request->input('privacy', 'private'),
            ]);
        } catch (HttpException $e) {
            return View::render('family/edit', [
                'title' => '编辑家族资料', 'family' => $family,
                'errors' => [$e->getMessage()], 'noindex' => true,
            ], 'layout', $e->getStatusCode());
        }
        Flash::success($proposalId !== null
            ? '家族资料已保存；可见范围变更已提交双人共审，需另一位管理员批准。'
            : '家族资料已保存。');
        return Response::redirect('/families/' . (int) $family['id']);
    }

    public function members(Request $request, string $id): Response
    {
        $family = $this->family($request, $id, 'family.members.manage');
        $familyId = (int) $family['id'];
        return View::render('family/members', [
            'title' => '家族成员',
            'family' => $family,
            'members' => FamilyService::members(Auth::user(), $familyId),
            'invitations' => Db::fetchAll(
                "SELECT id, email, role, status, expires_at FROM family_invitations WHERE family_id = ? AND status = 'pending' ORDER BY id",
                [$familyId]
            ),
            'errors' => [], 'noindex' => true,
        ]);
    }

    public function invite(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $family = $this->family($request, $id, 'family.members.manage');
        try {
            $invite = FamilyService::invite(
                Auth::user(), (int) $family['id'],
                (string) $request->input('email', ''), (string) $request->input('role', 'member')
            );
        } catch (HttpException $e) {
            return View::render('family/members', [
                'title' => '家族成员', 'family' => $family,
                'members' => FamilyService::members(Auth::user(), (int) $family['id']),
                'invitations' => [], 'errors' => [$e->getMessage()], 'noindex' => true,
            ], 'layout', $e->getStatusCode());
        }
        Flash::success('邀请已创建，7 天内有效。邀请链接：' . url('/invitations/' . $invite['token']));
        return Response::redirect('/families/' . (int) $family['id'] . '/members');
    }

    public function updateRole(Request $request, string $id, string $userId): Response
    {
        Csrf::verify($request);
        $family = $this->family($request, $id, 'family.members.manage');
        try {
            $proposalId = FamilyService::updateRole(Auth::user(), (int) $family['id'], (int) $userId, (string) $request->input('role', ''));
            Flash::success($proposalId !== null
                ? '负责人提升提案已提交，需另一位家族管理员复核。'
                : '成员角色已更新。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . (int) $family['id'] . '/members');
    }

    public function removeMember(Request $request, string $id, string $userId): Response
    {
        Csrf::verify($request);
        $family = $this->family($request, $id, 'family.members.manage');
        FamilyService::removeMember(Auth::user(), (int) $family['id'], (int) $userId);
        return Response::redirect('/families/' . (int) $family['id'] . '/members');
    }

    public function revokeInvitation(Request $request, string $id, string $invitationId): Response
    {
        Csrf::verify($request);
        $family = $this->family($request, $id, 'family.members.manage');
        FamilyService::revokeInvitation(Auth::user(), (int) $invitationId);
        return Response::redirect('/families/' . (int) $family['id'] . '/members');
    }

    public function leave(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $family = $this->family($request, $id, 'family.view');
        FamilyService::leave(Auth::user(), (int) $family['id']);
        Flash::success('已退出家族。');
        return Response::redirect('/families');
    }

    public function archive(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $family = $this->family($request, $id, 'family.manage');
        FamilyService::archive(Auth::user(), (int) $family['id']);
        Flash::success('家族已归档；成员与访客暂时无法访问，可由负责人在管理入口恢复。');
        return Response::redirect('/families');
    }

    public function suspend(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $family = $this->family($request, $id, 'family.manage');
        FamilyService::suspend(Auth::user(), (int) $family['id']);
        Flash::success('家族已停用；可稍后在管理入口恢复。');
        return Response::redirect('/families');
    }

    public function restore(Request $request, string $id): Response
    {
        Csrf::verify($request);
        // 恢复入口面向已归档/停用家族：find() 不返回非 active 家族，Service 内部直接查库授权。
        $changed = FamilyService::restore(Auth::user(), (int) $id);
        $changed ? Flash::success('家族已恢复为启用状态。') : Flash::error('该家族当前已启用，无需恢复。');
        return Response::redirect('/families');
    }

    /** 家族年度记忆年记页面。 */
    public function chronicle(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $year = $request->int('year', (int) date('Y'));
        $report = FamilyAnnualChronicleService::build(Auth::user(), $familyId, $year);
        return View::render('family/chronicle', [
            'title' => (string) $report['family']['name'] . ' · ' . (int) $report['year'] . ' 家族记忆年记',
            'family' => $report['family'],
            'report' => $report,
            'canUpload' => Policy::can('archive.upload', ['family_id' => $familyId, 'family' => $report['family']], Auth::user()),
            'noindex' => true,
        ]);
    }

    /** 将本年度家族记忆年记永久归档至数字档案馆。 */
    public function archiveChronicle(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $year = (int) $request->input('year', (int) date('Y'));
        $archiveId = FamilyAnnualChronicleService::archiveChronicle(Auth::user(), $familyId, $year);
        Flash::success('已将 ' . $year . ' 年度家族记忆年记归档至数字档案馆。');
        return Response::redirect('/archives/' . $archiveId);
    }

    /** 家族记忆统一全文检索。 */
    public function search(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $user = Auth::user();
        $result = FamilySearchService::search($user, $familyId, [
            'q' => (string) ($request->query['q'] ?? ''),
            'scope' => (string) ($request->query['scope'] ?? 'all'),
            'location' => (string) ($request->query['location'] ?? ''),
            'year_from' => (int) ($request->query['year_from'] ?? 0),
            'year_to' => (int) ($request->query['year_to'] ?? 0),
            'person_id' => (int) ($request->query['person_id'] ?? 0),
        ]);
        return View::render('family/search', [
            'title' => (string) $result['family']['name'] . ' · 家族记忆检索',
            'family' => $result['family'],
            'result' => $result,
            'allPersons' => FamilyPersonService::listVisible($user, $familyId),
            'noindex' => true,
        ]);
    }

    /** 家族迁徙足迹与祖籍地脉图。 */
    public function migrationMap(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $map = MigrationMapService::build(Auth::user(), $familyId);
        return View::render('family/migration-map', [
            'title' => (string) $map['family']['name'] . ' · 家族迁徙足迹图',
            'family' => $map['family'],
            'map' => $map,
            'noindex' => true,
        ]);
    }

    /** 高敏操作双人共审护栏页面。 */
    public function approvals(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $user = Auth::user();
        $family = $this->family($request, $id, 'family.manage');
        return View::render('family/approvals', [
            'title' => (string) $family['name'] . ' · 双人共审护栏',
            'family' => $family,
            'approvals' => DualApprovalService::listForFamily($user, $familyId),
            'actions' => DualApprovalService::ACTIONS,
            'isOwner' => Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) === 'owner',
            'currentUserId' => (int) ($user['id'] ?? 0),
            'noindex' => true,
        ]);
    }

    public function toggleDualApproval(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        try {
            DualApprovalService::setEnabled(Auth::user(), $familyId, $request->bool('enabled'));
            Flash::success('双人共审开关已更新。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/approvals');
    }

    public function proposeApproval(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $actionType = (string) $request->input('action_type', '');
        $targetId = (int) $request->input('target_id', 0);
        $targetType = match ($actionType) {
            'archive.archive' => 'archive',
            'member.promote_owner' => 'family_member',
            default => 'family',
        };
        $payload = [];
        if ($actionType === 'family.privacy_change') {
            $payload['privacy'] = (string) $request->input('privacy', 'private');
        }
        try {
            DualApprovalService::propose(
                Auth::user(),
                $familyId,
                $actionType,
                $targetType,
                $targetId,
                $payload,
                (string) $request->input('reason', '')
            );
            Flash::success('高敏操作提案已提交，需另一位家族管理员复核后方可执行。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/approvals');
    }

    public function reviewApproval(Request $request, string $id, string $approvalId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $approve = (string) $request->input('decision', '') === 'approve';
        try {
            $res = DualApprovalService::review(
                Auth::user(),
                $familyId,
                (int) $approvalId,
                $approve,
                (string) $request->input('note', '')
            );
            Flash::success($res['status'] === 'executed' ? '复核通过，高敏操作已安全执行。' : '已驳回该高敏操作提案。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/approvals');
    }
}
