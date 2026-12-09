<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * 微信小程序订阅消息授权与旁路推送服务。
 * 支持 log（默认本地模拟记录）/ api（微信 subscribe/send 接口）/ none 三种模式。
 */
final class WechatSubscribeService
{
    public static function grantQuota(int $userId, string $scene = 'anniversary', ?string $templateId = null, int $delta = 1): int
    {
        $scene = trim($scene) !== '' ? mb_substr(trim($scene), 0, 64) : 'anniversary';
        $tpl = trim((string) ($templateId ?: config('wechat.subscribe_template_id', 'yxt_anniversary_remind')));
        if ($tpl === '') {
            $tpl = 'yxt_anniversary_remind';
        }
        $delta = max(1, min(20, $delta));

        $openid = (string) (Db::value(
            'SELECT openid FROM wx_identities WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$userId]
        ) ?? '');

        Db::query(
            'INSERT INTO wechat_subscribe_grants (user_id, openid, template_id, scene, remaining_quota)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               openid = IF(VALUES(openid) <> \'\', VALUES(openid), openid),
               remaining_quota = remaining_quota + VALUES(remaining_quota)',
            [$userId, $openid, $tpl, $scene, $delta]
        );
        Audit::log('wechat.subscribe_grant', 'user', $userId, [
            'scene' => $scene,
            'template_id' => $tpl,
            'delta' => $delta,
        ], $userId);

        return (int) Db::value(
            'SELECT remaining_quota FROM wechat_subscribe_grants WHERE user_id = ? AND template_id = ? AND scene = ? LIMIT 1',
            [$userId, $tpl, $scene]
        );
    }

    /**
     * 发送订阅消息；若用户无绑定/无额度则返回 false（不影响主流程）。
     */
    public static function send(int $userId, string $type, string $title, string $body, ?string $link = null): bool
    {
        try {
            $driver = strtolower(trim((string) config('wechat.subscribe_driver', 'log')));
            if ($driver === 'none') {
                return false;
            }
            $openid = (string) (Db::value(
                'SELECT openid FROM wx_identities WHERE user_id = ? ORDER BY id DESC LIMIT 1',
                [$userId]
            ) ?? '');
            $grant = Db::fetch(
                'SELECT * FROM wechat_subscribe_grants WHERE user_id = ? AND remaining_quota > 0 ORDER BY updated_at DESC LIMIT 1',
                [$userId]
            );
            // 开发 log 模式下允许已绑定微信或已授权订阅额度的用户落盘验证
            if ($openid === '' && $grant === null) {
                return false;
            }
            $tpl = (string) ($grant['template_id'] ?? config('wechat.subscribe_template_id', 'yxt_anniversary_remind'));

            $ok = $driver === 'api'
                ? self::sendApi($openid, $tpl, $title, $body, $link)
                : self::sendLog($userId, $openid, $tpl, $type, $title, $body, $link);

            if ($ok && $grant !== null) {
                Db::query(
                    'UPDATE wechat_subscribe_grants SET remaining_quota = GREATEST(0, remaining_quota - 1) WHERE id = ?',
                    [(int) $grant['id']]
                );
            }
            return $ok;
        } catch (\Throwable $e) {
            error_log('wechat subscribe send failed: ' . $e->getMessage());
            return false;
        }
    }

    private static function sendLog(int $userId, string $openid, string $tpl, string $type, string $title, string $body, ?string $link): bool
    {
        $path = (string) config('wechat.subscribe_log_path', dirname(__DIR__, 2) . '/storage/logs/wechat-subscribe.log');
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $line = json_encode([
            'time' => date('c'),
            'user_id' => $userId,
            'openid' => $openid !== '' ? $openid : 'demo-openid',
            'template_id' => $tpl,
            'type' => $type,
            'title' => mb_substr($title, 0, 80),
            'body' => mb_substr($body, 0, 200),
            'page' => $link ? ltrim($link, '/') : 'pages/notifications/list',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
    }

    private static function sendApi(string $openid, string $tpl, string $title, string $body, ?string $link): bool
    {
        $appId = trim((string) config('wechat.appid', ''));
        $secret = trim((string) config('wechat.secret', ''));
        if ($appId === '' || $secret === '' || $openid === '' || $tpl === '') {
            return false;
        }
        $tokenUrl = 'https://api.weixin.qq.com/cgi-bin/token?' . http_build_query([
            'grant_type' => 'client_credential',
            'appid' => $appId,
            'secret' => $secret,
        ]);
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 5, 'ignore_errors' => true]]);
        $tokenRaw = @file_get_contents($tokenUrl, false, $ctx);
        $tokenJson = is_string($tokenRaw) ? json_decode($tokenRaw, true) : null;
        $accessToken = is_array($tokenJson) ? (string) ($tokenJson['access_token'] ?? '') : '';
        if ($accessToken === '') {
            return false;
        }

        $sendUrl = 'https://api.weixin.qq.com/cgi-bin/message/subscribe/send?access_token=' . rawurlencode($accessToken);
        $payload = json_encode([
            'touser' => $openid,
            'template_id' => $tpl,
            'page' => $link ? ltrim($link, '/') : 'pages/notifications/list',
            'data' => [
                'thing1' => ['value' => mb_substr($title, 0, 20)],
                'thing2' => ['value' => mb_substr($body !== '' ? $body : $title, 0, 20)],
                'time3' => ['value' => date('Y-m-d H:i')],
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
        $resRaw = @file_get_contents($sendUrl, false, $postCtx);
        $resJson = is_string($resRaw) ? json_decode($resRaw, true) : null;
        return is_array($resJson) && (int) ($resJson['errcode'] ?? -1) === 0;
    }
}
