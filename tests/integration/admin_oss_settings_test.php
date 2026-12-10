<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\ObjectStorage;
use App\Core\Settings;

/**
 * 后台「对象存储（OSS）」集成测试：
 * 1. 普通用户禁止访问，管理员可读取且不回显密钥；
 * 2. 非法 Endpoint / Bucket / 前缀 / TTL 返回 422；
 * 3. 保存后配置即时生效，可启用、预签名与关闭对象存储。
 */

$cleanupOssSettings = static function (): void {
    Db::query("DELETE FROM platform_settings WHERE name LIKE 'storage.%'");
    Settings::reset();
};

$ossPayload = static function (array $overrides = []): array {
    return array_merge([
        'enabled' => '1',
        'endpoint' => 'https://oss-cn-hangzhou.aliyuncs.com',
        'bucket' => 'yunxutai-test',
        'region' => 'cn-hangzhou',
        'prefix' => 'media/test',
        'presign_ttl' => '600',
        'access_key' => 'test-access-key',
        'secret_key' => 'test-secret-key',
    ], $overrides);
};

test('oss-settings-1：权限校验、页面渲染与非法配置拦截', function () use ($cleanupOssSettings, $ossPayload): void {
    try {
        login('demo@example.com', 'Demo@123456');
        $forbidden = http('GET', '/admin/oss-settings', null, [], false);
        check($forbidden['status'] === 403, '普通用户访问 OSS 设置应返回 403，实际 ' . $forbidden['status']);

        login('admin@example.com', 'TestAdmin@123');
        $page = http('GET', '/admin/oss-settings');
        check($page['status'] === 200, '管理员访问 OSS 设置应返回 200，实际 ' . $page['status']);
        check_contains($page['body'], '对象存储（OSS）', '应展示页面标题');
        check_contains($page['body'], '一、启用对象存储', '应展示启用分组');
        check_contains($page['body'], '二、连接参数', '应展示连接参数分组');
        check_contains($page['body'], '三、访问凭据', '应展示访问凭据分组');
        check_contains($page['body'], 'name="endpoint"', '应提供 Endpoint 输入');
        check_contains($page['body'], 'name="bucket"', '应提供 Bucket 输入');
        check_contains($page['body'], 'name="secret_key"', '应提供 Secret Key 输入');
        check(str_contains($page['body'], 'test-secret-key') === false, '页面不得回显 Secret Key');

        $token = csrf_token('/admin/oss-settings');
        $bad = http('POST', '/admin/oss-settings', $ossPayload([
            '_token' => $token,
            'endpoint' => 'ftp://oss.example.com/path',
            'bucket' => 'bad bucket!',
            'region' => 'bad region!',
            'prefix' => '../etc',
            'presign_ttl' => '10',
        ]), [], false);
        check($bad['status'] === 422, '非法 OSS 配置应返回 422，实际 ' . $bad['status']);
        check_contains($bad['body'], 'Endpoint 必须是有效的', '应提示 Endpoint 格式');
        check_contains($bad['body'], 'Bucket 名称只能包含', '应提示 Bucket 格式');
        check_contains($bad['body'], 'Region 只能包含', '应提示 Region 格式');
        check_contains($bad['body'], '对象前缀只能包含', '应提示对象前缀格式');
        check_contains($bad['body'], '预签名有效期须为 30–3600 秒', '应提示预签名有效期范围');
    } finally {
        $cleanupOssSettings();
        logout();
    }
});

test('oss-settings-2：保存后配置即时生效并可启用/关闭对象存储', function () use ($cleanupOssSettings, $ossPayload): void {
    try {
        login('admin@example.com', 'TestAdmin@123');
        $token = csrf_token('/admin/oss-settings');
        $saved = http('POST', '/admin/oss-settings', $ossPayload(['_token' => $token]), [], false);
        check($saved['status'] === 302, '保存成功应重定向，实际 ' . $saved['status']);
        check(str_contains($saved['location'], '/admin/oss-settings'), '保存后应回到 OSS 设置，实际 ' . $saved['location']);

        Settings::reset();
        check(Settings::get('storage.driver') === 's3', '驱动应已持久化为 s3');
        check(Settings::get('storage.s3.endpoint') === 'https://oss-cn-hangzhou.aliyuncs.com', 'Endpoint 应已持久化');
        check(Settings::get('storage.s3.bucket') === 'yunxutai-test', 'Bucket 应已持久化');
        check(Settings::get('storage.s3.region') === 'cn-hangzhou', 'Region 应已持久化');
        check(Settings::get('storage.s3.access_key') === 'test-access-key', 'Access Key 应已持久化');
        check(Settings::get('storage.s3.secret_key') === 'test-secret-key', 'Secret Key 应已持久化');
        check((string) Settings::get('storage.s3.presign_ttl') === '600', '预签名有效期应已持久化');

        check(ObjectStorage::isEnabled(), '完整配置后对象存储应处于启用状态');
        check(ObjectStorage::objectKey('photo/a.jpg') === 'media/test/photo/a.jpg', '对象键应使用后台配置的前缀，实际 ' . ObjectStorage::objectKey('photo/a.jpg'));

        $page = http('GET', '/admin/oss-settings');
        check($page['status'] === 200, '保存后设置页应可访问');
        check_contains($page['body'], '对象存储已就绪', '页面应显示已就绪状态');
        check_contains($page['body'], '已配置（来自后台设置', '页面应显示凭据来源');
        check(str_contains($page['body'], 'test-secret-key') === false, '页面不得回显 Secret Key');

        $disabled = http('POST', '/admin/oss-settings', $ossPayload([
            '_token' => $token,
            'enabled' => null,
            'access_key' => '',
            'secret_key' => '',
        ]), [], false);
        check($disabled['status'] === 302, '关闭对象存储应重定向，实际 ' . $disabled['status']);

        Settings::reset();
        check(Settings::get('storage.driver') === 'local', '关闭后驱动应回退为 local');
        check(ObjectStorage::isEnabled() === false, '关闭后对象存储应不可用');
        check(Settings::get('storage.s3.bucket') === 'yunxutai-test', '关闭后连接参数应保留，便于再次启用');
    } finally {
        $cleanupOssSettings();
        logout();
    }
});
