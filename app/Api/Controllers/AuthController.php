<?php
declare(strict_types=1);

namespace App\Api\Controllers;

use App\Api\Api;
use App\Api\ApiException;
use App\Api\Input;
use App\Api\Presenter;
use App\Api\WechatLogin;
use App\Core\ApiAuth;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Services\PhoneAuthService;
use App\Services\WechatOfficialAccountService;
use App\Services\WechatQrLoginService;

final class AuthController extends BaseController
{
    /**
     * POST /api/v1/auth/token — 邮箱密码换 API token。
     * 凭证错误统一提示，不区分账号是否存在（Auth::attempt 内部已做过时序拉平）。
     */
    public function token(Request $request): Response
    {
        if (!RateLimiter::hit(\App\Core\RateLimitKeys::make('token', $request->ip()), 5, 300)) {
            throw ApiException::rateLimited('尝试次数过多，请 5 分钟后再试');
        }

        $email = mb_strtolower(Input::string($request, 'email'));
        $rawPassword = Input::get($request, 'password', '');
        // 密码不做 trim（首尾空格可能是密码的一部分）。
        $password = is_scalar($rawPassword) ? (string) $rawPassword : '';

        $fields = [];
        if ($email === '') {
            $fields['email'] = '邮箱不能为空';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $fields['email'] = '邮箱格式不正确';
        }
        if ($password === '') {
            $fields['password'] = '密码不能为空';
        }
        if ($fields !== []) {
            throw ApiException::validation('请填写完整的邮箱和密码', $fields);
        }

        $user = Auth::attempt($email, $password);
        if ($user === null) {
            throw ApiException::unauthorized('邮箱或密码不正确');
        }
        $isAdmin = ($user['role'] ?? '') === 'admin';
        if (!$isAdmin && !(bool) config('auth.email_login_enabled', true)) {
            throw ApiException::forbidden('平台当前已关闭邮箱密码登录，请改用其他方式');
        }
        if (
            !$isAdmin
            && (bool) config('auth.require_email_verify', false)
            && empty($user['email_verified_at'])
            && !str_ends_with((string) ($user['email'] ?? ''), '@wx.local')
            && !str_ends_with((string) ($user['email'] ?? ''), '@phone.local')
        ) {
            throw ApiException::forbidden('你的邮箱尚未验证，请先完成邮箱验证后再登录');
        }

        if (!class_exists(ApiAuth::class)) {
            throw new ApiException('service_unavailable', 'API 认证服务尚未就绪', 503);
        }

        $token = ApiAuth::createToken($user, 'miniapp');
        RateLimiter::clear(\App\Core\RateLimitKeys::make('token', $request->ip()));
        Audit::log('auth.api_token_create', 'user', (int) $user['id'], [
            'purpose' => 'miniapp',
        ], (int) $user['id']);

        return Api::ok([
            'token' => (string) $token['token'],
            'expires_at' => (string) $token['expires_at'],
            'user' => Presenter::user($user),
        ]);
    }

    /**
     * POST /api/v1/auth/wechat — 小程序静默登录。
     * 逻辑全部封装在 App\Api\WechatLogin（openid→wx_identities 落库与建号）。
     */
    public function wechat(Request $request): Response
    {
        if (!\App\Core\RateLimiter::hit(\App\Core\RateLimitKeys::make('wechat_login', $request->ip()), 10, 300)) {
            throw ApiException::rateLimited('微信登录尝试过于频繁，请稍后再试');
        }
        $code = Input::string($request, 'code');
        if ($code === '') {
            throw ApiException::validation('缺少 code', ['code' => 'code 不能为空']);
        }

        return Api::ok(WechatLogin::authenticate($code));
    }

    /** GET /api/v1/wechat/config — 获取小程序与公众号非敏感公开配置 */
    public function wechatConfig(Request $request): Response
    {
        return Api::ok(WechatOfficialAccountService::publicConfig());
    }

    /** POST /api/v1/auth/wechat/qr/scan — 小程序扫码后标记已扫描 */
    public function wechatQrScan(Request $request): Response
    {
        $this->user();
        if (!WechatQrLoginService::isQrEnabled()) {
            throw ApiException::forbidden('平台当前已关闭微信扫码登录');
        }
        $token = Input::string($request, 'token');
        if ($token === '') {
            throw ApiException::validation('缺少扫码令牌', ['token' => 'token 不能为空']);
        }
        try {
            WechatQrLoginService::markScanned($token);
            return Api::ok(['ok' => true, 'status' => 'scanned']);
        } catch (\App\Core\HttpException $e) {
            throw new ApiException('qr_invalid', $e->getMessage(), $e->getStatusCode());
        }
    }

    /** POST /api/v1/auth/wechat/qr/confirm — 小程序确认或取消 PC 端扫码登录 */
    public function wechatQrConfirm(Request $request): Response
    {
        $user = $this->user();
        if (!WechatQrLoginService::isQrEnabled()) {
            throw ApiException::forbidden('平台当前已关闭微信扫码登录');
        }
        $token = Input::string($request, 'token');
        $action = Input::string($request, 'action', 'confirm');
        if ($token === '') {
            throw ApiException::validation('缺少扫码令牌', ['token' => 'token 不能为空']);
        }
        try {
            $status = WechatQrLoginService::confirmByUser($token, $user, $action);
            return Api::ok(['ok' => true, 'status' => $status]);
        } catch (\App\Core\HttpException $e) {
            throw match ($e->getStatusCode()) {
                403 => ApiException::forbidden($e->getMessage()),
                422 => ApiException::validation($e->getMessage()),
                default => new ApiException('qr_confirm_failed', $e->getMessage(), $e->getStatusCode()),
            };
        }
    }

    /** POST /api/v1/auth/phone/send — 发送手机短信验证码 */
    public function phoneSend(Request $request): Response
    {
        $phone = Input::string($request, 'phone');
        try {
            $res = PhoneAuthService::sendCode($phone, 'login', $request->ip());
            return Api::ok($res);
        } catch (\App\Core\HttpException $e) {
            throw match ($e->getStatusCode()) {
                403 => ApiException::forbidden($e->getMessage()),
                429 => ApiException::rateLimited($e->getMessage()),
                422 => ApiException::validation($e->getMessage(), ['phone' => $e->getMessage()]),
                503 => new ApiException('service_unavailable', $e->getMessage(), 503),
                default => new ApiException('request_failed', $e->getMessage(), $e->getStatusCode()),
            };
        }
    }

    /** POST /api/v1/auth/phone/login — 手机号验证码换 API Token */
    public function phoneLogin(Request $request): Response
    {
        $phone = Input::string($request, 'phone');
        $code = Input::string($request, 'code');
        try {
            $user = PhoneAuthService::verifyAndLogin($phone, $code, $request->ip());
            $token = ApiAuth::createToken($user, 'miniapp-phone');
            return Api::ok([
                'token' => (string) $token['token'],
                'expires_at' => (string) $token['expires_at'],
                'user' => Presenter::user($user),
            ]);
        } catch (\App\Core\HttpException $e) {
            throw match ($e->getStatusCode()) {
                429 => ApiException::rateLimited($e->getMessage()),
                403 => ApiException::forbidden($e->getMessage()),
                422 => ApiException::validation($e->getMessage()),
                default => new ApiException('request_failed', $e->getMessage(), $e->getStatusCode()),
            };
        }
    }

    /**
     * POST /api/v1/auth/logout
     */
    public function logout(Request $request): Response
    {
        if (!class_exists(ApiAuth::class)) {
            throw new ApiException('service_unavailable', 'API 认证服务尚未就绪', 503);
        }
        ApiAuth::revoke();
        return Api::ok(['ok' => true]);
    }

    /**
     * GET /api/v1/me
     */
    public function me(Request $request): Response
    {
        $user = $this->user();
        $rows = Db::fetchAll(
            "SELECT mm.memorial_id, mm.role, m.slug, m.title
             FROM memorial_members mm
             JOIN memorials m ON m.id = mm.memorial_id
             WHERE mm.user_id = ? AND mm.status = 'active'
             ORDER BY m.updated_at DESC",
            [(int) $user['id']]
        );

        return Api::ok([
            'user' => Presenter::user($user),
            'memberships' => array_map(
                static fn (array $row): array => Presenter::membership($row),
                $rows
            ),
        ]);
    }
}
