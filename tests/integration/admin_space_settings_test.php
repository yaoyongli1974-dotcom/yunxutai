<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Settings;
use App\Services\StorageQuotaService;

/**
 * 后台「空间容量设置」集成测试：
 * 1. 普通用户禁止访问，管理员可读取；
 * 2. 非法容量输入返回 422；
 * 3. 基础容量与套餐容量保存后，个人纪念馆空间、家族档案库配额即时生效。
 */

$cleanupSpaceSettings = static function (): void {
    Db::query("DELETE FROM platform_settings WHERE name LIKE 'quota.%'");
    Settings::reset();
};

$spacePayload = static function (array $overrides = []): array {
    return array_merge([
        'default_user_mb' => '512',
        'default_family_mb' => '4096',
        'plan_free_user_mb' => '512',
        'plan_free_family_mb' => '4096',
        'plan_family_plus_user_mb' => '6144',
        'plan_family_plus_family_mb' => '12288',
        'plan_heritage_pro_user_mb' => '24576',
        'plan_heritage_pro_family_mb' => '61440',
    ], $overrides);
};

test('space-settings-1：权限校验、页面渲染与非法容量拦截', function () use ($cleanupSpaceSettings, $spacePayload): void {
    try {
        login('demo@example.com', 'Demo@123456');
        $forbidden = http('GET', '/admin/space-settings', null, [], false);
        check($forbidden['status'] === 403, '普通用户访问空间容量设置应返回 403，实际 ' . $forbidden['status']);

        login('admin@example.com', 'TestAdmin@123');
        $page = http('GET', '/admin/space-settings');
        check($page['status'] === 200, '管理员访问空间容量设置应返回 200，实际 ' . $page['status']);
        check_contains($page['body'], '空间容量设置', '应展示页面标题');
        check_contains($page['body'], '一、基础免费容量', '应展示基础容量分组');
        check_contains($page['body'], '二、不同套餐的空间容量', '应展示套餐容量分组');
        check_contains($page['body'], 'name="default_user_mb"', '应展示纪念馆空间基础容量输入');
        check_contains($page['body'], 'name="default_family_mb"', '应展示家族档案库基础容量输入');
        check_contains($page['body'], 'name="plan_family_plus_user_mb"', '应展示套餐个人容量输入');
        check_contains($page['body'], 'name="plan_family_plus_family_mb"', '应展示套餐家族容量输入');
        check_contains($page['body'], '家族记忆扩展包', '应展示套餐名称');

        $token = csrf_token('/admin/space-settings');
        $bad = http('POST', '/admin/space-settings', $spacePayload([
            '_token' => $token,
            'default_user_mb' => '',
            'default_family_mb' => 'abc',
            'plan_family_plus_user_mb' => '0',
        ]), [], false);
        check($bad['status'] === 422, '非法容量应返回 422，实际 ' . $bad['status']);
        check_contains($bad['body'], '须填写整数 MB', '应提示整数 MB 格式');
        check_contains($bad['body'], '须在 1–1048576 MB 之间', '应提示容量范围');
    } finally {
        $cleanupSpaceSettings();
        logout();
    }
});

test('space-settings-2：保存后基础容量与套餐容量即时生效', function () use ($cleanupSpaceSettings, $spacePayload): void {
    try {
        login('admin@example.com', 'TestAdmin@123');
        $token = csrf_token('/admin/space-settings');
        $saved = http('POST', '/admin/space-settings', $spacePayload(['_token' => $token]), [], false);
        check($saved['status'] === 302, '保存空间容量应重定向，实际 ' . $saved['status']);
        check(str_contains($saved['location'], '/admin/space-settings'), '保存后应回到空间容量设置，实际 ' . $saved['location']);

        Settings::reset();
        check(Settings::get('quota.default_user_bytes') === '536870912', '纪念馆空间基础容量应已持久化');
        check(Settings::get('quota.default_family_bytes') === '4294967296', '家族档案库基础容量应已持久化');
        check(Settings::get('quota.plans.family_plus.quota_bytes') === '6442450944', '套餐个人容量应已持久化');

        check(StorageQuotaService::defaultQuotaBytes('user') === 536870912, '个人基础容量应为 512 MB');
        check(StorageQuotaService::defaultQuotaBytes('family') === 4294967296, '家族基础容量应为 4 GB');

        // 即使历史配额行仍记录旧额度，免费空间也必须按后台新基础容量计算。
        $userQuota = StorageQuotaService::getQuota('user', 2);
        check((int) $userQuota['quota_bytes'] === 536870912, '免费个人空间应即时使用新基础容量，实际 ' . $userQuota['quota_bytes']);
        $familyQuota = StorageQuotaService::getQuota('family', 19);
        check((int) $familyQuota['quota_bytes'] === 4294967296, '免费家族档案库应即时使用新基础容量，实际 ' . $familyQuota['quota_bytes']);

        $plans = StorageQuotaService::plans();
        check((int) $plans['free']['quota_bytes'] === 536870912, '免费套餐个人容量应生效');
        check((int) $plans['free']['family_quota_bytes'] === 4294967296, '免费套餐家族容量应生效');
        check((int) $plans['family_plus']['quota_bytes'] === 6442450944, '付费套餐个人容量应生效');
        check((int) $plans['family_plus']['family_quota_bytes'] === 12884901888, '付费套餐家族容量应生效');

        $billing = http('GET', '/billing');
        check($billing['status'] === 200, '配额中心应可访问，实际 ' . $billing['status']);
        check_contains($billing['body'], '512 MB', '配额中心应显示新的个人基础容量');
        check_contains($billing['body'], '纪念馆空间 6 GB', '套餐说明应显示新的个人套餐容量');
        check_contains($billing['body'], '家族档案库 12 GB', '套餐说明应显示新的家族套餐容量');
    } finally {
        $cleanupSpaceSettings();
        logout();
    }
});
