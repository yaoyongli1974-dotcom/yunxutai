<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\View;
use App\Services\StorageQuotaService;

/**
 * 管理后台 · 空间容量设置。
 *
 * 统一维护纪念馆空间（个人）与家族档案库的基础免费容量，以及各套餐下两类空间的容量。
 * 写入 platform_settings 后由 StorageQuotaService 实时读取，购买、续费与上传拦截同步生效。
 */
final class SpaceSettingsController
{
    /** 基础免费容量字段：表单名 => [配置键, 空间类型] */
    private const BASE_FIELDS = [
        'default_user_mb' => ['key' => 'quota.default_user_bytes', 'label' => '纪念馆空间基础容量'],
        'default_family_mb' => ['key' => 'quota.default_family_bytes', 'label' => '家族档案库基础容量'],
    ];

    private const MAX_MB = 1048576; // 单空间上限 1 TB，防止误填超大数值。

    public function index(Request $request): Response
    {
        $this->guard();

        return View::render('admin/space-settings', array_merge($this->viewData(), [
            'errors' => [],
            'old' => [],
        ]));
    }

    public function save(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $post = $request->post;
        $errors = [];
        $old = [];
        $bytes = [];

        foreach (self::BASE_FIELDS as $field => ['key' => $key, 'label' => $label]) {
            $mb = $this->parseMb($post[$field] ?? null, $label, $field, $errors, $old);
            if ($mb !== null) {
                $bytes[$key] = $mb * 1048576;
            }
        }

        foreach (StorageQuotaService::plans() as $slug => $plan) {
            $slug = (string) $slug;
            // 免费额度由基础容量统一维护，套餐表只编辑付费套餐，避免两处口径不一致。
            if ($slug === 'free' || (int) ($plan['price_cents'] ?? 0) <= 0) {
                continue;
            }
            $name = (string) ($plan['name'] ?? $slug);
            foreach (['user' => 'quota_bytes', 'family' => 'family_quota_bytes'] as $type => $configField) {
                $field = 'plan_' . $slug . '_' . $type . '_mb';
                $label = $name . ' · ' . ($type === 'family' ? '家族档案库' : '纪念馆空间') . '容量';
                $mb = $this->parseMb($post[$field] ?? null, $label, $field, $errors, $old);
                if ($mb !== null) {
                    $bytes['quota.plans.' . $slug . '.' . $configField] = $mb * 1048576;
                }
            }
        }

        if ($errors !== []) {
            return View::render('admin/space-settings', array_merge($this->viewData(), [
                'errors' => $errors,
                'old' => $old,
            ]), 'layout', 422);
        }

        // 免费套餐与基础免费容量保持同一口径，降级/初始化都使用同一数值。
        $bytes['quota.plans.free.quota_bytes'] = $bytes['quota.default_user_bytes'];
        $bytes['quota.plans.free.family_quota_bytes'] = $bytes['quota.default_family_bytes'];

        foreach ($bytes as $key => $value) {
            Settings::set($key, (string) $value);
        }

        // 历史免费空间同步新基础容量；付费套餐按当前套餐配置在读取时生效。
        try {
            Db::query(
                "UPDATE storage_quotas SET quota_bytes = ? WHERE owner_type = 'user' AND plan_slug = 'free'",
                [$bytes['quota.default_user_bytes']]
            );
            Db::query(
                "UPDATE storage_quotas SET quota_bytes = ? WHERE owner_type = 'family' AND plan_slug = 'free'",
                [$bytes['quota.default_family_bytes']]
            );
        } catch (\Throwable $e) {
            // 配额表未就绪时不阻断设置保存，后续新空间仍按新基础容量初始化。
            error_log('space settings quota backfill failed: ' . $e->getMessage());
        }

        Audit::log('admin.space_settings_updated', 'platform_settings', null, [
            'fields' => array_keys($bytes),
        ]);
        Flash::success('空间容量已保存，新容量即时生效。');

        return Response::redirect('/admin/space-settings');
    }

    /**
     * 解析后台输入的 MB 数值；非法时写入 errors/old 并返回 null。
     *
     * @param array<string,string> $errors
     * @param array<string,string> $old
     */
    private function parseMb(mixed $raw, string $label, string $field, array &$errors, array &$old): ?int
    {
        $value = trim((string) ($raw ?? ''));
        $old[$field] = $value;

        if ($value === '' || preg_match('/^\d+$/', $value) !== 1) {
            $errors[$field] = $label . '须填写整数 MB。';
            return null;
        }
        $mb = (int) $value;
        if ($mb < 1 || $mb > self::MAX_MB) {
            $errors[$field] = $label . '须在 1–' . self::MAX_MB . ' MB 之间。';
            return null;
        }

        return $mb;
    }

    /**
     * @return array<string,mixed>
     */
    private function viewData(): array
    {
        $plans = [];
        foreach (StorageQuotaService::plans() as $slug => $plan) {
            if ((int) ($plan['price_cents'] ?? 0) <= 0) {
                continue;
            }
            $plans[] = [
                'slug' => (string) $slug,
                'name' => (string) ($plan['name'] ?? $slug),
                'user_mb' => (int) round(((int) ($plan['quota_bytes'] ?? 0)) / 1048576),
                'family_mb' => (int) round(((int) ($plan['family_quota_bytes'] ?? $plan['quota_bytes'] ?? 0)) / 1048576),
                'price_cents' => (int) ($plan['price_cents'] ?? 0),
                'duration_days' => (int) ($plan['duration_days'] ?? 0),
            ];
        }

        return [
            'title' => '空间容量设置',
            'noindex' => true,
            'active' => 'space-settings',
            'cfg' => [
                'default_user_mb' => (int) round(StorageQuotaService::defaultQuotaBytes('user') / 1048576),
                'default_family_mb' => (int) round(StorageQuotaService::defaultQuotaBytes('family') / 1048576),
            ],
            'plans' => $plans,
        ];
    }

    private function guard(): void
    {
        if (!Auth::isAdmin()) {
            throw new HttpException(403, '无权访问');
        }
    }
}
