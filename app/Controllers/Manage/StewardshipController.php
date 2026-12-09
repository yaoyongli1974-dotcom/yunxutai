<?php
declare(strict_types=1);

namespace App\Controllers\Manage;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\RateLimiter;
use App\Core\RateLimitKeys;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\Memorial;
use App\Services\OfflineExportService;
use App\Services\StewardshipService;

/**
 * 纪念馆长期托付（接任保管人、馆主移交）与全量离线包自助导出控制器。
 */
final class StewardshipController
{
    public function saveSteward(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $memorial = $this->loadManageable((int) $id);
        try {
            StewardshipService::saveSteward($memorial, (int) Auth::user()['id'], $request->post);
            Flash::success('接任保管人托付信息已保存。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/manage/memorials/' . (int) $memorial['id'] . '/members');
    }

    public function initiateTransfer(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $memorial = $this->loadManageable((int) $id);
        $toUserId = (int) $request->input('to_user_id', '0');

        try {
            $issued = StewardshipService::initiateTransfer($memorial, (int) Auth::user()['id'], $toUserId);
            $link = url('/stewardship/transfer/' . $issued['token']);
            Flash::success(sprintf('已向 %s 发起馆主移交（7 天有效），确认链接：%s', $issued['to_name'], $link));
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/manage/memorials/' . (int) $memorial['id'] . '/members');
    }

    public function cancelTransfer(Request $request, string $id, string $transferId): Response
    {
        Csrf::verify($request);
        $memorial = $this->loadManageable((int) $id);
        StewardshipService::cancelTransfer((int) $memorial['id'], (int) $transferId, (int) Auth::user()['id']);
        Flash::info('馆主移交请求已撤销。');
        return Response::redirect('/manage/memorials/' . (int) $memorial['id'] . '/members');
    }

    public function showTransfer(Request $request, string $token): Response
    {
        $transfer = StewardshipService::findValidTransfer($token);
        $user = Auth::user();
        $isTarget = $transfer !== null && $user !== null && (int) $transfer['to_user_id'] === (int) $user['id'];

        return View::render('manage/transfer-accept', [
            'title' => '确认接任纪念馆馆主',
            'transfer' => $transfer,
            'isTarget' => $isTarget,
            'token' => $token,
            'noindex' => true,
        ], 'layout', $transfer === null ? 410 : 200)
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function acceptTransfer(Request $request, string $token): Response
    {
        Csrf::verify($request);
        $result = StewardshipService::acceptTransfer($token, Auth::user());
        Flash::success('您已接任「' . $result['memorial_title'] . '」馆主。');
        return Response::redirect('/manage/memorials/' . $result['memorial_id'])
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    public function exportMemorial(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $memorial = $this->loadManageable((int) $id);
        $user = Auth::user();
        if (!RateLimiter::hit(RateLimitKeys::make('offline_export', (string) $user['id']), 10, 3600)) {
            throw new HttpException(429, '离线包导出过于频繁，请稍后再试');
        }
        $pkg = OfflineExportService::exportMemorialZip($memorial, $user);
        return Response::file($pkg['path'], 'application/zip', 200, [
            'Content-Disposition' => 'attachment; filename="' . $pkg['file_name'] . '"',
            'X-Export-Sha256' => $pkg['sha256'],
        ]);
    }

    public function exportFamily(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $user = Auth::user();
        if (!RateLimiter::hit(RateLimitKeys::make('offline_export', (string) $user['id']), 10, 3600)) {
            throw new HttpException(429, '离线包导出过于频繁，请稍后再试');
        }
        $pkg = OfflineExportService::exportFamilyZip((int) $id, $user);
        return Response::file($pkg['path'], 'application/zip', 200, [
            'Content-Disposition' => 'attachment; filename="' . $pkg['file_name'] . '"',
            'X-Export-Sha256' => $pkg['sha256'],
        ]);
    }

    /** @return array<string,mixed> */
    private function loadManageable(int $id): array
    {
        $memorial = Memorial::find($id);
        if ($memorial === null) {
            throw new HttpException(404, '纪念馆不存在');
        }
        if (!Policy::canManage($memorial, Auth::user())) {
            throw new HttpException(403, '仅馆主可执行该操作');
        }
        return $memorial;
    }
}
