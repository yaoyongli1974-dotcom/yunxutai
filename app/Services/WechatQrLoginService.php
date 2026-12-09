<?php
declare(strict_types=1);

namespace App\Services;

use App\Api\WechatLogin;
use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\QrCode;
use App\Core\RateLimitKeys;
use App\Core\RateLimiter;
use App\Models\User;

/**
 * 微信扫码登录服务：
 * 1. 自建二维码会话状态机（pending -> scanned -> confirmed -> consumed / cancelled / expired），
 *    支持微信小程序（API）或手机微信浏览器扫码后确认登录，不依赖额外企业资质即可启用；
 * 2. 微信开放平台网站应用 OAuth2（qrconnect），配置 WX_WEB_APPID / WX_WEB_SECRET 后自动启用，
 *    通过 unionid 优先打通已有小程序账号，未命中则自动建号并写入 wx_identities(provider='web')。
 */
final class WechatQrLoginService
{
    public const SESSION_TTL_SECONDS = 180;

    /**
     * @return array{
     *   token:string,
     *   expires_in:int,
     *   expires_at:string,
     *   confirm_url:string,
     *   qr_svg:string
     * }
     */
    public static function createSession(
        string $ip,
        string $nextPath = '/dashboard',
        string $purpose = 'login',
        ?int $bindUserId = null
    ): array {
        if (!RateLimiter::hit(RateLimitKeys::make('wx_qr_create', $ip), 30, 300)) {
            throw new HttpException(429, '生成二维码过于频繁，请稍后再试');
        }
        if (!in_array($purpose, ['login', 'bind'], true)) {
            $purpose = 'login';
        }
        $next = self::safeNext($nextPath);
        $token = bin2hex(random_bytes(24));
        $expiresAt = date('Y-m-d H:i:s', time() + self::SESSION_TTL_SECONDS);

        Db::insert('wechat_qr_sessions', [
            'scene_token_hash' => hash('sha256', $token),
            'purpose' => $purpose,
            'status' => 'pending',
            'user_id' => $purpose === 'bind' ? $bindUserId : null,
            'next_path' => $next,
            'ip_address' => mb_substr($ip, 0, 64),
            'expires_at' => $expiresAt,
        ]);

        $base = rtrim((string) config('app.url', ''), '/');
        $confirmPath = url('/login/wechat/confirm/' . $token);
        $confirmUrl = $base !== '' ? ($base . $confirmPath) : $confirmPath;

        return [
            'token' => $token,
            'expires_in' => self::SESSION_TTL_SECONDS,
            'expires_at' => $expiresAt,
            'confirm_url' => $confirmUrl,
            'qr_svg' => QrCode::svg($confirmUrl, 220),
        ];
    }

    /** @return array{status:string,expires_in:int} */
    public static function getStatus(string $token): array
    {
        $row = self::findByToken($token);
        if ($row === null) {
            return ['status' => 'expired', 'expires_in' => 0];
        }
        $status = (string) $row['status'];
        $remaining = max(0, strtotime((string) $row['expires_at']) - time());
        if ($remaining === 0 && in_array($status, ['pending', 'scanned', 'confirmed'], true)) {
            Db::update('wechat_qr_sessions', ['status' => 'expired'], 'id = ?', [(int) $row['id']]);
            return ['status' => 'expired', 'expires_in' => 0];
        }
        return ['status' => $status, 'expires_in' => $remaining];
    }

    public static function markScanned(string $token): void
    {
        $row = self::findByToken($token);
        if ($row === null || strtotime((string) $row['expires_at']) < time()) {
            throw new HttpException(410, '登录二维码已失效或已过期');
        }
        if ((string) $row['status'] === 'pending') {
            Db::update('wechat_qr_sessions', ['status' => 'scanned'], "id = ? AND status = 'pending'", [(int) $row['id']]);
        }
    }

    /**
     * 移动端（小程序或已登录手机浏览器）确认或取消 PC 端扫码登录。
     *
     * @param array<string,mixed> $user
     */
    public static function confirmByUser(string $token, array $user, string $action = 'confirm'): string
    {
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0 || ($user['status'] ?? 'active') !== 'active') {
            throw new HttpException(403, '当前账号不可用');
        }
        if (!in_array($action, ['confirm', 'cancel'], true)) {
            throw new HttpException(422, '不支持的扫码操作');
        }

        $hash = self::tokenHash($token);
        $resultStatus = Db::transaction(static function () use ($hash, $userId, $action): string {
            $row = Db::fetch('SELECT * FROM wechat_qr_sessions WHERE scene_token_hash = ? LIMIT 1 FOR UPDATE', [$hash]);
            if ($row === null || strtotime((string) $row['expires_at']) < time()) {
                throw new HttpException(410, '登录二维码已失效或已过期');
            }
            $cur = (string) $row['status'];
            if (!in_array($cur, ['pending', 'scanned'], true)) {
                throw new HttpException(409, '该二维码已被确认、取消或已失效');
            }

            if ($action === 'cancel') {
                Db::update('wechat_qr_sessions', ['status' => 'cancelled'], 'id = ?', [(int) $row['id']]);
                return 'cancelled';
            }

            $openid = (string) (Db::value('SELECT openid FROM wx_identities WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$userId]) ?? '');
            Db::update('wechat_qr_sessions', [
                'status' => 'confirmed',
                'user_id' => $userId,
                'openid' => $openid !== '' ? $openid : null,
                'confirmed_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [(int) $row['id']]);
            return 'confirmed';
        });

        Audit::log('auth.wechat_qr_' . $resultStatus, 'user', $userId, ['action' => $action], $userId);
        return $resultStatus;
    }

    /**
     * 仅限 local / testing 环境：模拟微信客户端扫码并确认登录。
     *
     * @return array<string,mixed>
     */
    public static function confirmDemoWechat(string $token): array
    {
        if (!self::isDemoAllowed()) {
            throw new HttpException(403, '生产环境禁止使用模拟微信扫码');
        }
        $demoOpenid = 'demo_qr_openid_yunxutai';
        $userId = WechatLogin::ensureIdentity($demoOpenid, 'demo_qr_unionid_yunxutai');
        $user = User::find($userId);
        if ($user === null) {
            throw new HttpException(500, '无法创建演示微信账号');
        }
        self::confirmByUser($token, $user, 'confirm');
        return $user;
    }

    /**
     * PC 端原子消费已确认的二维码会话，返回对应的有效用户与目标跳转路径。
     *
     * @return array{user:array<string,mixed>,next_path:string}
     */
    public static function consume(string $token): array
    {
        $hash = self::tokenHash($token);
        $now = date('Y-m-d H:i:s');

        $payload = Db::transaction(static function () use ($hash, $now): array {
            $row = Db::fetch('SELECT * FROM wechat_qr_sessions WHERE scene_token_hash = ? LIMIT 1 FOR UPDATE', [$hash]);
            if ($row === null || strtotime((string) $row['expires_at']) < time()) {
                throw new HttpException(410, '登录二维码已过期，请刷新后重扫');
            }
            if ((string) $row['status'] !== 'confirmed' || empty($row['user_id'])) {
                throw new HttpException(409, '二维码尚未确认或已被使用');
            }

            $affected = Db::update(
                'wechat_qr_sessions',
                ['status' => 'consumed', 'consumed_at' => $now],
                "id = ? AND status = 'confirmed'",
                [(int) $row['id']]
            );
            if ($affected !== 1) {
                throw new HttpException(409, '二维码已被使用');
            }

            $user = Db::fetch("SELECT * FROM users WHERE id = ? AND status = 'active' LIMIT 1", [(int) $row['user_id']]);
            if ($user === null) {
                throw new HttpException(403, '关联账号已停用');
            }
            return [
                'user' => $user,
                'next_path' => self::safeNext((string) ($row['next_path'] ?? '/dashboard')),
            ];
        });

        Audit::log('auth.wechat_qr_login', 'user', (int) $payload['user']['id'], ['provider' => 'qr_session'], (int) $payload['user']['id']);
        return $payload;
    }

    public static function isDemoAllowed(): bool
    {
        return in_array((string) config('app.env', ''), ['local', 'testing'], true);
    }

    public static function isQrEnabled(): bool
    {
        return (bool) config('auth.wechat_login_enabled', true)
            && (bool) config('auth.wechat_qr_enabled', true);
    }

    public static function isAutoRegisterAllowed(): bool
    {
        return (bool) config('auth.allow_register', true)
            && (bool) config('auth.wechat_auto_register', true);
    }

    public static function isWebOAuthConfigured(): bool
    {
        $appId = trim((string) config('wechat.web_appid', ''));
        $secret = trim((string) config('wechat.web_secret', ''));
        return $appId !== '' && $secret !== '';
    }

    public static function buildWebOAuthUrl(string $state, ?string $redirectUriOverride = null): string
    {
        $appId = trim((string) config('wechat.web_appid', ''));
        if ($appId === '') {
            throw new HttpException(503, '尚未配置微信开放平台网站应用 AppID');
        }
        $redirect = trim((string) ($redirectUriOverride ?? config('wechat.web_redirect_uri', '')));
        if ($redirect === '') {
            $base = rtrim((string) config('app.url', ''), '/');
            $redirect = ($base !== '' ? $base : 'http://127.0.0.1:8110') . url('/login/wechat/callback');
        }
        $query = http_build_query([
            'appid' => $appId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'snsapi_login',
            'state' => $state,
        ]);
        return 'https://open.weixin.qq.com/connect/qrconnect?' . $query . '#wechat_redirect';
    }

    /**
     * 用开放平台回调的 code 换取 openid / unionid / nickname。
     *
     * @return array{openid:string,unionid:string,nickname:string}
     */
    public static function exchangeWebCode(string $code): array
    {
        if (!self::isWebOAuthConfigured()) {
            throw new HttpException(503, '微信开放平台网站应用尚未配置');
        }
        $query = http_build_query([
            'appid' => (string) config('wechat.web_appid', ''),
            'secret' => (string) config('wechat.web_secret', ''),
            'code' => trim($code),
            'grant_type' => 'authorization_code',
        ]);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 5,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
        ]);
        $raw = @file_get_contents('https://api.weixin.qq.com/sns/oauth2/access_token?' . $query, false, $ctx);
        if (!is_string($raw) || $raw === '') {
            throw new HttpException(503, '微信开放平台暂时不可用，请稍后再试');
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload) || !empty($payload['errcode']) || empty($payload['openid'])) {
            $msg = is_array($payload) ? (string) ($payload['errmsg'] ?? '授权失败') : '返回格式无效';
            throw new HttpException(502, '微信扫码授权失败：' . $msg);
        }

        $openid = trim((string) $payload['openid']);
        $unionid = trim((string) ($payload['unionid'] ?? ''));
        $accessToken = trim((string) ($payload['access_token'] ?? ''));
        $nickname = '';
        if ($accessToken !== '') {
            $infoRaw = @file_get_contents('https://api.weixin.qq.com/sns/userinfo?' . http_build_query([
                'access_token' => $accessToken,
                'openid' => $openid,
                'lang' => 'zh_CN',
            ]), false, $ctx);
            $info = is_string($infoRaw) ? json_decode($infoRaw, true) : null;
            if (is_array($info) && !empty($info['nickname'])) {
                $nickname = mb_substr(trim((string) $info['nickname']), 0, 40);
            }
        }

        return ['openid' => $openid, 'unionid' => $unionid, 'nickname' => $nickname];
    }

    /**
     * 网站应用扫码用户解析或自动建号（优先按 unionid 与小程序账号打通）。
     *
     * @return array<string,mixed>
     */
    public static function resolveOrCreateWebUser(string $openid, string $unionid = '', string $nickname = ''): array
    {
        $openid = trim($openid);
        $unionid = trim($unionid);
        if ($openid === '') {
            throw new HttpException(422, '缺少微信 openid');
        }

        $userId = Db::transaction(static function () use ($openid, $unionid, $nickname): int {
            $byOpenid = Db::fetch('SELECT id, user_id, unionid FROM wx_identities WHERE openid = ? LIMIT 1', [$openid]);
            if ($byOpenid !== null) {
                if ($unionid !== '' && $unionid !== ($byOpenid['unionid'] ?? '')) {
                    Db::update('wx_identities', ['unionid' => $unionid, 'last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [(int) $byOpenid['id']]);
                } else {
                    Db::update('wx_identities', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [(int) $byOpenid['id']]);
                }
                return (int) $byOpenid['user_id'];
            }

            // 若同一开放平台下已有相同 unionid（例如此前通过微信小程序登录），直接复用同一账号并绑定 web openid
            if ($unionid !== '') {
                $byUnion = Db::fetch('SELECT user_id FROM wx_identities WHERE unionid = ? LIMIT 1', [$unionid]);
                if ($byUnion !== null) {
                    $uid = (int) $byUnion['user_id'];
                    Db::insert('wx_identities', [
                        'user_id' => $uid,
                        'openid' => $openid,
                        'unionid' => $unionid,
                        'provider' => 'web',
                        'last_login_at' => date('Y-m-d H:i:s'),
                    ]);
                    return $uid;
                }
            }

            if (!self::isAutoRegisterAllowed()) {
                throw new HttpException(403, '该微信尚未绑定账号，且平台当前未开放微信自动注册');
            }

            $email = WechatLogin::syntheticEmail($openid);
            $displayName = trim($nickname) !== '' ? mb_substr(trim($nickname), 0, 40) : ('微信用户' . substr(md5($openid), -6));
            $uid = Db::insert('users', [
                'email' => $email,
                'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                'display_name' => $displayName,
                'role' => 'user',
                'status' => 'active',
                'last_login_at' => date('Y-m-d H:i:s'),
            ]);
            Db::insert('wx_identities', [
                'user_id' => $uid,
                'openid' => $openid,
                'unionid' => $unionid !== '' ? $unionid : null,
                'provider' => 'web',
                'last_login_at' => date('Y-m-d H:i:s'),
            ]);
            return $uid;
        });

        $user = Db::fetch("SELECT * FROM users WHERE id = ? AND status = 'active' LIMIT 1", [$userId]);
        if ($user === null) {
            throw new HttpException(403, '该账号已停用，请联系平台');
        }
        Audit::log('auth.wechat_web_oauth_login', 'user', $userId, ['provider' => 'web'], $userId);
        return $user;
    }

    /** @return array<string,mixed>|null */
    public static function findByToken(string $token): ?array
    {
        $hash = self::tokenHash($token);
        if ($hash === '') {
            return null;
        }
        return Db::fetch('SELECT * FROM wechat_qr_sessions WHERE scene_token_hash = ? LIMIT 1', [$hash]);
    }

    private static function tokenHash(string $token): string
    {
        $clean = strtolower(trim($token));
        if (preg_match('/^[a-f0-9]{32,128}$/', $clean) !== 1) {
            return '';
        }
        return hash('sha256', $clean);
    }

    public static function safeNext(string $next): string
    {
        $next = trim($next);
        if ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//')) {
            return mb_substr($next, 0, 255);
        }
        return '/dashboard';
    }
}
