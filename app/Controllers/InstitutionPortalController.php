<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\InstitutionService;
use App\Services\MemorialService;

/**
 * 机构独立工作台（B 端门户）与机构公开品牌页。
 */
final class InstitutionPortalController
{
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $list = InstitutionService::forUser((int) ($user['id'] ?? 0));
        if (count($list) === 1) {
            return Response::redirect('/institution/' . (int) $list[0]['id']);
        }
        return View::render('institution/index', [
            'title' => '机构工作台 · 云叙台',
            'institutions' => $list,
            'noindex' => true,
        ]);
    }

    public function dashboard(Request $request, string $id): Response
    {
        $instId = (int) $id;
        $user = Auth::user();
        $inst = InstitutionService::find($instId);
        if ($inst === null || !InstitutionService::canAccess($instId, $user)) {
            throw new HttpException(404, '机构不存在或无权访问');
        }
        return View::render('institution/dashboard', [
            'title' => (string) ($inst['brand_title'] ?: $inst['name']) . ' · 机构工作台',
            'institution' => $inst,
            'canManage' => InstitutionService::canManage($instId, $user),
            'memorials' => InstitutionService::listMemorials($instId),
            'families' => InstitutionService::attachedFamilies($instId),
            'declarations' => MemorialService::DECLARATIONS,
            'noindex' => true,
        ]);
    }

    public function brand(Request $request, string $id): Response
    {
        $instId = (int) $id;
        $user = Auth::user();
        $inst = InstitutionService::find($instId);
        if ($inst === null || !InstitutionService::canManage($instId, $user)) {
            throw new HttpException(404, '机构不存在或无权管理');
        }
        return View::render('institution/brand', [
            'title' => '品牌设置 · ' . (string) $inst['name'],
            'institution' => $inst,
            'noindex' => true,
        ]);
    }

    public function updateBrand(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $instId = (int) $id;
        $user = Auth::user();
        $inst = InstitutionService::find($instId);
        if ($inst === null || !InstitutionService::canAccess($instId, $user)) {
            throw new HttpException(404, '机构不存在');
        }
        InstitutionService::updateBrand($user, $instId, $request->post);
        Flash::success('机构品牌展示信息已更新。');
        return Response::redirect('/institution/' . $instId . '/brand');
    }

    public function createMemorial(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $instId = (int) $id;
        $user = Auth::user();
        $inst = InstitutionService::find($instId);
        if ($inst === null || !InstitutionService::canAccess($instId, $user)) {
            throw new HttpException(404, '机构不存在');
        }
        try {
            $memorialId = InstitutionService::createMemorialForInstitution($user, $instId, $request->post);
            Flash::success('机构代建纪念馆已创建（#' . $memorialId . '），请补充资料或提交核验后移交家属。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/institution/' . $instId);
    }

    public function handover(Request $request, string $id, string $memorialId): Response
    {
        Csrf::verify($request);
        $instId = (int) $id;
        $user = Auth::user();
        $inst = InstitutionService::find($instId);
        if ($inst === null || !InstitutionService::canAccess($instId, $user)) {
            throw new HttpException(404, '机构不存在');
        }
        try {
            $res = InstitutionService::initiateHandover(
                $user,
                $instId,
                (int) $memorialId,
                (string) $request->input('recipient_email', '')
            );
            $link = url('/stewardship/transfer/' . $res['token']);
            Flash::success('已发起馆主移交，请将确认链接发送给家属「' . $res['to_name'] . '」（仅展示这一次）：' . $link);
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/institution/' . $instId);
    }

    public function publicPage(Request $request, string $slug): Response
    {
        $inst = InstitutionService::findPublicBySlug($slug);
        if ($inst === null) {
            throw new HttpException(404, '机构页面不存在');
        }
        $memorials = InstitutionService::listPublicMemorials((int) $inst['id']);
        return View::render('institution/public', [
            'title' => (string) ($inst['brand_title'] ?: $inst['name']) . ' · 云叙台合作机构',
            'institution' => $inst,
            'memorials' => $memorials,
        ]);
    }
}
