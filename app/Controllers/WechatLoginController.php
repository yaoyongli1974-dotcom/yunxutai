<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Api\ApiException;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\WechatOfficialAccountService;
use App\Services\WechatQrLoginService;

/**
 * 微信扫码登录控制器：
 * - /login/wechat：PC 端二维码登录页（支持自建 QR 状态机 + 开放平台 OAuth2 扫码）
 * - /login/wechat/confirm/{token}：手机微信扫码后的确认页
 * - /login/wechat/oauth & /login/wechat/callback：开放平台网站应用 qrconnect
 */
final class WechatLoginController
{
    private const OAUTH_STATE_KEY = 'wx_web_oauth_state';

    public function show(Request $request): Response
    {
        $next = WechatQrLoginService::safeNext((string) ($request->query['next'] ?? '/dashboard'));
        $qrEnabled = WechatQrLoginService::isQrEnabled();
        $session = $qrEnabled ? WechatQrLoginService::createSession($request->ip(), $next) : null;

        return View::render('auth/wechat-login', [
            'title' => '微信扫码登录',
            'qr' => $session,
            'qrEnabled' => $qrEnabled,
            'next' => $next,
            'oauthConfigured' => $qrEnabled && WechatQrLoginService::isWebOAuthConfigured(),
            'oaOauthConfigured' => $qrEnabled && WechatOfficialAccountService::isOAuthConfigured(),
            'oaName' => (string) config('wechat.oa_name', '云叙台'),
            'demoAllowed' => $qrEnabled && WechatQrLoginService::isDemoAllowed(),
            'emailLoginEnabled' => (bool) config('auth.email_login_enabled', true),
            'phoneLoginEnabled' => (bool) config('auth.phone_login_enabled', true),
            'registerEnabled' => (bool) config('auth.allow_register', true) && (bool) config('auth.email_register_enabled', true),
        ]);
    }

    public function create(Request $request): Response
    {
        Csrf::verify($request);
        if (!WechatQrLoginService::isQrEnabled()) {
            return Response::json(['ok' => false, 'error' => '平台当前已关闭微信扫码登录'], 403);
        }
        $next = WechatQrLoginService::safeNext((string) $request->input('next', '/dashboard'));
        $session = WechatQrLoginService::createSession($request->ip(), $next);

        return Response::json([
            'ok' => true,
            'token' => $session['token'],
            'qr_svg' => $session['qr_svg'],
            'expires_in' => $session['expires_in'],
            'status_url' => url('/login/wechat/status/' . $session['token']),
            'consume_url' => url('/login/wechat/consume/' . $session['token']),
            'demo_url' => url('/login/wechat/demo-confirm/' . $session['token']),
            'confirm_url' => $session['confirm_url'],
        ]);
    }

    public function status(Request $request, string $token): Response
    {
        return Response::json(WechatQrLoginService::getStatus($token))
            ->withHeader('Cache-Control', 'no-store');
    }

    public function consume(Request $request, string $token): Response
    {
        Csrf::verify($request);
        $wantsJson = str_contains((string) ($request->header('Accept') ?? ''), 'application/json');
        if (!WechatQrLoginService::isQrEnabled()) {
            if ($wantsJson) {
                return Response::json(['ok' => false, 'error' => '平台当前已关闭微信扫码登录'], 403);
            }
            Flash::error('平台当前已关闭微信扫码登录。');
            return Response::redirect('/login');
        }
        try {
            $res = WechatQrLoginService::consume($token);
            Auth::login($res['user']);
            Flash::success('微信扫码登录成功，欢迎回来，' . (string) $res['user']['display_name'] . '。');
            if ($wantsJson) {
                return Response::json(['ok' => true, 'redirect' => url($res['next_path'])]);
            }
            return Response::redirect($res['next_path']);
        } catch (HttpException $e) {
            if ($wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
            }
            Flash::error($e->getMessage());
            return Response::redirect('/login/wechat');
        }
    }

    public function showConfirm(Request $request, string $token): Response
    {
        $row = WechatQrLoginService::findByToken($token);
        if ($row === null || strtotime((string) $row['expires_at']) < time()) {
            return View::render('auth/wechat-confirm', [
                'title' => '微信扫码确认',
                'token' => $token,
                'qrSession' => null,
                'user' => Auth::user(),
                'noindex' => true,
            ], 'layout', 410);
        }

        try {
            WechatQrLoginService::markScanned($token);
        } catch (HttpException) {
            // 已确认或取消时忽略状态推进
        }
        $fresh = WechatQrLoginService::findByToken($token);

        return View::render('auth/wechat-confirm', [
            'title' => '确认登录云叙台',
            'token' => $token,
            'qrSession' => $fresh,
            'user' => Auth::user(),
            'noindex' => true,
        ]);
    }

    public function doConfirm(Request $request, string $token): Response
    {
        Csrf::verify($request);
        $user = Auth::user();
        $action = (string) $request->input('action', 'confirm');
        $status = WechatQrLoginService::confirmByUser($token, $user, $action);

        Flash::success($status === 'confirmed' ? '已确认电脑端微信登录，请返回电脑查看。' : '已取消本次扫码登录请求。');
        return Response::redirect('/login/wechat/confirm/' . $token);
    }

    public function demoConfirm(Request $request, string $token): Response
    {
        Csrf::verify($request);
        if (!WechatQrLoginService::isQrEnabled()) {
            return Response::json(['ok' => false, 'error' => '平台当前已关闭微信扫码登录'], 403);
        }
        try {
            WechatQrLoginService::confirmDemoWechat($token);
            return Response::json(['ok' => true, 'status' => 'confirmed']);
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        } catch (ApiException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->status);
        }
    }

    public function oauthStart(Request $request): Response
    {
        if (!WechatQrLoginService::isQrEnabled()) {
            Flash::error('平台当前已关闭微信扫码登录。');
            return Response::redirect('/login');
        }
        if (!WechatQrLoginService::isWebOAuthConfigured()) {
            Flash::error('尚未配置微信开放平台网站应用参数（WX_WEB_APPID / WX_WEB_SECRET），请使用上方扫码确认或手机号登录。');
            return Response::redirect('/login/wechat');
        }
        Session::ensureStarted();
        $state = bin2hex(random_bytes(16));
        $_SESSION[self::OAUTH_STATE_KEY] = [
            'state' => $state,
            'next' => WechatQrLoginService::safeNext((string) ($request->query['next'] ?? '/dashboard')),
            'at' => time(),
        ];
        return Response::redirect(WechatQrLoginService::buildWebOAuthUrl($state));
    }

    public function oauthCallback(Request $request): Response
    {
        if (!WechatQrLoginService::isQrEnabled()) {
            Flash::error('平台当前已关闭微信扫码登录。');
            return Response::redirect('/login');
        }
        $code = trim((string) ($request->query['code'] ?? ''));
        $state = trim((string) ($request->query['state'] ?? ''));

        Session::ensureStarted();
        $saved = $_SESSION[self::OAUTH_STATE_KEY] ?? null;
        unset($_SESSION[self::OAUTH_STATE_KEY]);

        if (!is_array($saved)
            || empty($saved['state'])
            || $state === ''
            || !hash_equals((string) $saved['state'], $state)
            || time() - (int) ($saved['at'] ?? 0) > 600) {
            Flash::error('微信扫码状态校验失败或已超时，请重新扫码。');
            return Response::redirect('/login/wechat');
        }
        if ($code === '') {
            Flash::error('未获取到微信授权码，可能已取消扫码。');
            return Response::redirect('/login/wechat');
        }

        try {
            $oauth = WechatQrLoginService::exchangeWebCode($code);
            $user = WechatQrLoginService::resolveOrCreateWebUser($oauth['openid'], $oauth['unionid'], $oauth['nickname']);
            Auth::login($user);
            Flash::success('微信扫码登录成功，欢迎回来，' . (string) $user['display_name'] . '。');
            return Response::redirect(WechatQrLoginService::safeNext((string) ($saved['next'] ?? '/dashboard')));
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
            return Response::redirect('/login/wechat');
        }
    }
}
