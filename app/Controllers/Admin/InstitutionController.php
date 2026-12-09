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
use App\Models\User;
use App\Services\InstitutionService;

/**
 * 机构租户管理后台（面向合作纪念园区 / 殡葬服务机构）：
 * 基于 InstitutionService 统一入口，显式挂载家族与机构成员，不越权改动家族自身权限。
 */
final class InstitutionController
{
    public function index(Request $request): Response
    {
        $this->guard();

        $institutions = InstitutionService::all();
        $familiesByInst = [];
        $membersByInst = [];
        foreach ($institutions as $inst) {
            $iid = (int) $inst['id'];
            $familiesByInst[$iid] = InstitutionService::attachedFamilies($iid);
            $membersByInst[$iid] = InstitutionService::members($iid);
        }

        $unassignedFamilies = Db::fetchAll(
            'SELECT f.id, f.name, f.slug FROM families f
             LEFT JOIN family_institutions fi ON fi.family_id = f.id
             WHERE fi.family_id IS NULL ORDER BY f.id DESC LIMIT 100'
        );

        return View::render('admin/institutions', [
            'title' => '机构管理',
            'noindex' => true,
            'active' => 'institutions',
            'institutions' => $institutions,
            'familiesByInst' => $familiesByInst,
            'membersByInst' => $membersByInst,
            'unassignedFamilies' => $unassignedFamilies,
        ]);
    }

    public function create(Request $request): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();

        $name = trim((string) $request->input('name', ''));
        $slug = strtolower(trim((string) $request->input('slug', '')));
        $contact = trim((string) $request->input('contact', ''));

        try {
            $config = $contact !== '' ? ['contact' => mb_substr($contact, 0, 200)] : [];
            InstitutionService::create($admin, $name, $slug, $config);
            Flash::success('合作机构已创建。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/admin/institutions');
    }

    public function updateStatus(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();
        try {
            InstitutionService::updateStatus($admin, (int) $id, (string) $request->input('status', ''));
            Flash::success('机构状态已更新。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/admin/institutions');
    }

    public function attachFamily(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();
        try {
            InstitutionService::attachFamily($admin, (int) $id, (int) $request->input('family_id', 0));
            Flash::success('已将家族显式关联到该机构。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/admin/institutions');
    }

    public function detachFamily(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();
        try {
            InstitutionService::detachFamily($admin, (int) $id, (int) $request->input('family_id', 0));
            Flash::success('已解除家族与该机构的关联。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/admin/institutions');
    }

    public function addMember(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();
        $email = mb_strtolower(trim((string) $request->input('email', '')));
        $role = (string) $request->input('role', 'member');
        $target = $email !== '' ? User::findByEmail($email) : null;
        if ($target === null) {
            Flash::error('未找到该邮箱对应的平台用户。');
            return Response::redirect('/admin/institutions');
        }
        try {
            InstitutionService::addMember($admin, (int) $id, (int) $target['id'], $role);
            Flash::success('已添加机构成员：' . (string) $target['display_name'] . '（' . $role . '）。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/admin/institutions');
    }

    /** @return array<string,mixed> */
    private function guard(): array
    {
        $admin = Auth::user();
        if ($admin === null || ($admin['role'] ?? '') !== 'admin') {
            throw new HttpException(403, '没有访问权限');
        }
        return $admin;
    }
}
