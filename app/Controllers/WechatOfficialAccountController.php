<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\WechatOfficialAccountService;
use App\Services\WechatQrLoginService;

/**
 * 微信公众号对接控制器：
 * - GET/POST /wechat/oa/serve：微信公众平台服务器配置验签与消息事件处理
 * - GET /login/wechat/oa & /login/wechat/oa/callback：公众号 H5 网页授权登录
 */
final class WechatOfficialAccountController
{
    private const OA_OAUTH_STATE_KEY = 'wx_oa_oauth_state';

    public function serveGet(Request $request): Response
    {
        if (!WechatOfficialAccountService::isEnabled() || trim((string) config('wechat.oa_token', '')) === '') {
            return Response::text('official account not configured', 503);
        }
        $signature = (string) ($request->query['signature'] ?? '');
        $timestamp = (string) ($request->query['timestamp'] ?? '');
        $nonce = (string) ($request->query['nonce'] ?? '');
        $echostr = (string) ($request->query['echostr'] ?? '');

        if (!WechatOfficialAccountService::verifySignature($signature, $timestamp, $nonce)) {
            return Response::text('invalid signature', 403);
        }
        return Response::text($echostr, 200);
    }

    public function servePost(Request $request): Response
    {
        if (!WechatOfficialAccountService::isEnabled() || trim((string) config('wechat.oa_token', '')) === '') {
            return Response::text('official account not configured', 503);
        }
        $signature = (string) ($request->query['signature'] ?? '');
        $timestamp = (string) ($request->query['timestamp'] ?? '');
        $nonce = (string) ($request->query['nonce'] ?? '');

        if (!WechatOfficialAccountService::verifySignature($signature, $timestamp, $nonce)) {
            return Response::text('invalid signature', 403);
        }

        $rawXml = (string) file_get_contents('php://input');
        $reply = WechatOfficialAccountService::handleIncomingXml($rawXml);
        if ($reply === 'success') {
            return Response::text('success', 200);
        }
        return new Response($reply, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    public function oauthStart(Request $request): Response
    {
        if (!(bool) config('auth.wechat_login_enabled', true)) {
            Flash::error('平台当前已关闭微信登录。');
            return Response::redirect('/login');
        }
        if (!WechatOfficialAccountService::isOAuthConfigured()) {
            Flash::error('微信公众号网页授权尚未启用或未配置完整（请先在后台“小程序与公众号”启用并填写 AppID/Secret）。');
            return Response::redirect('/login/wechat');
        }

        Session::ensureStarted();
        $state = bin2hex(random_bytes(16));
        $_SESSION[self::OA_OAUTH_STATE_KEY] = [
            'state' => $state,
            'next' => WechatQrLoginService::safeNext((string) ($request->query['next'] ?? '/dashboard')),
            'at' => time(),
        ];
        return Response::redirect(WechatOfficialAccountService::buildOAuthUrl($state));
    }

    public function oauthCallback(Request $request): Response
    {
        if (!(bool) config('auth.wechat_login_enabled', true) || !WechatOfficialAccountService::isOAuthConfigured()) {
            Flash::error('微信公众号网页授权当前不可用。');
            return Response::redirect('/login');
        }

        $code = trim((string) ($request->query['code'] ?? ''));
        $state = trim((string) ($request->query['state'] ?? ''));

        Session::ensureStarted();
        $saved = $_SESSION[self::OA_OAUTH_STATE_KEY] ?? null;
        unset($_SESSION[self::OA_OAUTH_STATE_KEY]);

        if (!is_array($saved)
            || empty($saved['state'])
            || $state === ''
            || !hash_equals((string) $saved['state'], $state)
            || time() - (int) ($saved['at'] ?? 0) > 600) {
            Flash::error('公众号授权状态校验失败或已超时，请重试。');
            return Response::redirect('/login/wechat');
        }
        if ($code === '') {
            Flash::error('未获取到微信授权码，可能已取消授权。');
            return Response::redirect('/login/wechat');
        }

        try {
            $oauth = WechatOfficialAccountService::exchangeOAuthCode($code);
            $user = WechatOfficialAccountService::resolveOrCreateOaUser($oauth['openid'], $oauth['unionid'], $oauth['nickname']);
            Auth::login($user);
            Flash::success('微信公众号登录成功，欢迎回来，' . (string) $user['display_name'] . '。');
            return Response::redirect(WechatQrLoginService::safeNext((string) ($saved['next'] ?? '/dashboard')));
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
            return Response::redirect('/login/wechat');
        }
    }
}
