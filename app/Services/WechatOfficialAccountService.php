<?php
declare(strict_types=1);

namespace App\Services;

use App\Api\WechatLogin;
use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * 微信公众号核心服务：
 * - 服务器配置 SHA-1 签名校验与被动文本自动回复（关注欢迎语 / 默认回复，禁止 XXE）
 * - 公众号 H5 网页授权（OAuth2 snsapi_userinfo / snsapi_base），按 openid / unionid 关联既有账号或自动建号
 * - 公众号模板消息推送（支持 log / api / none）
 * - 小程序与公众号公开配置汇总（严禁包含任何密钥）
 */
final class WechatOfficialAccountService
{
    public static function isEnabled(): bool
    {
        return (bool) config('wechat.oa_enabled', false);
    }

    public static function isOAuthConfigured(): bool
    {
        return self::isEnabled()
            && (bool) config('wechat.oa_oauth_enabled', false)
            && trim((string) config('wechat.oa_appid', '')) !== ''
            && trim((string) config('wechat.oa_secret', '')) !== ''
            && (bool) config('auth.wechat_login_enabled', true);
    }

    public static function verifySignature(
        string $signature,
        string $timestamp,
        string $nonce,
        ?string $tokenOverride = null
    ): bool {
        $token = trim((string) ($tokenOverride ?? config('wechat.oa_token', '')));
        $sig = strtolower(trim($signature));
        $ts = trim($timestamp);
        $nc = trim($nonce);
        if ($token === '' || $sig === '' || $ts === '' || $nc === '') {
            return false;
        }
        $parts = [$token, $ts, $nc];
        sort($parts, SORT_STRING);
        $expected = sha1(implode('', $parts));
        return hash_equals($expected, $sig);
    }

    /**
     * 解析微信服务器推送 XML 并生成被动回复文本 XML 或 'success'。
     */
    public static function handleIncomingXml(string $rawXml): string
    {
        $rawXml = trim($rawXml);
        if ($rawXml === '' || preg_match('/<!(?:DOCTYPE|ENTITY)/i', $rawXml) === 1) {
            return 'success';
        }

        $prev = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($rawXml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        if (!$xml instanceof \SimpleXMLElement) {
            return 'success';
        }

        $toUser = trim((string) ($xml->ToUserName ?? ''));
        $fromUser = trim((string) ($xml->FromUserName ?? ''));
        $msgType = strtolower(trim((string) ($xml->MsgType ?? '')));
        $event = strtolower(trim((string) ($xml->Event ?? '')));
        if ($toUser === '' || $fromUser === '') {
            return 'success';
        }

        if ($msgType === 'event' && $event === 'subscribe') {
            $reply = trim((string) config('wechat.oa_subscribe_reply', ''));
            if ($reply !== '') {
                return self::buildTextReplyXml($fromUser, $toUser, $reply);
            }
            return 'success';
        }

        if ($msgType === 'text') {
            $reply = trim((string) config('wechat.oa_default_reply', ''));
            if ($reply !== '') {
                return self::buildTextReplyXml($fromUser, $toUser, $reply);
            }
        }

        return 'success';
    }

    public static function buildTextReplyXml(string $toUser, string $fromUser, string $content): string
    {
        $escapeCdata = static fn (string $s): string => str_replace(']]>', ']]]]><![CDATA[>', $s);
        $time = time();
        return "<xml>\n"
            . '<ToUserName><![CDATA[' . $escapeCdata($toUser) . "]]></ToUserName>\n"
            . '<FromUserName><![CDATA[' . $escapeCdata($fromUser) . "]]></FromUserName>\n"
            . '<CreateTime>' . $time . "</CreateTime>\n"
            . "<MsgType><![CDATA[text]]></MsgType>\n"
            . '<Content><![CDATA[' . $escapeCdata($content) . "]]></Content>\n"
            . '</xml>';
    }

    public static function buildOAuthUrl(string $state, ?string $redirectUriOverride = null): string
    {
        $appId = trim((string) config('wechat.oa_appid', ''));
        if ($appId === '') {
            throw new HttpException(503, '尚未配置微信公众号 AppID');
        }
        $scope = trim((string) config('wechat.oa_oauth_scope', 'snsapi_userinfo'));
        if (!in_array($scope, ['snsapi_userinfo', 'snsapi_base'], true)) {
            $scope = 'snsapi_userinfo';
        }
        $redirect = trim((string) ($redirectUriOverride ?? ''));
        if ($redirect === '') {
            $base = rtrim((string) config('app.url', ''), '/');
            $redirect = ($base !== '' ? $base : 'http://127.0.0.1:8110') . url('/login/wechat/oa/callback');
        }
        $query = http_build_query([
            'appid' => $appId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $state,
        ]);
        return 'https://open.weixin.qq.com/connect/oauth2/authorize?' . $query . '#wechat_redirect';
    }

    /**
     * @return array{openid:string,unionid:string,nickname:string}
     */
    public static function exchangeOAuthCode(string $code): array
    {
        if (!self::isOAuthConfigured()) {
            throw new HttpException(503, '微信公众号网页授权尚未启用或配置不完整');
        }
        $query = http_build_query([
            'appid' => trim((string) config('wechat.oa_appid', '')),
            'secret' => trim((string) config('wechat.oa_secret', '')),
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
            throw new HttpException(503, '微信网页授权接口暂时不可用，请稍后再试');
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload) || !empty($payload['errcode']) || empty($payload['openid'])) {
            $msg = is_array($payload) ? (string) ($payload['errmsg'] ?? '授权失败') : '返回格式无效';
            throw new HttpException(502, '微信公众号授权失败：' . $msg);
        }

        $openid = trim((string) $payload['openid']);
        $unionid = trim((string) ($payload['unionid'] ?? ''));
        $accessToken = trim((string) ($payload['access_token'] ?? ''));
        $scope = trim((string) ($payload['scope'] ?? config('wechat.oa_oauth_scope', 'snsapi_userinfo')));
        $nickname = '';

        if ($accessToken !== '' && str_contains($scope, 'snsapi_userinfo')) {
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
     * 公众号网页授权解析既有账号或自动建号（优先通过 unionid 与小程序账号打通）。
     *
     * @return array<string,mixed>
     */
    public static function resolveOrCreateOaUser(string $openid, string $unionid = '', string $nickname = ''): array
    {
        $openid = trim($openid);
        $unionid = trim($unionid);
        if ($openid === '') {
            throw new HttpException(422, '缺少微信 openid');
        }

        $userId = Db::transaction(static function () use ($openid, $unionid, $nickname): int {
            $byOpenid = Db::fetch('SELECT id, user_id, unionid FROM wx_identities WHERE openid = ? LIMIT 1', [$openid]);
            if ($byOpenid !== null) {
                $update = ['last_login_at' => date('Y-m-d H:i:s')];
                if ($unionid !== '' && $unionid !== ($byOpenid['unionid'] ?? '')) {
                    $update['unionid'] = $unionid;
                }
                Db::update('wx_identities', $update, 'id = ?', [(int) $byOpenid['id']]);
                return (int) $byOpenid['user_id'];
            }

            if ($unionid !== '') {
                $byUnion = Db::fetch('SELECT user_id FROM wx_identities WHERE unionid = ? LIMIT 1', [$unionid]);
                if ($byUnion !== null) {
                    $uid = (int) $byUnion['user_id'];
                    Db::insert('wx_identities', [
                        'user_id' => $uid,
                        'openid' => $openid,
                        'unionid' => $unionid,
                        'provider' => 'oa',
                        'last_login_at' => date('Y-m-d H:i:s'),
                    ]);
                    return $uid;
                }
            }

            if (!WechatQrLoginService::isAutoRegisterAllowed()) {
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
                'provider' => 'oa',
                'last_login_at' => date('Y-m-d H:i:s'),
            ]);
            return $uid;
        });

        $user = Db::fetch("SELECT * FROM users WHERE id = ? AND status = 'active' LIMIT 1", [$userId]);
        if ($user === null) {
            throw new HttpException(403, '该账号已停用，请联系平台');
        }
        Audit::log('auth.wechat_oa_oauth_login', 'user', $userId, ['provider' => 'oa'], $userId);
        return $user;
    }

    public static function sendTemplateMessage(
        string $openid,
        string $title,
        string $body,
        ?string $link = null,
        ?string $templateIdOverride = null
    ): bool {
        try {
            $driver = strtolower(trim((string) config('wechat.oa_template_driver', 'log')));
            if ($driver === 'none') {
                return false;
            }
            $tpl = trim((string) ($templateIdOverride ?? config('wechat.oa_template_id', '')));
            if ($driver === 'api') {
                if ($openid === '' || $tpl === '') {
                    return false;
                }
                return self::sendTemplateApi($openid, $tpl, $title, $body, $link);
            }
            return self::sendTemplateLog($openid !== '' ? $openid : 'admin-test-openid', $tpl !== '' ? $tpl : 'default_oa_template', $title, $body, $link);
        } catch (\Throwable $e) {
            error_log('wechat oa template send failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 公开给前端与小程序的安全配置摘要（不包含任何密钥/Token/EncodingAESKey）。
     *
     * @return array<string,mixed>
     */
    public static function publicConfig(): array
    {
        $miniappAppid = trim((string) config('wechat.appid', ''));
        $miniappSecret = trim((string) config('wechat.secret', ''));
        return [
            'miniapp' => [
                'name' => (string) config('wechat.miniapp_name', '云叙台'),
                'enabled' => (bool) config('auth.wechat_login_enabled', true) && (bool) config('auth.wechat_miniapp_enabled', true),
                'configured' => $miniappAppid !== '' && $miniappSecret !== '',
                'original_id' => (string) config('wechat.miniapp_original_id', ''),
                'env_version' => (string) config('wechat.miniapp_env_version', 'release'),
                'qrcode_url' => (string) config('wechat.miniapp_qrcode_url', ''),
                'subscribe_template_id' => (string) config('wechat.subscribe_template_id', 'yxt_anniversary_remind'),
            ],
            'official_account' => [
                'enabled' => self::isEnabled(),
                'name' => (string) config('wechat.oa_name', '云叙台'),
                'type' => (string) config('wechat.oa_type', 'service'),
                'original_id' => (string) config('wechat.oa_original_id', ''),
                'qrcode_url' => (string) config('wechat.oa_qrcode_url', ''),
                'oauth_enabled' => self::isOAuthConfigured(),
                'jsapi_enabled' => self::isEnabled() && (bool) config('wechat.oa_jsapi_enabled', false),
            ],
        ];
    }

    private static function sendTemplateLog(string $openid, string $tpl, string $title, string $body, ?string $link): bool
    {
        $path = (string) config('wechat.oa_log_path', dirname(__DIR__, 2) . '/storage/logs/wechat-oa.log');
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $line = json_encode([
            'time' => date('c'),
            'openid' => $openid,
            'template_id' => $tpl,
            'title' => mb_substr($title, 0, 80),
            'body' => mb_substr($body, 0, 200),
            'url' => $link !== null ? url($link) : url('/'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
    }

    private static function sendTemplateApi(string $openid, string $tpl, string $title, string $body, ?string $link): bool
    {
        $appId = trim((string) config('wechat.oa_appid', ''));
        $secret = trim((string) config('wechat.oa_secret', ''));
        if ($appId === '' || $secret === '') {
            return false;
        }
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 5, 'ignore_errors' => true]]);
        $tokenRaw = @file_get_contents('https://api.weixin.qq.com/cgi-bin/token?' . http_build_query([
            'grant_type' => 'client_credential',
            'appid' => $appId,
            'secret' => $secret,
        ]), false, $ctx);
        $tokenJson = is_string($tokenRaw) ? json_decode($tokenRaw, true) : null;
        $accessToken = is_array($tokenJson) ? (string) ($tokenJson['access_token'] ?? '') : '';
        if ($accessToken === '') {
            return false;
        }
        $payload = json_encode([
            'touser' => $openid,
            'template_id' => $tpl,
            'url' => $link !== null ? url($link) : url('/'),
            'data' => [
                'first' => ['value' => mb_substr($title, 0, 40)],
                'keyword1' => ['value' => mb_substr($body !== '' ? $body : $title, 0, 60)],
                'keyword2' => ['value' => date('Y-m-d H:i')],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $postCtx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'timeout' => 5,
                'ignore_errors' => true,
                'header' => "Content-Type: application/json\r\n",
                'content' => (string) $payload,
            ],
        ]);
        $resRaw = @file_get_contents(
            'https://api.weixin.qq.com/cgi-bin/message/template/send?access_token=' . rawurlencode($accessToken),
            false,
            $postCtx
        );
        $resJson = is_string($resRaw) ? json_decode($resRaw, true) : null;
        return is_array($resJson) && (int) ($resJson['errcode'] ?? -1) === 0;
    }
}
