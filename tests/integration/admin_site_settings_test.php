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
        'theme' => 'paper',
        'home_layout' => 'classic',
        'hero_eyebrow' => '网络纪念 · 家族记忆',
        'hero_title' => "记取来时路，\n安放未尽言。",
        'hero_lead' => '为逝去的亲人留一座安静的纪念馆。把生平片段、老照片和亲友的回忆，小心地整理在一起；在思念来时，献一束花、写几句话，都安静地放在那里，随时可以回来看看。',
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

test('site-settings-3：外观模板保存并在前台生效，非法值被拦截', function () use ($cleanupSiteSettings, $sitePayload): void {
    try {
        login('admin@example.com', 'TestAdmin@123');

        $home = http('GET', '/');
        check($home['status'] === 200, '首页应可访问');
        check_contains($home['body'], 'data-theme="paper"', '默认应使用宣纸墨主题');
        check_contains($home['body'], 'data-layout="classic"', '默认应使用经典版式');
        check_contains($home['body'], 'css/themes.css', '页面应加载主题样式');

        $token = csrf_token('/admin/site-settings');
        $saved = http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'theme' => 'celadon',
            'home_layout' => 'gallery',
        ]), [], false);
        check($saved['status'] === 302, '保存外观模板应成功，实际 ' . $saved['status']);

        Settings::reset();
        check(Settings::get('site.theme') === 'celadon', '主题应已持久化');
        check(Settings::get('site.home_layout') === 'gallery', '版式应已持久化');

        $home = http('GET', '/');
        check_contains($home['body'], 'data-theme="celadon"', '首页应切换为青瓷主题');
        check_contains($home['body'], 'data-layout="gallery"', '首页应切换为影像版式');

        // 深色「夜读」模板：白名单内、可保存、前台生效，并带深色地址栏。
        $token = csrf_token('/admin/site-settings');
        $night = http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'theme' => 'night',
            'home_layout' => 'classic',
        ]), [], false);
        check($night['status'] === 302, '夜读模板应可保存，实际 ' . $night['status']);
        Settings::reset();
        check(Settings::get('site.theme') === 'night', '夜读主题应已持久化');
        $home = http('GET', '/');
        check_contains($home['body'], 'data-theme="night"', '首页应切换为夜读主题');
        check_contains($home['body'], 'content="#14120e"', '深色模板应使用深色地址栏配色');

        // 时间轴版式：以一位逝者的生平大事作首屏视觉主线。
        $token = csrf_token('/admin/site-settings');
        $timeline = http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'theme' => 'paper',
            'home_layout' => 'timeline',
        ]), [], false);
        check($timeline['status'] === 302, '时间轴版式应可保存，实际 ' . $timeline['status']);
        Settings::reset();
        check(Settings::get('site.home_layout') === 'timeline', '时间轴版式应已持久化');
        $home = http('GET', '/');
        check_contains($home['body'], 'data-layout="timeline"', '首页应切换为时间轴版式');
        check_contains($home['body'], 'hero-timeline__item', '首屏应渲染生平时间轴');
        check_contains($home['body'], '/life', '时间轴应链接到生平页');
        check($home['body'] === '' || !str_contains($home['body'], 'hero__aside'), '时间轴版式不显示右侧印记');

        // 回到青瓷+影像，保证后续非法值断言仍以已存值为准。
        $token = csrf_token('/admin/site-settings');
        http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'theme' => 'celadon',
            'home_layout' => 'gallery',
        ]), [], false);
        Settings::reset();

        $token = csrf_token('/admin/site-settings');
        $bad = http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'theme' => 'hacker',
            'home_layout' => 'wide',
        ]), [], false);
        check($bad['status'] === 422, '非法模板应返回 422，实际 ' . $bad['status']);
        check_contains($bad['body'], '请选择有效的外观模板', '应提示模板非法');
        check_contains($bad['body'], '请选择有效的首页版式', '应提示版式非法');

        Settings::reset();
        check(Settings::get('site.theme') === 'celadon', '非法提交不应覆盖已存主题');
    } finally {
        $cleanupSiteSettings();
        logout();
    }
});

test('site-settings-4：首屏文案可后台修改、空标题被拦截', function () use ($cleanupSiteSettings, $sitePayload): void {
    try {
        login('admin@example.com', 'TestAdmin@123');

        $home = http('GET', '/');
        check_contains($home['body'], '网络纪念 · 家族记忆', '默认应展示预置小标题');
        check_contains($home['body'], '记取来时路，<br>安放未尽言。', '默认主标题应按两行渲染');

        $token = csrf_token('/admin/site-settings');
        $saved = http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'hero_eyebrow' => '家族记忆',
            'hero_title' => "一屋旧物，\n半生故事。",
            'hero_lead' => '把父亲的书桌、母亲的信，一样一样放回原处。',
        ]), [], false);
        check($saved['status'] === 302, '保存首屏文案应成功，实际 ' . $saved['status']);

        Settings::reset();
        check(Settings::get('site.hero_eyebrow') === '家族记忆', '小标题应已持久化');
        check(Settings::get('site.hero_title') === "一屋旧物，\n半生故事。", '主标题应保留换行');
        check(Settings::get('site.hero_lead') === '把父亲的书桌、母亲的信，一样一样放回原处。', '引言应已持久化');

        $home = http('GET', '/');
        check_contains($home['body'], '>家族记忆</p>', '首页应展示自定义小标题');
        check_contains($home['body'], '一屋旧物，<br>半生故事。', '首页主标题应按行渲染');
        check_contains($home['body'], '把父亲的书桌、母亲的信，一样一样放回原处。', '首页应展示自定义引言');

        // 清空小标题与引言应隐藏对应段落，标题仍必须保留。
        $token = csrf_token('/admin/site-settings');
        $saved = http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'hero_eyebrow' => '',
            'hero_lead' => '',
            'hero_title' => "一屋旧物，\n半生故事。",
        ]), [], false);
        check($saved['status'] === 302, '留空小标题与引言应可保存');
        $home = http('GET', '/');
        check(!str_contains($home['body'], '>家族记忆</p>'), '留空后不应再展示小标题');
        check_contains($home['body'], '一屋旧物，<br>半生故事。', '标题应仍然保留');

        $token = csrf_token('/admin/site-settings');
        $bad = http('POST', '/admin/site-settings', $sitePayload([
            '_token' => $token,
            'hero_title' => '   ',
        ]), [], false);
        check($bad['status'] === 422, '空标题应返回 422，实际 ' . $bad['status']);
        check_contains($bad['body'], '首屏主标题不能为空', '应提示标题不能为空');

        Settings::reset();
        check(Settings::get('site.hero_title') === "一屋旧物，\n半生故事。", '非法提交不应覆盖已存标题');
    } finally {
        $cleanupSiteSettings();
        logout();
    }
});
