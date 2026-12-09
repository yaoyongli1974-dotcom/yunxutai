<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Captcha;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\QrCode;
use App\Core\RateLimiter;
use App\Core\RateLimitKeys;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\Memorial;
use App\Services\GatheringService;

/**
 * 追思会管理（馆主/协作者）与线上同步签到（亲友）。
 */
final class GatheringController
{
    public function manageIndex(Request $request, string $id): Response
    {
        $memorial = $this->loadModerable((int) $id);
        return View::render('manage/gatherings', [
            'title' => '追思会 · ' . $memorial['title'],
            'memorial' => $memorial,
            'gatherings' => GatheringService::forMemorial((int) $memorial['id']),
            'noindex' => true,
        ]);
    }

    public function create(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $memorial = $this->loadModerable((int) $id);
        $created = GatheringService::create($memorial, (int) Auth::user()['id'], $request->post);
        $link = url('/gathering/' . $created['token']);
        Flash::success('追思会已创建，请复制签到链接发送给异地亲友（仅展示这一次）：' . $link);
        return Response::redirect('/manage/memorials/' . (int) $memorial['id'] . '/gatherings');
    }

    public function archive(Request $request, string $id, string $gatheringId): Response
    {
        Csrf::verify($request);
        $memorial = $this->loadModerable((int) $id);
        $articleId = GatheringService::archiveToArticle($memorial, (int) $gatheringId, (int) Auth::user()['id']);
        Flash::success('已结束追思会并生成《追思会纪念录》（文章 #' . $articleId . '）。');
        return Response::redirect('/manage/memorials/' . (int) $memorial['id'] . '/gatherings');
    }

    public function show(Request $request, string $token): Response
    {
        $gathering = GatheringService::findByToken($token);
        if ($gathering === null) {
            return View::render('gathering/show', [
                'title' => '追思会链接无效',
                'gathering' => null,
                'entries' => [],
                'token' => $token,
                'errors' => [],
                'old' => [],
                'captcha' => Captcha::question(),
                'noindex' => true,
            ], 'layout', 410)
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withHeader('Cache-Control', 'no-store');
        }

        return View::render('gathering/show', [
            'title' => (string) $gathering['title'],
            'gathering' => $gathering,
            'entries' => GatheringService::entries((int) $gathering['id']),
            'token' => $token,
            'errors' => [],
            'old' => [],
            'captcha' => Captcha::question(),
            'noindex' => true,
        ])
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function screen(Request $request, string $token): Response
    {
        $gathering = GatheringService::findByToken($token);
        if ($gathering === null) {
            throw new HttpException(410, '追思会链接无效或已结束');
        }
        $entries = GatheringService::entries((int) $gathering['id']);
        $photos = GatheringService::photosForGathering((int) $gathering['memorial_id']);
        $signUrl = rtrim((string) config('app.url', ''), '/') . url('/gathering/' . $token);

        return View::render('gathering/screen', [
            'title' => '追思大屏 · ' . (string) $gathering['title'],
            'bodyClass' => 'body--presentation',
            'gathering' => $gathering,
            'entries' => $entries,
            'photos' => $photos,
            'token' => $token,
            'qrSvg' => QrCode::svg($signUrl, 160),
            'feedUrl' => url('/gathering/' . $token . '/feed'),
            'noindex' => true,
        ])
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function feed(Request $request, string $token): Response
    {
        $gathering = GatheringService::findByToken($token);
        if ($gathering === null) {
            return Response::json(['error' => 'not_found'], 404);
        }
        $entries = GatheringService::entries((int) $gathering['id']);
        $photos = GatheringService::photosForGathering((int) $gathering['memorial_id']);
        $formattedEntries = array_map(static fn (array $e): array => [
            'id' => (int) $e['id'],
            'attendee_name' => (string) $e['attendee_name'],
            'relation' => (string) ($e['relation'] ?? ''),
            'tribute_label' => tribute_label((string) $e['tribute_type']),
            'eulogy' => (string) ($e['eulogy'] ?? ''),
            'created_at' => (string) $e['created_at'],
        ], $entries);
        $formattedPhotos = array_map(static fn (array $p): array => [
            'id' => (int) $p['id'],
            'url' => url('/media/' . (int) $p['id']),
            'caption' => (string) ($p['caption'] ?: $p['original_name']),
        ], $photos);

        return Response::json([
            'status' => (string) $gathering['status'],
            'entry_count' => count($formattedEntries),
            'entries' => $formattedEntries,
            'photos' => $formattedPhotos,
            'interval_sec' => max(3, (int) ($gathering['slideshow_interval_sec'] ?? 8)),
        ]);
    }

    public function signIn(Request $request, string $token): Response
    {
        Csrf::verify($request);
        $gathering = GatheringService::findByToken($token);
        if ($gathering === null) {
            throw new HttpException(410, '追思会链接无效或已结束');
        }

        $errors = [];
        if (!RateLimiter::hit(RateLimitKeys::make('gathering_signin', $request->ip()), 10, 3600)) {
            $errors['form'] = '签到过于频繁，请稍后再试';
        } elseif (!Captcha::verify($request->input('captcha'))) {
            $errors['captcha'] = '验证码不正确或已过期';
        }

        if ($errors === []) {
            try {
                $user = Auth::user();
                GatheringService::signIn($token, $request->post, $user !== null ? (int) $user['id'] : null, $request->ip());
                Flash::success('已完成线上追思签到，感谢您的送别与悼念。');
                return Response::redirect('/gathering/' . $token)->withHeader('Referrer-Policy', 'no-referrer');
            } catch (HttpException $e) {
                $errors['form'] = $e->getMessage();
            }
        }

        return View::render('gathering/show', [
            'title' => (string) $gathering['title'],
            'gathering' => $gathering,
            'entries' => GatheringService::entries((int) $gathering['id']),
            'token' => $token,
            'errors' => $errors,
            'old' => $request->post,
            'captcha' => Captcha::question(),
            'noindex' => true,
        ], 'layout', 422)
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @return array<string,mixed> */
    private function loadModerable(int $id): array
    {
        $memorial = Memorial::find($id);
        if ($memorial === null || !Policy::canView($memorial, Auth::user())) {
            throw new HttpException(404, '纪念馆不存在');
        }
        if (!Policy::canModerate($memorial, Auth::user())) {
            throw new HttpException(403, '仅馆主或协作者可管理追思会');
        }
        return $memorial;
    }
}
