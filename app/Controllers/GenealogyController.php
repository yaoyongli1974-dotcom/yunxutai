<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\FamilyService;
use App\Services\GenealogyBookService;
use App\Services\GenealogyService;
use App\Services\GenealogyTransferService;
use App\Services\KinshipService;

final class GenealogyController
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
        $tree = GenealogyService::tree(Auth::user(), $familyId, $request->int('center'), $request->int('depth', 3));
        $focusId = $request->int('focus', $request->int('center'));
        if ($focusId <= 0 && !empty($tree['persons'])) {
            $focusId = (int) $tree['persons'][0]['id'];
        }
        $kinship = KinshipService::computeFromFocus($focusId, $tree['persons'], $tree['relations']);
        return View::render('family/genealogy', [
            'title' => '家族谱系',
            'family' => $family,
            'tree' => $tree,
            'focusId' => $focusId,
            'kinship' => $kinship,
            'relations' => GenealogyService::relations(Auth::user(), $familyId),
            'branches' => GenealogyService::branches(Auth::user(), $familyId),
            'persons' => $tree['persons'],
            'relationTypes' => GenealogyService::RELATION_TYPES,
            'canEdit' => Policy::can('person.edit', ['family_id' => $familyId, 'family' => $family], Auth::user()),
            'canReview' => Policy::can('relationship.review', ['family_id' => $familyId, 'family' => $family], Auth::user()),
            'errors' => [], 'noindex' => true,
        ]);
    }

    /** 交互式世系图与亲属称谓 JSON（供点击人物动态切换观察视角）。 */
    public function graph(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $this->family($request, $familyId, 'family.view');
        $tree = GenealogyService::tree(Auth::user(), $familyId, $request->int('center'), $request->int('depth', 3));
        $focusId = $request->int('focus', $request->int('center'));
        if ($focusId <= 0 && !empty($tree['persons'])) {
            $focusId = (int) $tree['persons'][0]['id'];
        }
        $kinship = KinshipService::computeFromFocus($focusId, $tree['persons'], $tree['relations']);
        return Response::json([
            'focus_id' => $focusId,
            'persons' => $tree['persons'],
            'relations' => $tree['relations'],
            'kinship' => $kinship,
            'truncated' => $tree['truncated'],
        ]);
    }

    public function submit(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'relationship.submit');
        try {
            GenealogyService::submit(
                Auth::user(), $familyId,
                (int) $request->input('person_a_id', 0), (int) $request->input('person_b_id', 0),
                (string) $request->input('relationship_type', ''), (string) $request->input('note', '')
            );
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
            return Response::redirect('/families/' . $familyId . '/genealogy');
        }
        Flash::success('关系已提交，待家族管理员审核后进入正式谱系。');
        return Response::redirect('/families/' . $familyId . '/genealogy');
    }

    public function review(Request $request, string $id, string $relationId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'relationship.review');
        try {
            GenealogyService::review(Auth::user(), $familyId, (int) $relationId, (string) $request->input('status', ''));
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/genealogy');
    }

    public function revoke(Request $request, string $id, string $relationId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'family.view');
        try {
            GenealogyService::revoke(Auth::user(), $familyId, (int) $relationId);
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/genealogy');
    }

    public function createBranch(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.edit');
        try {
            GenealogyService::createBranch(
                Auth::user(), $familyId, (string) $request->input('name', ''),
                (int) $request->input('parent_id', 0) ?: null
            );
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/genealogy');
    }

    public function updateBranch(Request $request, string $id, string $branchId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.edit');
        try {
            GenealogyService::updateBranch(
                Auth::user(), $familyId, (int) $branchId, (string) $request->input('name', ''),
                (int) $request->input('parent_id', 0) ?: null
            );
            Flash::success('支系已更新。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/genealogy');
    }

    public function deleteBranch(Request $request, string $id, string $branchId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.edit');
        try {
            GenealogyService::deleteBranch(Auth::user(), $familyId, (int) $branchId);
            Flash::success('支系已删除；相关人物已脱离该支系归属。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/genealogy');
    }

    public function assignBranch(Request $request, string $id, string $personId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($request, $familyId, 'person.edit');
        try {
            GenealogyService::assignBranch(
                Auth::user(), $familyId, (int) $personId, (int) $request->input('branch_id', 0)
            );
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/persons/' . (int) $personId);
    }

    /** 整族可印刷《家族世谱》排版页。 */
    public function book(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $book = GenealogyBookService::compile(Auth::user(), $familyId);
        return View::render('family/genealogy-book', [
            'title' => (string) $book['family']['name'] . ' · 家族世谱印本',
            'book' => $book,
            'noindex' => true,
        ]);
    }

    /** GEDCOM 与 CSV 导入导出工作台页面。 */
    public function transfer(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'family.view');
        return View::render('family/transfer', [
            'title' => '家谱标准格式导入导出',
            'family' => $family,
            'canEdit' => Policy::can('person.edit', ['family_id' => $familyId, 'family' => $family], Auth::user()),
            'preview' => null,
            'noindex' => true,
        ]);
    }

    /** 下载标准 GEDCOM 5.5.1 (.ged) 文件。 */
    public function exportGedcom(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'family.view');
        $ged = GenealogyTransferService::exportGedcom(Auth::user(), $familyId);
        $filename = preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) ($family['slug'] ?? ('family-' . $familyId))) . '.ged';
        return new Response($ged, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** 导入 GEDCOM（支持粘贴文本或上传 .ged 文件，支持预览与正式提交）。 */
    public function importGedcom(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'person.edit');
        $content = $this->readUploadOrText($request, 'gedcom_file', 'gedcom_text');
        $dryRun = $request->bool('dry_run');

        try {
            $res = GenealogyTransferService::importGedcom(Auth::user(), $familyId, $content, $dryRun);
            if ($dryRun) {
                return View::render('family/transfer', [
                    'title' => '家谱标准格式导入导出',
                    'family' => $family,
                    'canEdit' => true,
                    'preview' => ['format' => 'GEDCOM'] + $res,
                    'noindex' => true,
                ]);
            }
            Flash::success(sprintf('GEDCOM 导入完成：新增人物 %d 位，提交待审核关系 %d 条。', (int) $res['imported_persons'], (int) $res['imported_relations']));
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/genealogy/transfer');
    }

    /** 批量导入 CSV（支持预览与正式提交）。 */
    public function importCsv(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $family = $this->family($request, $familyId, 'person.edit');
        $content = $this->readUploadOrText($request, 'csv_file', 'csv_text');
        $dryRun = $request->bool('dry_run');

        try {
            $res = GenealogyTransferService::importCsv(Auth::user(), $familyId, $content, $dryRun);
            if ($dryRun) {
                return View::render('family/transfer', [
                    'title' => '家谱标准格式导入导出',
                    'family' => $family,
                    'canEdit' => true,
                    'preview' => ['format' => 'CSV'] + $res,
                    'noindex' => true,
                ]);
            }
            Flash::success(sprintf('CSV 批量导入完成：新增人物 %d 位，提交待审核关系 %d 条。', (int) $res['imported_persons'], (int) $res['imported_relations']));
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/genealogy/transfer');
    }

    private function readUploadOrText(Request $request, string $fileKey, string $textKey): string
    {
        $file = $request->files[$fileKey] ?? null;
        if (is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !empty($file['tmp_name'])) {
            if ((int) ($file['size'] ?? 0) > 2097152) {
                throw new HttpException(422, '导入文件不能超过 2 MB');
            }
            return (string) file_get_contents((string) $file['tmp_name']);
        }
        return (string) $request->input($textKey, '');
    }
}
