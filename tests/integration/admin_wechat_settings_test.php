<?php
declare(strict_types=1);

use App\Api\WechatLogin;
use App\Core\Db;
use App\Core\Settings;
use App\Services\WechatOfficialAccountService;

/**
 * 管理员后台「微信小程序与公众号设置」集成测试：
 * 1. 非管理员禁止访问 /admin/wechat-settings；管理员可渲染全部设置组与对接地址
 * 2. 参数校验边界（非法 43 位 EncodingAESKey、非法版本环境、开启公众号授权缺 AppID/Secret -> 422）
 * 3. 持久化和 6 个敏感凭据脱敏（回显 ****xxxx、不泄露明文、留空保持、勾选 clear_* 删除）
 * 4. 微信公众号服务器对接 /wechat/oa/serve（GET 签名验证、POST XML 关注欢迎语/文本自动回复、XXE 防护）
 * 5. 公众号网页授权入口（/login/wechat 暴露入口、/login/wechat/oa 跳转构造、unionid 打通已有小程序账号）与 /api/v1/wechat/config
 * 6. 后台测试按钮（小程序订阅消息与公众号模板消息 log 模式测试）
 */

$cleanupWechatSettings = static function (): void {
    Db::query("DELETE FROM platform_settings WHERE name LIKE 'wechat.%'");
    Settings::reset();
};

test('wechat-settings-1：权限隔离与小程序/公众号设置页渲染', function () use ($cleanupWechatSettings): void {
    try {
        login('demo@example.com', 'Demo@123456');
        $forbidden = http('GET', '/admin/wechat-settings', null, [], false);
        check($forbidden['status'] === 403, '普通用户访问 /admin/wechat-settings 应返回 403，实际 ' . $forbidden['status']);

        login('admin@example.com', 'TestAdmin@123');
        $page = http('GET', '/admin/wechat-settings');
        check($page['status'] === 200, '管理员访问 /admin/wechat-settings 应返回 200，实际 ' . $page['status']);
        check_contains($page['body'], '微信小程序与公众号设置', '应展示页面主标题');
        check_contains($page['body'], '一、微信小程序设置', '应展示微信小程序分组');
        check_contains($page['body'], '二、微信公众号设置', '应展示微信公众号分组');
        check_contains($page['body'], '三、微信平台对接地址参考', '应展示平台对接地址参考');
        check_contains($page['body'], '/wechat/oa/serve', '应展示公众号服务器对接 URL');
        check_contains($page['body'], '/api/v1/wechat/config', '应展示小程序公开配置接口 URL');
    } finally {
        $cleanupWechatSettings();
        logout();
    }
});

test('wechat-settings-2：参数校验、持久化与六项密钥脱敏', function () use ($cleanupWechatSettings): void {
    try {
        login('admin@example.com', 'TestAdmin@123');
        $token = csrf_token('/admin/wechat-settings');

        // 1. 校验失败 -> 422
        $bad = http('POST', '/admin/wechat-settings', [
            '_token' => $token,
            'miniapp_name' => '云叙台小程序',
            'miniapp_env_version' => 'invalid_env',
            'miniapp_msg_aes_key' => 'too-short',
            'subscribe_driver' => 'log',
            'oa_enabled' => '1',
            'oa_name' => '云叙台服务号',
            'oa_type' => 'service',
            'oa_appid' => '',
            'oa_oauth_enabled' => '1',
            'oa_oauth_scope' => 'snsapi_userinfo',
            'oa_template_driver' => 'log',
            'oa_aes_key' => 'bad-aes-key',
        ]);
        check($bad['status'] === 422, '非法小程序环境/AESKey/缺公众号凭据应返回 422，实际 ' . $bad['status']);
        check_contains($bad['body'], 'release、trial 或 develop', '应提示小程序版本错误');
        check_contains($bad['body'], '43 位字母或数字', '应提示 EncodingAESKey 格式错误');
        check_contains($bad['body'], '开启公众号网页授权登录需要先填写公众号 AppID 与 AppSecret', '应提示联动校验错误');

        // 2. 合法保存全部小程序与公众号设置
        $miniMsgAes = str_repeat('a1B2', 10) . 'xyz'; // 43 位
        $oaAes = str_repeat('c3D4', 10) . 'uvw'; // 43 位
        $ok = http('POST', '/admin/wechat-settings', [
            '_token' => $token,
            'miniapp_name' => '云叙台纪念小程序',
            'miniapp_original_id' => 'gh_mini123456',
            'miniapp_env_version' => 'trial',
            'appid' => 'wx_mini_app_9001',
            'secret' => 'sec_mini_5566',
            'miniapp_qrcode_url' => '/assets/mini-qr.png',
            'subscribe_driver' => 'log',
            'subscribe_template_id' => 'tpl_sub_888',
            'miniapp_msg_token' => 'miniMsgTok9911',
            'miniapp_msg_aes_key' => $miniMsgAes,
            'oa_enabled' => '1',
            'oa_name' => '云叙台追思服务号',
            'oa_type' => 'service',
            'oa_original_id' => 'gh_oa654321',
            'oa_appid' => 'wx_oa_app_7002',
            'oa_secret' => 'sec_oa_3344',
            'oa_token' => 'oaVerifyToken2026',
            'oa_aes_key' => $oaAes,
            'oa_qrcode_url' => 'https://yxt.example.com/oa-qr.png',
            'oa_oauth_enabled' => '1',
            'oa_oauth_scope' => 'snsapi_userinfo',
            'oa_jsapi_enabled' => '1',
            'oa_template_driver' => 'log',
            'oa_template_id' => 'tpl_oa_remind_01',
            'oa_subscribe_reply' => '感谢关注云叙台服务号，点击底部菜单即可进入纪念馆。',
            'oa_default_reply' => '如需帮助，请访问云叙台官网联系我们。',
        ], [], false);
        check($ok['status'] === 302, '保存微信小程序与公众号设置应重定向，实际 ' . $ok['status']);

        check(Db::value("SELECT value FROM platform_settings WHERE name = 'wechat.miniapp_name'") === '云叙台纪念小程序', 'miniapp_name 未落库');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'wechat.oa_enabled'") === '1', 'oa_enabled 未落库');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'wechat.oa_secret'") === 'sec_oa_3344', 'oa_secret 未落库');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'wechat.oa_token'") === 'oaVerifyToken2026', 'oa_token 未落库');

        $page = http('GET', '/admin/wechat-settings');
        check($page['status'] === 200, '保存后重新访问设置页应返回 200');
        foreach (['sec_mini_5566', 'miniMsgTok9911', $miniMsgAes, 'sec_oa_3344', 'oaVerifyToken2026', $oaAes] as $secretPlain) {
            check_not_contains($page['body'], $secretPlain, '页面不得回显明文敏感凭据：' . $secretPlain);
        }
        foreach (['****5566', '****9911', '****' . substr($miniMsgAes, -4), '****3344', '****2026', '****' . substr($oaAes, -4)] as $mask) {
            check_contains($page['body'], $mask, '页面应展示掩码尾号：' . $mask);
        }

        // 3. 留空保留原有敏感配置，勾选 clear_* 清除
        $token2 = csrf_token('/admin/wechat-settings');
        $clearPartial = http('POST', '/admin/wechat-settings', [
            '_token' => $token2,
            'miniapp_name' => '云叙台纪念小程序',
            'miniapp_env_version' => 'trial',
            'appid' => 'wx_mini_app_9001',
            'subscribe_driver' => 'log',
            'oa_enabled' => '1',
            'oa_name' => '云叙台追思服务号',
            'oa_type' => 'service',
            'oa_appid' => 'wx_oa_app_7002',
            'oa_oauth_enabled' => '1',
            'oa_oauth_scope' => 'snsapi_userinfo',
            'oa_jsapi_enabled' => '1',
            'oa_template_driver' => 'log',
            'clear_miniapp_msg_token' => '1',
            'clear_oa_aes_key' => '1',
        ], [], false);
        check($clearPartial['status'] === 302, '部分清空敏感项后保存应重定向');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'wechat.miniapp_msg_token'") === null, '勾选清空后应删除 miniapp_msg_token');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'wechat.oa_aes_key'") === null, '勾选清空后应删除 oa_aes_key');
        check(Db::value("SELECT value FROM platform_settings WHERE name = 'wechat.oa_secret'") === 'sec_oa_3344', '留空应保留已有 oa_secret');

        // 4. 小程序订阅消息与公众号模板消息测试按钮
        $test1 = http('POST', '/admin/wechat-settings/test-miniapp', [
            '_token' => csrf_token('/admin/wechat-settings'),
        ]);
        check($test1['status'] === 200 && str_contains($test1['body'], '测试订阅消息已写入本地日志'), '小程序测试按钮应成功写入日志');

        $test2 = http('POST', '/admin/wechat-settings/test-oa', [
            '_token' => csrf_token('/admin/wechat-settings'),
            'test_openid' => 'o_test_oa_user_1',
        ]);
        check($test2['status'] === 200 && str_contains($test2['body'], '测试公众号模板消息已写入本地日志'), '公众号模板消息测试按钮应成功写入日志');
    } finally {
        $cleanupWechatSettings();
        logout();
    }
});

test('wechat-settings-3：公众号验签回复、H5网页授权与公开配置API', function () use ($cleanupWechatSettings): void {
    global $baseUrl;
    $tempUserId = 0;
    try {
        // 先配置并启用公众号与小程序信息
        login('admin@example.com', 'TestAdmin@123');
        $save = http('POST', '/admin/wechat-settings', [
            '_token' => csrf_token('/admin/wechat-settings'),
            'miniapp_name' => '云叙台空间',
            'miniapp_original_id' => 'gh_mini999',
            'miniapp_env_version' => 'release',
            'appid' => 'wx_mini_pub_1',
            'secret' => 'mini_secret_should_not_leak',
            'subscribe_driver' => 'log',
            'subscribe_template_id' => 'tpl_sub_pub_1',
            'oa_enabled' => '1',
            'oa_name' => '云叙台服务号',
            'oa_type' => 'service',
            'oa_original_id' => 'gh_oa_service_1',
            'oa_appid' => 'wx_oa_pub_2',
            'oa_secret' => 'oa_secret_should_not_leak',
            'oa_token' => 'TestOaToken789',
            'oa_oauth_enabled' => '1',
            'oa_oauth_scope' => 'snsapi_userinfo',
            'oa_jsapi_enabled' => '1',
            'oa_template_driver' => 'log',
            'oa_template_id' => 'tpl_oa_pub_2',
            'oa_subscribe_reply' => '欢迎关注云叙台服务号！',
            'oa_default_reply' => '您好，已收到您的消息。',
        ], [], false);
        check($save['status'] === 302, '保存配置失败');
        logout();

        // A. GET /wechat/oa/serve 验签
        $badServe = http('GET', '/wechat/oa/serve?signature=invalid&timestamp=1700000000&nonce=abc&echostr=hello123', null, [], false);
        check($badServe['status'] === 403, '错误签名应返回 403，实际 ' . $badServe['status']);

        $ts = '1700000123';
        $nonce = 'nonce456';
        $parts = ['TestOaToken789', $ts, $nonce];
        sort($parts, SORT_STRING);
        $sig = sha1(implode('', $parts));
        $echostr = 'echo_ok_987';
        $goodServe = http('GET', '/wechat/oa/serve?signature=' . $sig . '&timestamp=' . $ts . '&nonce=' . $nonce . '&echostr=' . $echostr, null, [], false);
        check($goodServe['status'] === 200 && $goodServe['body'] === $echostr, '合法签名应原样返回 echostr');

        // B. POST /wechat/oa/serve XML 事件（subscribe & text & XXE 防护）
        $postXml = static function (string $xml) use ($baseUrl, $sig, $ts, $nonce): array {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/xml\r\n",
                    'content' => $xml,
                    'ignore_errors' => true,
                    'timeout' => 10,
                ],
            ]);
            $url = $baseUrl . '/wechat/oa/serve?signature=' . $sig . '&timestamp=' . $ts . '&nonce=' . $nonce;
            $body = (string) @file_get_contents($url, false, $ctx);
            $statusLine = $http_response_header[0] ?? 'HTTP/1.1 500';
            preg_match('/\s(\d{3})\s/', $statusLine, $m);
            return ['status' => (int) ($m[1] ?? 0), 'body' => $body];
        };

        $subResp = $postXml(
            '<xml><ToUserName><![CDATA[gh_oa_service_1]]></ToUserName><FromUserName><![CDATA[oUser_sub_1]]></FromUserName><CreateTime>1700000123</CreateTime><MsgType><![CDATA[event]]></MsgType><Event><![CDATA[subscribe]]></Event></xml>'
        );
        check($subResp['status'] === 200, 'subscribe 事件应返回 200');
        check_contains($subResp['body'], '欢迎关注云叙台服务号！', 'subscribe 事件应回复后台所配欢迎语');
        check_contains($subResp['body'], '<ToUserName><![CDATA[oUser_sub_1]]></ToUserName>', '被动回复接收方应为原发送方');

        $txtResp = $postXml(
            '<xml><ToUserName><![CDATA[gh_oa_service_1]]></ToUserName><FromUserName><![CDATA[oUser_txt_2]]></FromUserName><CreateTime>1700000124</CreateTime><MsgType><![CDATA[text]]></MsgType><Content><![CDATA[你好]]></Content><MsgId>1001</MsgId></xml>'
        );
        check($txtResp['status'] === 200 && str_contains($txtResp['body'], '您好，已收到您的消息。'), '文本消息应触发默认自动回复');

        $xxeResp = $postXml(
            '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><xml><ToUserName><![CDATA[a]]></ToUserName><FromUserName><![CDATA[b]]></FromUserName><MsgType><![CDATA[text]]></MsgType><Content>&xxe;</Content></xml>'
        );
        check($xxeResp['status'] === 200 && $xxeResp['body'] === 'success', '含 DOCTYPE 的恶意 XML 应安全拒绝并仅返回 success');

        // C. 公众号 H5 网页授权登录入口 + unionid 跨端打通
        reset_session();
        $wxPage = http('GET', '/login/wechat');
        check($wxPage['status'] === 200 && str_contains($wxPage['body'], '/login/wechat/oa'), '微信登录页应暴露公众号网页授权入口');
        $oaRedirect = http('GET', '/login/wechat/oa?next=/families', null, [], false);
        check($oaRedirect['status'] === 302, '访问 /login/wechat/oa 应 302 跳转到微信授权页，实际 ' . $oaRedirect['status']);
        check_contains($oaRedirect['location'], 'open.weixin.qq.com/connect/oauth2/authorize', '应跳转公众号 OAuth2 地址');
        check_contains($oaRedirect['location'], 'appid=wx_oa_pub_2', '跳转地址应携带公众号 AppID');

        $unionId = 'union_oa_bridge_' . bin2hex(random_bytes(4));
        $miniOpenid = 'mini_openid_' . bin2hex(random_bytes(4));
        $oaOpenid = 'oa_openid_' . bin2hex(random_bytes(4));
        $tempUserId = WechatLogin::ensureIdentity($miniOpenid, $unionId);
        Settings::load();
        $oaUser = WechatOfficialAccountService::resolveOrCreateOaUser($oaOpenid, $unionId, '公众号亲友');
        check((int) $oaUser['id'] === $tempUserId, '同 unionid 的公众号登录应打通绑定到同一用户账号');
        check(
            (int) Db::value("SELECT COUNT(*) FROM wx_identities WHERE openid = ? AND provider = 'oa'", [$oaOpenid]) === 1,
            '应写入 provider=oa 的身份绑定记录'
        );

        // D. 公开配置 API /api/v1/wechat/config（非敏感、无密钥）
        $pubApi = api('GET', '/api/v1/wechat/config');
        check($pubApi['status'] === 200, '/api/v1/wechat/config 应返回 200，实际 ' . $pubApi['status']);
        $cfgData = $pubApi['data']['data'] ?? [];
        check(($cfgData['miniapp']['name'] ?? '') === '云叙台空间', '公开配置应包含小程序名称');
        check(($cfgData['miniapp']['configured'] ?? false) === true, '公开配置应标记小程序已配置');
        check(($cfgData['official_account']['name'] ?? '') === '云叙台服务号', '公开配置应包含公众号名称');
        check(($cfgData['official_account']['oauth_enabled'] ?? false) === true, '公开配置应反映公众号网页授权状态');
        $rawJson = (string) json_encode($pubApi['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        check_not_contains($rawJson, 'mini_secret_should_not_leak', '公开配置绝不得包含小程序 AppSecret');
        check_not_contains($rawJson, 'oa_secret_should_not_leak', '公开配置绝不得包含公众号 AppSecret');
        check_not_contains($rawJson, 'TestOaToken789', '公开配置绝不得包含公众号 Token');
    } finally {
        $cleanupWechatSettings();
        if ($tempUserId > 0) {
            Db::query('DELETE FROM users WHERE id = ?', [$tempUserId]);
        }
        logout();
    }
});
