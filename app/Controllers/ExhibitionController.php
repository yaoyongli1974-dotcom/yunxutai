<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\QrCode;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Theme;
use App\Core\View;
use App\Services\ExhibitionService;
use App\Services\FamilyService;

final class ExhibitionController
{
    public function index(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require('family.view', ['family_id' => $familyId, 'family' => $family], Auth::user());
        return View::render('exhibition/index', [
            'title' => '数字展馆 · 云叙台',
            'noindex' => true,
            'family' => $family,
            'exhibitions' => ExhibitionService::listForFamily(Auth::user(), $familyId),
            'canEdit' => Policy::can('exhibition.edit', ['family_id' => $familyId, 'family' => $family], Auth::user()),
        ]);
    }

    public function store(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require('exhibition.edit', ['family_id' => $familyId, 'family' => $family], Auth::user());
        $exhibitionId = ExhibitionService::create(Auth::user(), $familyId, [
            'title' => (string) $request->input('title', ''),
            'description' => (string) $request->input('description', ''),
            'theme' => (string) $request->input('theme', ''),
            'privacy' => (string) $request->input('privacy', 'family'),
        ]);
        Flash::success('展馆草稿已创建。');
        return Response::redirect(url('/exhibitions/' . $exhibitionId));
    }

    public function show(Request $request, string $id): Response
    {
        $exhibition = ExhibitionService::visible(Auth::user(), (int) $id);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        $family = FamilyService::find((int) $exhibition['family_id']);
        return View::render('exhibition/show', [
            'title' => (string) $exhibition['title'] . ' · 云叙台',
            'bodyClass' => Theme::bodyClass($exhibition['theme'] ?? null),
            'noindex' => true,
            'family' => $family,
            'exhibition' => $exhibition,
            'items' => ExhibitionService::items((int) $exhibition['id']),
            'chapters' => ExhibitionService::chapters($exhibition),
            'canEdit' => Policy::can('exhibition.edit', ['family_id' => (int) $exhibition['family_id'], 'family' => $family], Auth::user()),
            'canPublish' => Policy::can('exhibition.publish', ['family_id' => (int) $exhibition['family_id'], 'family' => $family], Auth::user()),
            'archives' => \App\Services\ArchiveService::listForFamily(Auth::user(), (int) $exhibition['family_id']),
        ]);
    }

    public function update(Request $request, string $id): Response
    {
        Csrf::verify($request);
        try {
            ExhibitionService::update(Auth::user(), (int) $id, [
                'title' => (string) $request->input('title', ''),
                'description' => (string) $request->input('description', ''),
                'privacy' => (string) $request->input('privacy', 'family'),
                'cover_archive_id' => (int) $request->input('cover_archive_id', 0),
            ]);
            Flash::success('展览信息已保存。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/exhibitions/' . (int) $id));
    }

    public function updateItem(Request $request, string $id, string $itemId): Response
    {
        Csrf::verify($request);
        try {
            ExhibitionService::updateItem(Auth::user(), (int) $itemId, [
                'caption' => (string) $request->input('caption', ''),
                'section' => (string) $request->input('section', 'default'),
                'sort_order' => (int) $request->input('sort_order', 0),
            ]);
            Flash::success('展品说明与排序已保存。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/exhibitions/' . (int) $id));
    }

    public function removeItem(Request $request, string $id, string $itemId): Response
    {
        Csrf::verify($request);
        try {
            ExhibitionService::removeItem(Auth::user(), (int) $itemId);
            Flash::success('展品已从展览中移除（原始资料未删除）。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/exhibitions/' . (int) $id));
    }

    public function addItem(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $exhibition = ExhibitionService::find((int) $id);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        $familyId = (int) $exhibition['family_id'];
        $family = FamilyService::find($familyId);
        Policy::require('exhibition.edit', ['family_id' => $familyId, 'family' => $family], Auth::user());
        ExhibitionService::addItem(Auth::user(), (int) $id, (string) $request->input('item_type', ''),
            (int) $request->input('item_id', 0), ['section' => (string) $request->input('section', 'default')]);
        Flash::success('内容已加入展馆。');
        return Response::redirect(url('/exhibitions/' . $id));
    }

    public function publish(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $exhibition = ExhibitionService::find((int) $id);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        $family = FamilyService::find((int) $exhibition['family_id']);
        Policy::require('exhibition.publish', ['family_id' => (int) $exhibition['family_id'], 'family' => $family], Auth::user());
        try {
            ExhibitionService::publish(Auth::user(), (int) $id);
            Flash::success('展馆已发布。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/exhibitions/' . $id));
    }

    public function offline(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $exhibition = ExhibitionService::find((int) $id);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        $family = FamilyService::find((int) $exhibition['family_id']);
        Policy::require('exhibition.publish', ['family_id' => (int) $exhibition['family_id'], 'family' => $family], Auth::user());
        ExhibitionService::offline(Auth::user(), (int) $id);
        Flash::success('展馆已下线。');
        return Response::redirect(url('/exhibitions/' . $id));
    }

    public function addChapter(Request $request, string $id): Response
    {
        Csrf::verify($request);
        try {
            ExhibitionService::addChapter(Auth::user(), (int) $id, $request->post);
            Flash::success('策展章节已添加。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/exhibitions/' . (int) $id));
    }

    public function createShare(Request $request, string $id): Response
    {
        Csrf::verify($request);
        try {
            $share = ExhibitionService::createShareLink(Auth::user(), (int) $id, (string) $request->input('passcode', ''));
            $link = rtrim((string) config('app.url', ''), '/') . url('/exhibitions/share/' . $share['token']);
            Flash::success('展馆分享链接已生成（仅完整展示这一次）：' . $link . ($share['has_passcode'] ? '（已启用访问口令保护）' : ''));
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/exhibitions/' . (int) $id));
    }

    public function revokeShare(Request $request, string $id): Response
    {
        Csrf::verify($request);
        try {
            ExhibitionService::revokeShareLink(Auth::user(), (int) $id);
            Flash::success('已撤销展馆分享链接。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/exhibitions/' . (int) $id));
    }

    /** 通过分享链接（含可选口令校验）沉浸式观展。 */
    public function viewShared(Request $request, string $token): Response
    {
        $exhibition = ExhibitionService::findByShareToken($token);
        if ($exhibition === null) {
            throw new HttpException(404, '分享展馆不存在或已失效');
        }
        $needsPass = !empty($exhibition['access_passcode_hash']);
        $sessionKey = 'exh_unlock_' . (int) $exhibition['id'];
        $unlocked = !$needsPass;
        if ($needsPass && Session::hasCookie()) {
            Session::ensureStarted();
            $unlocked = !empty($_SESSION[$sessionKey]);
        }

        return View::render('exhibition/shared', [
            'title' => (string) $exhibition['title'] . ' · 云叙台数字展馆',
            'bodyClass' => Theme::bodyClass($exhibition['theme'] ?? null),
            'exhibition' => $exhibition,
            'token' => $token,
            'unlocked' => $unlocked,
            'needsPass' => $needsPass,
            'chapters' => $unlocked ? ExhibitionService::chapters($exhibition) : [],
            'items' => $unlocked ? ExhibitionService::items((int) $exhibition['id']) : [],
            'noindex' => true,
        ])->withHeader('Referrer-Policy', 'no-referrer');
    }

    public function unlockShared(Request $request, string $token): Response
    {
        Csrf::verify($request);
        $exhibition = ExhibitionService::findByShareToken($token);
        if ($exhibition === null) {
            throw new HttpException(404, '分享展馆不存在或已失效');
        }
        $pass = (string) $request->input('passcode', '');
        if (!ExhibitionService::verifyPasscode($exhibition, $pass)) {
            Flash::error('观展口令不正确，请向家族成员确认后重试。');
            return Response::redirect('/exhibitions/share/' . $token);
        }
        Session::ensureStarted();
        $_SESSION['exh_unlock_' . (int) $exhibition['id']] = true;
        return Response::redirect('/exhibitions/share/' . $token);
    }

    public function updateTheme(Request $request, string $id): Response
    {
        Csrf::verify($request);
        ExhibitionService::updateTheme(
            Auth::user(),
            (int) $id,
            (string) $request->input('theme', 'ink'),
            $request->bool('bgm_enabled')
        );
        Flash::success('展馆视觉主题与背景轻音乐设置已保存。');
        return Response::redirect(url('/exhibitions/' . (int) $id));
    }

    /** 展馆原生 SVG 二维码展签。 */
    public function shareQr(Request $request, string $token): Response
    {
        $exhibition = ExhibitionService::findByShareToken($token);
        if ($exhibition === null) {
            throw new HttpException(404, '分享展馆不存在');
        }
        $shareUrl = rtrim((string) config('app.url', ''), '/') . url('/exhibitions/share/' . $token);
        $svg = QrCode::svg($shareUrl, 220);
        return new Response($svg, 200, [
            'Content-Type' => 'image/svg+xml; charset=utf-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
