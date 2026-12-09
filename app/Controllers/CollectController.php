<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Captcha;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\RateLimitKeys;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\MemoryCollectionService;

/**
 * 亲友免注册记忆征集入口（/collect/{token}）。
 */
final class CollectController
{
    public function show(Request $request, string $token): Response
    {
        $link = MemoryCollectionService::findActiveLink($token);
        if ($link === null) {
            return View::render('collect/form', [
                'title' => '征集链接已失效',
                'link' => null,
                'token' => $token,
                'errors' => [],
                'old' => [],
                'captcha' => Captcha::question(),
                'noindex' => true,
            ], 'layout', 410)
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withHeader('Cache-Control', 'no-store');
        }

        return View::render('collect/form', [
            'title' => (string) $link['title'],
            'link' => $link,
            'questions' => MemoryCollectionService::questionsForLink($link),
            'token' => $token,
            'errors' => [],
            'old' => [],
            'captcha' => Captcha::question(),
            'noindex' => true,
        ])
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $token): Response
    {
        Csrf::verify($request);

        $link = MemoryCollectionService::findActiveLink($token);
        if ($link === null) {
            return View::render('collect/form', [
                'title' => '征集链接已失效',
                'link' => null,
                'token' => $token,
                'errors' => ['form' => '征集链接无效、已过期或已达到征集上限'],
                'old' => [],
                'captcha' => Captcha::question(),
                'noindex' => true,
            ], 'layout', 410)
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withHeader('Cache-Control', 'no-store');
        }

        $errors = [];
        if (!RateLimiter::hit(RateLimitKeys::make('collect_submit', $request->ip()), 8, 3600)) {
            $errors['form'] = '提交过于频繁，请稍后再试';
        } elseif (!RateLimiter::hit(RateLimitKeys::make('captcha', $request->ip()), 10, 300)) {
            $errors['captcha'] = '验证码尝试次数过多，请稍后再试';
        } elseif (!Captcha::verify($request->input('captcha'))) {
            $errors['captcha'] = '验证码不正确或已过期';
        }

        if ($errors === []) {
            try {
                MemoryCollectionService::submitByToken(
                    $token,
                    $request->post,
                    $request->file('photo'),
                    $request->ip(),
                    $request->file('audio')
                );
                Flash::success('感谢你的分享。回忆已提交给馆主审核，审核通过后将收录到纪念馆。');
                return Response::redirect('/collect/done')
                    ->withHeader('Referrer-Policy', 'no-referrer');
            } catch (HttpException $e) {
                $errors['form'] = $e->getMessage();
            }
        }

        return View::render('collect/form', [
            'title' => (string) $link['title'],
            'link' => $link,
            'questions' => MemoryCollectionService::questionsForLink($link),
            'token' => $token,
            'errors' => $errors,
            'old' => $request->post,
            'captcha' => Captcha::question(),
            'noindex' => true,
        ], 'layout', 422)
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function done(Request $request): Response
    {
        return View::render('collect/done', [
            'title' => '回忆已提交',
            'noindex' => true,
        ]);
    }
}
