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
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\GenealogyService;
use App\Services\PersonDetailService;

final class FamilyPersonController
{
    private function family(Request $request, int $familyId, string $capability): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can($capability, ['family_id' => $familyId, 'family' => $family], Auth::user())) {
            throw new HttpException(404, '家族不存在');
        }
        return $family;
    }

    public function index(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'family.view');
        $rows = Db::fetchAll(
            'SELECT * FROM family_persons WHERE family_id = ? AND deleted_at IS NULL ORDER BY id LIMIT 200',
            [$familyId]
        );
        $persons = FamilyPersonService::visibleRows(Auth::user(), $rows);
        $canEdit = Policy::can('person.edit', ['family_id' => $familyId, 'family' => $family], Auth::user());
        return View::render('family/persons/index', [
            'title' => '家族人物', 'family' => $family, 'persons' => $persons,
            'canEdit' => $canEdit,
            'deletedPersons' => $canEdit ? Db::fetchAll(
                'SELECT id, name, deleted_at FROM family_persons WHERE family_id = ? AND deleted_at IS NOT NULL ORDER BY deleted_at DESC LIMIT 100',
                [$familyId]
            ) : [],
            'duplicates' => Policy::can('person.merge', ['family_id' => $familyId], Auth::user())
                ? GenealogyService::duplicates($familyId) : [],
            'noindex' => true,
        ]);
    }

    public function create(Request $request, string $id): Response
    {
        $family = $this->family($request, (int) $id, 'person.edit');
        return View::render('family/persons/create', [
            'title' => '新增人物', 'family' => $family, 'errors' => [], 'old' => [],
            'noindex' => true,
        ]);
    }

    public function store(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'person.edit');
        try {
            $personId = FamilyPersonService::create(Auth::user(), $familyId, $request->post);
        } catch (HttpException $e) {
            return View::render('family/persons/create', [
                'title' => '新增人物', 'family' => $family,
                'errors' => [$e->getMessage()], 'old' => $request->post, 'noindex' => true,
            ], 'layout', $e->getStatusCode());
        }
        Flash::success('人物已创建；新建资料默认为待核验状态，不会自动成为公开事实。');
        return Response::redirect('/families/' . $familyId . '/persons/' . $personId);
    }

    public function show(Request $request, string $id, string $personId): Response
    {
        $person = FamilyPersonService::getVisible(Auth::user(), (int) $personId);
        if ($person === null || (int) $person['family_id'] !== (int) $id) {
            throw new HttpException(404, '人物不存在');
        }
        $family = $this->family($request, (int) $id, 'family.view');
        $user = Auth::user();
        $canEdit = Policy::can('person.edit', ['family_id' => (int) $id, 'family' => $family], $user);

        $links = Db::fetchAll(
            'SELECT l.*, m.title AS memorial_title, m.slug AS memorial_slug,
                    m.status AS memorial_status, m.visibility AS memorial_visibility,
                    m.verification_status AS memorial_verification
             FROM person_memorial_links l JOIN memorials m ON m.id = l.memorial_id
             WHERE l.person_id = ? AND l.status = ? ORDER BY l.id',
            [(int) $personId, 'active']
        );
        $links = array_values(array_filter($links, static fn (array $link): bool => Policy::canView([
            'id' => (int) $link['memorial_id'],
            'status' => (string) $link['memorial_status'],
            'visibility' => (string) $link['memorial_visibility'],
            'verification_status' => (string) $link['memorial_verification'],
        ], $user)));

        $memorials = [];
        if ($canEdit) {
            if (($user['role'] ?? '') === 'admin') {
                $memorials = Db::fetchAll(
                    "SELECT * FROM memorials WHERE status = 'active' ORDER BY id LIMIT 200"
                );
            } else {
                $memorials = Db::fetchAll(
                    "SELECT m.* FROM memorials m
                     JOIN memorial_members mm ON mm.memorial_id = m.id
                     WHERE m.status = 'active' AND mm.user_id = ? AND mm.status = 'active'
                     ORDER BY m.id LIMIT 200",
                    [(int) $user['id']]
                );
            }
            $memorials = array_values(array_filter(
                $memorials,
                static fn (array $memorial): bool => Policy::canEdit($memorial, $user)
            ));
        }

        $linkedArchives = [];
        $rows = Db::fetchAll(
            "SELECT a.id, a.title, a.family_id, a.privacy, a.status
             FROM archive_person_links l
             JOIN archives a ON a.id = l.archive_id AND a.status <> 'deleted'
             WHERE l.person_id = ? ORDER BY a.id DESC LIMIT 50",
            [(int) $personId]
        );
        $linkedArchives = array_values(array_filter($rows, static function (array $row) use ($user, $id): bool {
            if ((int) $row['family_id'] !== (int) $id) {
                return false;
            }
            return Policy::canViewResource('archive', (int) $row['id'], isset($user['id']) ? (int) $user['id'] : null);
        }));

        $extras = PersonDetailService::extras($user, (int) $id, (int) $personId);

        return View::render('family/persons/show', [
            'title' => (string) $person['name'],
            'family' => $family,
            'person' => $person,
            'canEdit' => $canEdit,
            'canDelete' => Policy::can('person.merge', ['family_id' => (int) $id], $user),
            'transferFamilies' => $canEdit ? FamilyService::manageableFamilies($user, (int) $id) : [],
            'links' => $links,
            'memorials' => $memorials,
            'linkedArchives' => $linkedArchives,
            'timeline' => FamilyPersonService::timeline($user, (int) $id, (int) $personId),
            'branches' => GenealogyService::branches($user, (int) $id),
            'assigned' => array_column(
                Db::fetchAll('SELECT branch_id FROM person_branch_members WHERE person_id = ?', [(int) $personId]),
                'branch_id'
            ),
            'relations' => $extras['relations'],
            'linkedFamilies' => $extras['linked_families'],
            'oralSessions' => $extras['oral_sessions'],
            'facts' => $extras['facts'],
            'aiLogs' => $extras['ai_logs'],
            'disputes' => $extras['disputes'],
            'noindex' => true,
        ]);
    }

    public function edit(Request $request, string $id, string $personId): Response
    {
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'person.edit');
        $person = Db::fetch(
            'SELECT * FROM family_persons WHERE id = ? AND family_id = ? AND deleted_at IS NULL LIMIT 1',
            [(int) $personId, $familyId]
        );
        if ($person === null) {
            throw new HttpException(404, '人物不存在');
        }
        return View::render('family/persons/edit', [
            'title' => '编辑人物', 'family' => $family, 'person' => $person,
            'errors' => [], 'noindex' => true,
        ]);
    }

    public function update(Request $request, string $id, string $personId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'person.edit');
        try {
            FamilyPersonService::update(Auth::user(), $familyId, (int) $personId, $request->post);
        } catch (HttpException $e) {
            $person = Db::fetch('SELECT * FROM family_persons WHERE id = ? LIMIT 1', [(int) $personId]) ?? [];
            return View::render('family/persons/edit', [
                'title' => '编辑人物', 'family' => $family, 'person' => $person,
                'errors' => [$e->getMessage()], 'noindex' => true,
            ], 'layout', $e->getStatusCode());
        }
        Flash::success('人物资料已保存。');
        return Response::redirect('/families/' . $familyId . '/persons/' . (int) $personId);
    }

    public function linkMemorial(Request $request, string $id, string $personId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.edit');
        FamilyPersonService::linkMemorial(
            Auth::user(), $familyId, (int) $personId, (int) $request->input('memorial_id', 0),
            (string) $request->input('note', '')
        );
        Flash::success('纪念馆已关联至该人物。');
        return Response::redirect('/families/' . $familyId . '/persons/' . (int) $personId);
    }

    public function delete(Request $request, string $id, string $personId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.merge');
        FamilyPersonService::delete(Auth::user(), $familyId, (int) $personId);
        Flash::success('人物已删除（软删除，可由管理员恢复）。');
        return Response::redirect('/families/' . $familyId . '/persons');
    }

    public function restore(Request $request, string $id, string $personId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.edit');
        $changed = FamilyPersonService::restore(Auth::user(), $familyId, (int) $personId);
        $changed ? Flash::success('人物已恢复。') : Flash::error('该人物未被删除，无需恢复。');
        return Response::redirect('/families/' . $familyId . '/persons/' . (int) $personId);
    }

    public function transfer(Request $request, string $id, string $personId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.edit');
        try {
            $targetId = FamilyPersonService::transfer(
                Auth::user(), $familyId, (int) $personId, (int) $request->input('target_family_id', 0)
            );
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
            return Response::redirect('/families/' . $familyId . '/persons/' . (int) $personId);
        }
        Flash::success('人物已转移至目标家族。');
        return Response::redirect('/families/' . $targetId . '/persons/' . (int) $personId);
    }

    public function mergeForm(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'person.merge');
        return View::render('family/persons/merge', [
            'title' => '合并重复人物', 'family' => $family,
            'persons' => Db::fetchAll(
                'SELECT id, name, birth_date FROM family_persons WHERE family_id = ? AND deleted_at IS NULL ORDER BY name, id',
                [$familyId]
            ),
            'mergeCandidates' => GenealogyService::mergeCandidates(Auth::user(), $familyId),
            'mergeLogs' => GenealogyService::mergeLogs(Auth::user(), $familyId),
            'errors' => [], 'noindex' => true,
        ]);
    }

    public function merge(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'person.merge');
        try {
            GenealogyService::mergePersons(
                Auth::user(), $familyId,
                (int) $request->input('primary_id', 0), (int) $request->input('duplicate_id', 0)
            );
        } catch (HttpException $e) {
            return View::render('family/persons/merge', [
                'title' => '合并重复人物', 'family' => $family,
                'persons' => Db::fetchAll('SELECT id, name, birth_date FROM family_persons WHERE family_id = ? AND deleted_at IS NULL ORDER BY name, id', [$familyId]),
                'mergeCandidates' => GenealogyService::mergeCandidates(Auth::user(), $familyId),
                'mergeLogs' => GenealogyService::mergeLogs(Auth::user(), $familyId),
                'errors' => [$e->getMessage()], 'noindex' => true,
            ], 'layout', $e->getStatusCode());
        }
        Flash::success('重复人物已合并；已保存可验证快照，可在合并历史中申请撤销。');
        return Response::redirect('/families/' . $familyId . '/persons/merge');
    }

    public function restoreMerge(Request $request, string $id, string $mergeLogId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.merge');
        try {
            GenealogyService::restoreMerge(Auth::user(), $familyId, (int) $mergeLogId);
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
            return Response::redirect('/families/' . $familyId . '/persons/merge');
        }
        Flash::success('人物合并已撤销，关联与人物状态已按快照恢复。');
        return Response::redirect('/families/' . $familyId . '/persons/merge');
    }

    public function reviewMergeCandidate(Request $request, string $id, string $candidateId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.merge');
        try {
            GenealogyService::reviewMergeCandidate(
                Auth::user(), $familyId, (int) $candidateId, (string) $request->input('decision', '')
            );
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
            return Response::redirect('/families/' . $familyId . '/persons/merge');
        }
        Flash::success('重复人物候选已处理。');
        return Response::redirect('/families/' . $familyId . '/persons/merge');
    }
}
