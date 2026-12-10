<?php
/**
 * 管理后台 · 空间容量设置。
 *
 * @var array<string,mixed> $cfg
 * @var array<string,mixed> $old
 * @var array<string,string> $errors
 * @var list<array<string,mixed>> $plans
 */

use App\Core\Csrf;

$val = static function (string $key, string $fallback = '') use ($old, $cfg): string {
    if (array_key_exists($key, $old)) {
        return (string) ($old[$key] ?? '');
    }
    return (string) ($cfg[$key] ?? $fallback);
};
$planVal = static function (array $plan, string $type) use ($old): string {
    $field = 'plan_' . (string) $plan['slug'] . '_' . $type . '_mb';
    if (array_key_exists($field, $old)) {
        return (string) ($old[$field] ?? '');
    }
    return (string) ($plan[$type . '_mb'] ?? '');
};
$err = static fn (string $key): string => isset($errors[$key]) ? '<p class="field__error">' . e((string) $errors[$key]) . '</p>' : '';
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'space-settings']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">系统设置</p>
                    <h1>空间容量设置</h1>
                    <p class="muted small">分别设置纪念馆空间与家族档案库的免费基础容量，以及不同套餐下两类空间的容量。保存后新开通空间、续费与上传容量校验即时生效。</p>
                </div>
                <a class="button button--small button--ghost" href="<?= e(url('/billing')) ?>">查看配额中心</a>
            </div>

            <?php if (($errors ?? []) !== []): ?>
                <div class="admin-alert admin-alert--error">
                    <ul>
                        <?php foreach (($errors ?? []) as $message): ?>
                            <li><?= e($message) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('/admin/space-settings')) ?>" novalidate>
                <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">

                <div class="admin-panel">
                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">一、基础免费容量</legend>
                        <p class="muted small">所有未购买套餐的用户与家族默认获得此容量。修改后对现有免费空间同样生效。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">纪念馆空间基础容量（MB）</span>
                                <input type="number" name="default_user_mb" min="1" max="1048576" step="1" inputmode="numeric" value="<?= e($val('default_user_mb')) ?>" required>
                                <span class="field__hint muted small">个人纪念馆内照片、音视频与文档共用的基础空间，1 GB = 1024 MB。</span>
                                <?= $err('default_user_mb') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">家族档案库基础容量（MB）</span>
                                <input type="number" name="default_family_mb" min="1" max="1048576" step="1" inputmode="numeric" value="<?= e($val('default_family_mb')) ?>" required>
                                <span class="field__hint muted small">每个家族档案库的免费基础空间，按档案文件实际占用统计。</span>
                                <?= $err('default_family_mb') ?>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset class="field admin-subpanel" style="margin-top:1.2rem;">
                        <legend class="field__label">二、不同套餐的空间容量</legend>
                        <p class="muted small">套餐价格与时长保持现有配置；此处仅调整购买、续费后获得的纪念馆空间与家族档案库容量。已过期套餐按基础免费容量计算。</p>

                        <div style="overflow-x:auto;margin-top:0.8rem;">
                            <table class="table" style="width:100%;min-width:640px;">
                                <thead>
                                    <tr>
                                        <th scope="col">套餐</th>
                                        <th scope="col">纪念馆空间（MB）</th>
                                        <th scope="col">家族档案库（MB）</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($plans as $plan): ?>
                                        <tr>
                                            <td>
                                                <strong><?= e((string) $plan['name']) ?></strong>
                                                <div class="muted small"><?= e((string) $plan['slug']) ?><?= (int) $plan['price_cents'] === 0 ? ' · 免费' : ' · ' . e(number_format((int) $plan['price_cents'] / 100, 2)) . ' 元' ?><?= (int) $plan['duration_days'] > 0 ? ' / ' . (int) $plan['duration_days'] . ' 天' : '' ?></div>
                                            </td>
                                            <td>
                                                <label class="field" style="margin:0;">
                                                    <span class="field__label" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);"><?= e((string) $plan['name']) ?>纪念馆空间容量</span>
                                                    <input type="number" name="plan_<?= e((string) $plan['slug']) ?>_user_mb" min="1" max="1048576" step="1" inputmode="numeric" value="<?= e($planVal($plan, 'user')) ?>" required>
                                                    <?= $err('plan_' . (string) $plan['slug'] . '_user_mb') ?>
                                                </label>
                                            </td>
                                            <td>
                                                <label class="field" style="margin:0;">
                                                    <span class="field__label" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);"><?= e((string) $plan['name']) ?>家族档案库容量</span>
                                                    <input type="number" name="plan_<?= e((string) $plan['slug']) ?>_family_mb" min="1" max="1048576" step="1" inputmode="numeric" value="<?= e($planVal($plan, 'family')) ?>" required>
                                                    <?= $err('plan_' . (string) $plan['slug'] . '_family_mb') ?>
                                                </label>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </fieldset>

                    <div class="admin-actions" style="margin-top:1.2rem;display:flex;gap:0.6rem;align-items:center;">
                        <button type="submit" class="button">保存容量设置</button>
                        <a class="button button--ghost" href="<?= e(url('/admin')) ?>">返回后台首页</a>
                    </div>
                </div>
            </form>
        </div>
    </div>
</section>
