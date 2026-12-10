<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Settings;
use App\Core\Storage;

/**
 * 后台「站点基础信息」集成测试：
 * 1. 普通用户禁止访问，管理员可读取；
 * 2. 非法名称/邮箱/备案编号返回 422；
 * 3. 保存后全站品牌、备案、联系客服、运营信息即时生效；
 * 4. Logo 上传、公开访问与移除。
 */

$cleanupSiteSettings = static function (): void {
    $logo = Settings::get('site.logo_path');
    if (is_string($logo) && $logo !== '') {
        Storage::delete($logo);
    }
    Db::query("DELETE FROM platform_settings WHERE name LIKE 'site.%'");
    Settings::reset();
};

$sitePayload = static function (array $overrides = []): array {
    return array_merge([
        'name' => '云叙台测试站',
        'tagline' => '测试副标题',
        'icp_number' => '京ICP备12345678号-1',
        'psb_number' => '京公网安备11010102000001号',
        'psb_code' => '11010102000001',
        'contact_name' => '测试联系人',
        'contact_email' => 'site-test@example.com',
        'contact_phone' => '010-12345678',
        'service_wechat' => 'yunxutai-test',
        'service_hours' => '工作日 9:00-18:00',
        'operator_name' => '测试运营主体有限公司',
        'operator_address' => '北京市东城区测试路 1 号',
        'operation_note' => '本站仅用于测试环境。',
        'copyright' => '© 2026 测试运营主体',
    ], $overrides);
};

test('site-settings-1：权限校验、页面渲染与非法输入拦截', function () use ($cleanupSiteSettings, $sitePayload): void {
    try {
        login('demo@example.com', 'Demo@123456');
        $forbidden = http('GET', '/admin/site-settings', null, [], false);
        check($forbidden['status'] === 403, '普通用户访问站点设置应返回 403，实际 ' . $forbidden['status']);

        login('admin@example.com', 'TestAdmin@123');
        $page = http('GET', '/admin/site-settings');
        check($page['status'] === 200, '管理员访问站点设置应返回 200，实际 ' . $page['status']);
        check_contains($page['body'], '站点基础信息', '应展示页面标题');
        check_contains($page['body'], '一、品牌信息', '应展示品牌分组');
        check_contains($page['body'], '二、备案信息', '应展示备案分组');
        check_contains($page['body'], '三、联系与客服', '应展示联系客服分组');
        check_contains($page['body'], '四、运营信息', '应展示运营信息分组');

        $token = csrf_token('/admin/site-settings');
        $bad = http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'name' => '',
            'contact_email' => 'not-an-email',
            'psb_code' => 'bad code!',
        ]), [], false);
        check($bad['status'] === 422, '非法站点设置应返回 422，实际 ' . $bad['status']);
        check_contains($bad['body'], '网站名称不能为空', '应提示名称必填');
        check_contains($bad['body'], '请输入有效的联系邮箱', '应提示邮箱格式');
        check_contains($bad['body'], '公安备案编号只能包含', '应提示备案编号格式');
    } finally {
        $cleanupSiteSettings();
        logout();
    }
});

test('site-settings-2：保存后前台展示生效，Logo 可上传与移除', function () use ($cleanupSiteSettings, $sitePayload): void {
    $logoFile = sys_get_temp_dir() . '/yunxutai-site-logo-' . bin2hex(random_bytes(4)) . '.png';
    file_put_contents($logoFile, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z1xkAAAAASUVORK5CYII=',
        true
    ));

    try {
        login('admin@example.com', 'TestAdmin@123');
        $token = csrf_token('/admin/site-settings');
        $saved = http('POST', '/admin/site-settings', $sitePayload(['_token' => $token]), [], false);
        check($saved['status'] === 302, '保存成功应重定向，实际 ' . $saved['status']);
        check(str_contains($saved['location'], '/admin/site-settings'), '保存后应回到站点设置，实际 ' . $saved['location']);

        Settings::reset();
        check(Settings::get('site.name') === '云叙台测试站', '站点名称应已持久化');
        check(Settings::get('site.contact_email') === 'site-test@example.com', '联系邮箱应已持久化');
        check(Settings::get('site.operator_name') === '测试运营主体有限公司', '运营主体应已持久化');

        $home = http('GET', '/');
        check($home['status'] === 200, '首页应可访问');
        check_contains($home['body'], '云叙台测试站', '首页应使用后台站点名称');
        check_contains($home['body'], '测试副标题', '首页应展示后台副标题');
        check_contains($home['body'], '京ICP备12345678号-1', '首页应展示 ICP 备案号');
        check_contains($home['body'], '京公网安备11010102000001号', '首页应展示公安备案号');
        check_contains($home['body'], 'site-test@example.com', '首页应展示联系邮箱');
        check_contains($home['body'], '010-12345678', '首页应展示联系电话');
        check_contains($home['body'], 'yunxutai-test', '首页应展示客服微信');
        check_contains($home['body'], '工作日 9:00-18:00', '首页应展示服务时间');
        check_contains($home['body'], '测试运营主体有限公司', '首页应展示运营主体');
        check_contains($home['body'], '北京市东城区测试路 1 号', '首页应展示运营地址');
        check_contains($home['body'], '本站仅用于测试环境。', '首页应展示运营说明');

        $about = http('GET', '/about');
        check($about['status'] === 200, '关于页应可访问');
        check_contains($about['body'], '平台联系与客服', '关于页应展示联系客服区块');
        check_contains($about['body'], '测试联系人', '关于页应展示联系人');
        check_contains($about['body'], '测试运营主体有限公司', '关于页应展示运营主体');
        check_contains($about['body'], '本站仅用于测试环境。', '关于页应展示运营说明');

        $token = csrf_token('/admin/site-settings');
        $uploaded = http('POST', '/admin/site-settings', $sitePayload(['_token' => $token]), [
            'logo' => $logoFile,
        ], false);
        check($uploaded['status'] === 302, '上传 Logo 应保存成功，实际 ' . $uploaded['status']);

        Settings::reset();
        $logoPath = (string) Settings::get('site.logo_path', '');
        check($logoPath !== '', 'Logo 路径应已持久化');
        check(str_ends_with($logoPath, '.png'), 'Logo 应为 png 文件，实际 ' . $logoPath);

        $logo = http('GET', '/site/logo');
        check($logo['status'] === 200, 'Logo 公开地址应返回 200，实际 ' . $logo['status']);
        check(stripos($logo['headers'], 'content-type: image/png') !== false, 'Logo 响应应为 image/png');
        check(strlen($logo['body']) > 20, 'Logo 响应应包含图片内容');

        $home = http('GET', '/');
        check_contains($home['body'], '/site/logo', '首页应引用后台 Logo');

        $token = csrf_token('/admin/site-settings');
        $cleared = http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'clear_logo' => '1',
        ]), [], false);
        check($cleared['status'] === 302, '移除 Logo 应保存成功，实际 ' . $cleared['status']);

        Settings::reset();
        check(Settings::get('site.logo_path') === null, '移除后 Logo 路径应为空');
        check(Storage::absolute($logoPath) === null, '移除后旧 Logo 文件应已删除');
        $missing = http('GET', '/site/logo', null, [], false);
        check($missing['status'] === 404, '移除后 Logo 地址应返回 404，实际 ' . $missing['status']);
    } finally {
        $cleanupSiteSettings();
        @unlink($logoFile);
        logout();
    }
});
