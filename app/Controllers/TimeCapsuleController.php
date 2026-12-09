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
use App\Services\TimeCapsuleService;

final class TimeCapsuleController
{
    public function index(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $user = Auth::user();
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }
        $isMember = Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) !== null;
        return View::render('family/capsules', [
            'title' => (string) $family['name'] . ' · 时间胶囊',
            'family' => $family,
            'capsules' => TimeCapsuleService::listForFamily($user, $familyId),
            'isMember' => $isMember,
            'currentUserId' => (int) ($user['id'] ?? 0),
            'noindex' => true,
        ]);
    }

    public function store(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        try {
            TimeCapsuleService::create(Auth::user(), $familyId, $request->post);
            Flash::success('时间胶囊已封存，将在约定的日期自动向家人开启。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/capsules');
    }

    public function revoke(Request $request, string $id, string $capsuleId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        try {
            TimeCapsuleService::revoke(Auth::user(), $familyId, (int) $capsuleId);
            Flash::success('已撤回尚未开启的时间胶囊。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/capsules');
    }
}
