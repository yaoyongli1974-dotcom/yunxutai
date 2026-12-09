<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Captcha;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Notify;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Totp;
use App\Core\Validator;
use App\Core\View;
use App\Models\User;
use App\Services\EmailVerificationService;
use App\Services\PasswordResetService;
use App\Services\PhoneAuthService;

final class AuthController
{
    private const PENDING_2FA_KEY = 'pending_2fa';
    private const PENDING_2FA_TTL = 600;

    public function showRegister(Request $request): Response
    {
        return $this->renderRegister([], []);
    }

    public function register(Request $request): Response
    {
        Csrf::verify($request);
        $flags = $this->authFlags();
        if (!$flags['emailRegisterEnabled']) {
            return $this->renderRegister(
                ['form' => '平台当前已暂停开放邮箱注册，请联系管理员或改用其他登录方式。'],
                [],
                403
            );
        }

        if (!RateLimiter::hit(\App\Core\RateLimitKeys::make('register', $request->ip()), 5, 3600)) {
            return $this->renderRegister(
                ['form' => '操作过于频繁，请稍后再试'],
                $request->post,
                429
            );
        }

        $data = [
            'display_name' => trim((string) $request->input('display_name', '')),
            'email' => mb_strtolower(trim((string) $request->input('email', ''))),
            'password' => (string) $request->raw('password', ''),
        ];
        $confirm = (string) $request->raw('password_confirmation', '');
        $minLen = (int) $flags['passwordMin'];

        $validator = Validator::make($data, [
            'display_name' => 'required|min:2|max:40',
            'email' => 'required|email|max:190',
            'password' => 'required|min:' . $minLen . '|max:72',
        ], [
            'display_name' => '称呼',
            'email' => '邮箱',
            'password' => '密码',
        ]);

        $errors = $validator->errors();

        if ($data['password'] !== $confirm) {
            $errors['password_confirmation'] = '两次输入的密码不一致';
        }
        if (($problem = Validator::passwordProblem($data['password'])) !== null) {
            $errors['password'] = $problem;
        }
        if (User::findByEmail($data['email'])) {
            $errors['email'] = '该邮箱已注册，请直接登录';
        }
        if (!$request->bool('terms')) {
            $errors['terms'] = '请阅读并同意服务条款与隐私说明';
        }
        if (!\App\Core\RateLimiter::hit(\App\Core\RateLimitKeys::make('captcha', $request->ip()), 10, 300)) {
            $errors['captcha'] = '验证码尝试次数过多，请稍后再试';
        } elseif (!Captcha::verify($request->input('captcha'))) {
            $errors['captcha'] = '验证码不正确或已过期';
        }

        if ($errors !== []) {
            return $this->renderRegister(
                $errors,
                ['display_name' => $data['display_name'], 'email' => $data['email']],
                422
            );
        }

        $userId = User::create($data['email'], $data['password'], $data['display_name']);
        $user = User::find($userId);
        if ($user !== null) {
            try {
                EmailVerificationService::issue($user);
            } catch (\Throwable) {
                // 邮件配置缺失不阻塞注册
            }
        }
        if ($flags['requireEmailVerify']) {
            Flash::info('账号已创建。平台要求验证邮箱后才能登录，验证邮件已发送到你的邮箱，请先完成验证。');
            return Response::redirect('/login');
        }
        Auth::login($user);

        Flash::success('账号已创建。你可以先为亲人建立一座纪念馆，验证邮件已发送到你的邮箱。');
        return Response::redirect('/dashboard');
    }

    public function showLogin(Request $request): Response
    {
        return View::render('auth/login', [
            'title' => '登录',
            'errors' => [],
            'old' => [],
            'next' => $this->safeNext((string) ($request->query['next'] ?? '')),
            'authFlags' => $this->authFlags(),
        ]);
    }

    public function login(Request $request): Response
    {
        Csrf::verify($request);
        $flags = $this->authFlags();

        $email = mb_strtolower(trim((string) $request->input('email', '')));
        $password = (string) $request->raw('password', '');
        $next = $this->safeNext((string) $request->input('next', ''));

        if (RateLimiter::blocked(\App\Core\RateLimitKeys::make('login_ip', $request->ip()), 30)) {
            return View::render('auth/login', [
                'title' => '登录',
                'errors' => ['form' => '尝试次数过多，请稍后再试'],
                'old' => ['email' => $email],
                'next' => $next,
                'authFlags' => $flags,
            ], 'layout', 429);
        }
        // 每次凭证尝试都计入 IP 维度，防止轮换账号绕过账号维度的尝试次数上限。
        RateLimiter::hit(\App\Core\RateLimitKeys::make('login_ip', $request->ip()), 30, 3600);
        if (!RateLimiter::hit(\App\Core\RateLimitKeys::make('login', $email, $request->ip()), (int) config('security.login_max_attempts'), (int) config('security.login_window'))) {
            return View::render('auth/login', [
                'title' => '登录',
                'errors' => ['form' => '尝试次数过多，请 15 分钟后再试'],
                'old' => ['email' => $email],
                'next' => $next,
                'authFlags' => $flags,
            ], 'layout', 429);
        }

        $validator = Validator::make(
            ['email' => $email, 'password' => $password],
            ['email' => 'required|email', 'password' => 'required'],
            ['email' => '邮箱', 'password' => '密码']
        );

        $errors = $validator->errors();
        $status = 422;
        if ($errors === []) {
            $user = Auth::attempt($email, $password);
            if ($user === null) {
                $errors['form'] = '邮箱或密码不正确';
            } else {
                $isAdmin = ($user['role'] ?? '') === 'admin';
                if (!$isAdmin && !$flags['emailLoginEnabled']) {
                    $errors['form'] = '平台当前已关闭邮箱密码登录，请改用其他登录方式';
                    $status = 403;
                } elseif (
                    !$isAdmin
                    && $flags['requireEmailVerify']
                    && empty($user['email_verified_at'])
                    && !str_ends_with((string) ($user['email'] ?? ''), '@wx.local')
                    && !str_ends_with((string) ($user['email'] ?? ''), '@phone.local')
                ) {
                    $errors['form'] = '你的邮箱尚未验证，请先查收验证邮件并完成验证后再登录';
                    $status = 403;
                } else {
                    RateLimiter::clear(\App\Core\RateLimitKeys::make('login', $email, $request->ip()));
                    // 成功登录视为可信凭证，重置 IP 维度计数；失败尝试仍持续累计，防止跨账号暴力尝试。
                    RateLimiter::clear(\App\Core\RateLimitKeys::make('login_ip', $request->ip()));
                    if ((int) ($user['totp_enabled'] ?? 0) === 1) {
                        // 密码通过但二次验证未完成：此时不建立登录态，只保存短时待验证上下文。
                        session_regenerate_id(true);
                        $_SESSION = [];
                        $_SESSION['csrf'] = bin2hex(random_bytes(32));
                        $_SESSION[self::PENDING_2FA_KEY] = [
                            'uid' => (int) $user['id'],
                            'next' => $next,
                            'at' => time(),
                            // 待验证上下文绑定当前 UA/IP，复制会话到其它环境不能完成二次验证。
                            'ua_hash' => hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
                            'ip' => $request->ip(),
                        ];
                        return Response::redirect('/2fa');
                    }
                    Auth::login($user);
                    Flash::success('欢迎回来，' . $user['display_name'] . '。');
                    return Response::redirect($next);
                }
            }
        }

        return View::render('auth/login', [
            'title' => '登录',
            'errors' => $errors,
            'old' => ['email' => $email],
            'next' => $next,
            'authFlags' => $flags,
        ], 'layout', $status);
    }

    public function showTwofactor(Request $request): Response
    {
        $pending = $this->pendingTwofactor();
        if ($pending === null) {
            return Response::redirect('/login');
        }

        $user = User::find((int) $pending['uid']);
        if ($user === null || $user['status'] !== 'active' || (int) $user['totp_enabled'] !== 1 || (string) ($user['totp_secret'] ?? '') === '') {
            $this->clearPending();
            Flash::error('二次验证状态已变更，请重新登录。');
            return Response::redirect('/login');
        }

        return View::render('auth/twofactor', [
            'title' => '二次验证',
            'errors' => [],
        ]);
    }

    public function loginTwofactorVerify(Request $request): Response
    {
        Csrf::verify($request);

        $pending = $this->pendingTwofactor();
        if ($pending === null) {
            return Response::redirect('/login');
        }

        $user = User::find((int) $pending['uid']);
        if ($user === null || $user['status'] !== 'active' || (int) $user['totp_enabled'] !== 1 || (string) ($user['totp_secret'] ?? '') === '') {
            $this->clearPending();
            Flash::error('二次验证状态已变更，请重新登录。');
            return Response::redirect('/login');
        }

        if (($pending['ua_hash'] ?? null) !== hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))
            || ($pending['ip'] ?? null) !== $request->ip()) {
            $this->clearPending();
            Flash::error('二次验证状态已变更，请重新登录。');
            return Response::redirect('/login');
        }

        $key = \App\Core\RateLimitKeys::make('2fa', (string) $user['id'], $request->ip());
        if (!RateLimiter::hit($key, (int) config('security.login_max_attempts'), (int) config('security.login_window'))) {
            return View::render('auth/twofactor', [
                'title' => '二次验证',
                'errors' => ['form' => '尝试次数过多，请 15 分钟后再试'],
            ], 'layout', 429);
        }

        $code = (string) $request->raw('code', '');
        $errors = [];
        if (!preg_match('/^\d{6}$/', $code)) {
            $errors['code'] = '请输入 6 位动态验证码';
        } elseif (!Totp::verifyCode((string) $user['totp_secret'], $code)) {
            $errors['code'] = '验证码不正确，请确认身份验证器时间准确';
        }

        if ($errors !== []) {
            return View::render('auth/twofactor', [
                'title' => '二次验证',
                'errors' => $errors,
            ], 'layout', 422);
        }

        RateLimiter::clear($key);
        $next = (string) ($pending['next'] ?? '/dashboard');
        $this->clearPending();
        Auth::login($user);
        Flash::success('欢迎回来，' . $user['display_name'] . '。');
        return Response::redirect($next);
    }

    public function logout(Request $request): Response
    {
        Csrf::verify($request);
        Auth::logout();
        Flash::info('已安全退出。');
        return Response::redirect('/');
    }

    public function showForgot(Request $request): Response
    {
        $flags = $this->authFlags();
        return View::render('auth/forgot', [
            'title' => '找回密码',
            'errors' => [],
            'old' => [],
            'captcha' => Captcha::question(),
            'noindex' => true,
            'resetEnabled' => $flags['passwordResetEnabled'],
            'authFlags' => $flags,
        ]);
    }

    public function sendReset(Request $request): Response
    {
        Csrf::verify($request);
        $flags = $this->authFlags();
        if (!$flags['passwordResetEnabled']) {
            return View::render('auth/forgot', [
                'title' => '找回密码',
                'errors' => ['form' => '平台当前已关闭自助找回密码功能，请联系管理员。'],
                'old' => [],
                'captcha' => Captcha::question(),
                'noindex' => true,
                'resetEnabled' => false,
                'authFlags' => $flags,
            ], 'layout', 403);
        }

        $email = mb_strtolower(trim((string) $request->input('email', '')));
        $errors = [];

        if (!RateLimiter::hit(\App\Core\RateLimitKeys::make('password_reset_ip', $request->ip()), 5, 3600)) {
            return View::render('auth/forgot', [
                'title' => '找回密码',
                'errors' => ['form' => '请求过于频繁，请稍后再试'],
                'old' => ['email' => $email],
                'captcha' => Captcha::question(),
                'noindex' => true,
                'resetEnabled' => true,
                'authFlags' => $flags,
            ], 'layout', 429);
        }

        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = '请填写有效的邮箱地址';
        }
        if (!RateLimiter::hit(\App\Core\RateLimitKeys::make('captcha', $request->ip()), 10, 300)) {
            $errors['captcha'] = '验证码尝试次数过多，请稍后再试';
        } elseif (!Captcha::verify($request->input('captcha'))) {
            $errors['captcha'] = '验证码不正确或已过期';
        }

        if ($errors !== []) {
            return View::render('auth/forgot', [
                'title' => '找回密码',
                'errors' => $errors,
                'old' => ['email' => $email],
                'captcha' => Captcha::question(),
                'noindex' => true,
                'resetEnabled' => true,
                'authFlags' => $flags,
            ], 'layout', 422);
        }

        $user = User::findByEmail($email);
        if ($user !== null && (string) ($user['status'] ?? '') === 'active') {
            $emailKey = \App\Core\RateLimitKeys::make('password_reset_email', $email);
            if (RateLimiter::hit($emailKey, 3, 3600)) {
                $issued = PasswordResetService::issue($user, $request->ip());
                $resetUrl = url('/reset-password/' . $issued['token']);
                $body = "你好，" . (string) $user['display_name'] . "：\n\n"
                    . "我们收到了你的云叙台账号密码重置请求。请在 30 分钟内打开以下链接设置新密码：\n"
                    . $resetUrl . "\n\n"
                    . "该链接仅可使用一次；若并非本人操作，请忽略本邮件，你的原密码不会被修改。\n";
                Notify::send($email, '云叙台 · 密码重置链接', $body);
            }
        }

        // 防邮箱枚举：无论账号是否存在均返回一致提示。
        Flash::success('如果该邮箱已注册且状态正常，我们已发送密码重置链接（30 分钟内有效），请注意查收邮件。');
        return Response::redirect('/forgot-password');
    }

    public function showReset(Request $request, string $token): Response
    {
        $valid = PasswordResetService::findValid($token) !== null;
        $flags = $this->authFlags();
        return View::render('auth/reset', [
            'title' => $valid ? '设置新密码' : '重置链接已失效',
            'valid' => $valid,
            'token' => $token,
            'errors' => [],
            'noindex' => true,
            'passwordMin' => $flags['passwordMin'],
        ], 'layout', $valid ? 200 : 410)
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function resetPassword(Request $request, string $token): Response
    {
        Csrf::verify($request);
        $flags = $this->authFlags();
        $minLen = (int) $flags['passwordMin'];

        if (!RateLimiter::hit(\App\Core\RateLimitKeys::make('password_reset_submit', $request->ip()), 10, 900)) {
            return View::render('auth/reset', [
                'title' => '设置新密码',
                'valid' => PasswordResetService::findValid($token) !== null,
                'token' => $token,
                'errors' => ['form' => '操作过于频繁，请稍后再试'],
                'noindex' => true,
                'passwordMin' => $minLen,
            ], 'layout', 429)
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withHeader('Cache-Control', 'no-store');
        }

        $record = PasswordResetService::findValid($token);
        if ($record === null) {
            return View::render('auth/reset', [
                'title' => '重置链接已失效',
                'valid' => false,
                'token' => $token,
                'errors' => [],
                'noindex' => true,
                'passwordMin' => $minLen,
            ], 'layout', 410)
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withHeader('Cache-Control', 'no-store');
        }

        $password = (string) $request->raw('password', '');
        $confirm = (string) $request->raw('password_confirmation', '');
        $errors = [];

        if (mb_strlen($password) < $minLen || mb_strlen($password) > 72) {
            $errors['password'] = sprintf('密码长度需在 %d–72 位之间', $minLen);
        } elseif (($problem = Validator::passwordProblem($password)) !== null) {
            $errors['password'] = $problem;
        }
        if ($password !== $confirm) {
            $errors['password_confirmation'] = '两次输入的密码不一致';
        }

        if ($errors !== []) {
            return View::render('auth/reset', [
                'title' => '设置新密码',
                'valid' => true,
                'token' => $token,
                'errors' => $errors,
                'noindex' => true,
                'passwordMin' => $minLen,
            ], 'layout', 422)
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withHeader('Cache-Control', 'no-store');
        }

        $user = PasswordResetService::consumeAndReset($token, $password);
        if ($user === null) {
            return View::render('auth/reset', [
                'title' => '重置链接已失效',
                'valid' => false,
                'token' => $token,
                'errors' => [],
                'noindex' => true,
            ], 'layout', 410)
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withHeader('Cache-Control', 'no-store');
        }

        // 清理该邮箱和当前 IP 的历史登录限流，方便用户立即用新密码正常登录（2FA 仍须按原流程校验）。
        RateLimiter::clear(\App\Core\RateLimitKeys::make('login_email', (string) $user['email']));

        Flash::success('密码已重置，请使用新密码登录。');
        return Response::redirect('/login')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** 一次性邮箱验证链接消费入口。 */
    public function verifyEmail(Request $request, string $token): Response
    {
        $verifiedUser = EmailVerificationService::verify($token);
        if ($verifiedUser === null) {
            Flash::error('验证链接无效或已过期，请在账号安全设置中重新发送验证邮件。');
        } else {
            Flash::success('邮箱已完成验证。');
        }
        $target = Auth::check() ? '/account?tab=security' : '/login';
        return Response::redirect($target)->withHeader('Referrer-Policy', 'no-referrer');
    }

    public function showPhoneLogin(Request $request): Response
    {
        $flags = $this->authFlags();
        return View::render('auth/phone-login', [
            'title' => '手机号验证码登录',
            'errors' => [],
            'old' => ['phone' => (string) ($request->query['phone'] ?? '')],
            'next' => $this->safeNext((string) ($request->query['next'] ?? '')),
            'codeSent' => false,
            'phoneLoginEnabled' => $flags['phoneLoginEnabled'],
            'phoneAutoRegister' => $flags['phoneAutoRegister'],
            'authFlags' => $flags,
        ]);
    }

    public function sendPhoneCode(Request $request): Response
    {
        Csrf::verify($request);
        $flags = $this->authFlags();
        $phone = trim((string) $request->input('phone', ''));
        $next = $this->safeNext((string) $request->input('next', ''));
        try {
            $res = PhoneAuthService::sendCode($phone, 'login', $request->ip());
            $hint = '验证码已发送，5 分钟内有效。';
            if (isset($res['debug_code'])) {
                $hint .= '（本地开发验证码：' . $res['debug_code'] . '）';
            }
            Flash::success($hint);
            return View::render('auth/phone-login', [
                'title' => '手机号验证码登录',
                'errors' => [],
                'old' => ['phone' => $res['phone']],
                'next' => $next,
                'codeSent' => true,
                'phoneLoginEnabled' => $flags['phoneLoginEnabled'],
                'phoneAutoRegister' => $flags['phoneAutoRegister'],
                'authFlags' => $flags,
            ]);
        } catch (\App\Core\HttpException $e) {
            return View::render('auth/phone-login', [
                'title' => '手机号验证码登录',
                'errors' => ['form' => $e->getMessage()],
                'old' => ['phone' => $phone],
                'next' => $next,
                'codeSent' => false,
                'phoneLoginEnabled' => $flags['phoneLoginEnabled'],
                'phoneAutoRegister' => $flags['phoneAutoRegister'],
                'authFlags' => $flags,
            ], 'layout', $e->getStatusCode());
        }
    }

    public function verifyPhoneLogin(Request $request): Response
    {
        Csrf::verify($request);
        $flags = $this->authFlags();
        $phone = trim((string) $request->input('phone', ''));
        $code = trim((string) $request->input('code', ''));
        $next = $this->safeNext((string) $request->input('next', ''));
        try {
            $user = PhoneAuthService::verifyAndLogin($phone, $code, $request->ip());
            Auth::login($user);
            Flash::success('欢迎回来，' . (string) $user['display_name'] . '。');
            return Response::redirect($next);
        } catch (\App\Core\HttpException $e) {
            return View::render('auth/phone-login', [
                'title' => '手机号验证码登录',
                'errors' => ['form' => $e->getMessage()],
                'old' => ['phone' => $phone],
                'next' => $next,
                'codeSent' => true,
                'phoneLoginEnabled' => $flags['phoneLoginEnabled'],
                'phoneAutoRegister' => $flags['phoneAutoRegister'],
                'authFlags' => $flags,
            ], 'layout', $e->getStatusCode());
        }
    }

    private function renderRegister(array $errors, array $old, int $status = 200): Response
    {
        $flags = $this->authFlags();
        return View::render('auth/register', [
            'title' => '创建账号',
            'errors' => $errors,
            'old' => $old,
            'captcha' => Captcha::question(),
            'registerEnabled' => $flags['emailRegisterEnabled'],
            'passwordMin' => $flags['passwordMin'],
            'authFlags' => $flags,
        ], 'layout', $status);
    }

    /**
     * 读取当前生效的认证功能开关（由后台设置或环境变量决定）。
     *
     * @return array{
     *   allowRegister:bool,
     *   emailRegisterEnabled:bool,
     *   emailLoginEnabled:bool,
     *   requireEmailVerify:bool,
     *   passwordResetEnabled:bool,
     *   passwordMin:int,
     *   phoneLoginEnabled:bool,
     *   phoneAutoRegister:bool,
     *   wechatQrEnabled:bool
     * }
     */
    private function authFlags(): array
    {
        $allowRegister = (bool) config('auth.allow_register', true);
        return [
            'allowRegister' => $allowRegister,
            'emailRegisterEnabled' => $allowRegister && (bool) config('auth.email_register_enabled', true),
            'emailLoginEnabled' => (bool) config('auth.email_login_enabled', true),
            'requireEmailVerify' => (bool) config('auth.require_email_verify', false),
            'passwordResetEnabled' => (bool) config('auth.password_reset_enabled', true),
            'passwordMin' => max(8, min(32, (int) config('auth.password_min', config('security.password_min', 10)))),
            'phoneLoginEnabled' => (bool) config('auth.phone_login_enabled', true),
            'phoneAutoRegister' => $allowRegister && (bool) config('auth.phone_auto_register', true),
            'wechatQrEnabled' => (bool) config('auth.wechat_login_enabled', true) && (bool) config('auth.wechat_qr_enabled', true),
        ];
    }

    private function safeNext(string $next): string
    {
        if ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//')) {
            return $next;
        }
        return '/dashboard';
    }

    private function pendingTwofactor(): ?array
    {
        $pending = $_SESSION[self::PENDING_2FA_KEY] ?? null;
        if (!is_array($pending) || !isset($pending['uid'], $pending['at'])) {
            return null;
        }
        if (time() - (int) $pending['at'] > self::PENDING_2FA_TTL) {
            $this->clearPending();
            return null;
        }
        return $pending;
    }

    private function clearPending(): void
    {
        unset($_SESSION[self::PENDING_2FA_KEY]);
    }
}
