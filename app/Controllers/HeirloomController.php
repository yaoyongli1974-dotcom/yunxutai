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
use App\Services\ArchiveService;
use App\Services\FamilyService;
use App\Services\HeirloomService;

final class HeirloomController
{
    public function index(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $user = Auth::user();
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }
        return View::render('family/heirlooms', [
            'title' => (string) $family['name'] . ' · 传家宝器物馆',
            'family' => $family,
            'heirlooms' => HeirloomService::listForFamily($user, $familyId),
            'archives' => ArchiveService::listForFamily($user, $familyId),
            'canUpload' => Policy::can('archive.upload', ['family_id' => $familyId, 'family' => $family], $user),
            'canEdit' => Policy::can('archive.edit', ['family_id' => $familyId, 'family' => $family], $user),
            'noindex' => true,
        ]);
    }

    public function store(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        try {
            HeirloomService::create(Auth::user(), $familyId, $request->post);
            Flash::success('老物件已收入家族器物馆。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/heirlooms');
    }

    public function archive(Request $request, string $id, string $heirloomId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        try {
            HeirloomService::archive(Auth::user(), $familyId, (int) $heirloomId);
            Flash::success('已归档该器物记录。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/heirlooms');
    }
}
