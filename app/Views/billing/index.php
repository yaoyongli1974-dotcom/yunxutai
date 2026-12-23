<?php
/** @var array<string,mixed> $userQuota */
/** @var list<array<string,mixed>> $families */
/** @var array<int,array<string,mixed>> $familyQuotas */
/** @var array<string,array<string,mixed>> $plans */
/** @var list<array<string,mixed>> $transactions */
/** @var string $paymentDriver */
/** @var bool $commerceEnabled */
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">存储配额与透明账单</p>
            <h1>存储空间与支付中心</h1>
            <?php if (!$commerceEnabled): ?>
                <p class="small muted" style="margin:0;">当前环境未启用在线商业化支付入口；基础纪念、家族记忆与现有存储配额不受影响。</p>
            <?php else: ?>
            <p class="small muted" style="margin:0;">明码标价、无诱导充值；当前支付驱动：<code><?= e($paymentDriver) ?></code>
                <?php if (($paymentDriver ?? '') === 'demo'): ?>
                    <strong>（演示支付：不产生真实资金流，仅用于流程验证）</strong>
                <?php endif; ?>
            </p>
            <?php endif; ?>
        </div>
        <a class="button button--small button--ghost" href="<?= e(url('/account')) ?>">返回账号设置</a>
    </div>

    <?php if ($commerceEnabled): ?>
    <div class="grid grid--2" style="margin-bottom:1.5rem;">
        <section class="card">
            <h2 style="margin-top:0;">我的个人纪念馆空间</h2>
            <p class="small">当前套餐：<strong><?= e((string) $userQuota['plan_name']) ?></strong><?= !empty($userQuota['expires_at']) ? '（有效期至 ' . e((string) $userQuota['expires_at']) . '）' : '' ?></p>
            <p class="small muted">已使用 <?= e(\App\Services\StorageQuotaService::formatBytes((int) $userQuota['used_bytes'])) ?> / 上限 <?= e(\App\Services\StorageQuotaService::formatBytes((int) $userQuota['quota_bytes'])) ?>（<?= (int) $userQuota['percent'] ?>%）</p>
            <div style="height:8px;background:var(--paper-deep);border-radius:4px;overflow:hidden;">
                <div style="height:100%;width:<?= (int) $userQuota['percent'] ?>%;background:var(--accent);"></div>
            </div>
        </section>

        <section class="card">
            <h2 style="margin-top:0;">升级存储扩容套餐</h2>
            <form class="form" method="post" action="<?= e(url('/billing/checkout')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="biz_type" value="storage_plan">
                <label class="field">
                    <span>扩容目标</span>
                    <select name="owner_type">
                        <option value="user">我的个人纪念馆空间</option>
                        <?php if ($families !== []): ?>
                            <option value="family">指定家族数字档案馆</option>
                        <?php endif; ?>
                    </select>
                </label>
                <?php if ($families !== []): ?>
                    <label class="field">
                        <span>选择家族（选“家族数字档案馆”时生效）</span>
                        <select name="family_id">
                            <?php foreach ($families as $fam): ?>
                                <option value="<?= (int) $fam['id'] ?>"><?= e((string) $fam['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <label class="field">
                    <span>选择套餐</span>
                    <select name="plan_slug">
                        <?php foreach ($plans as $slug => $p): ?>
                            <?php if ((int) ($p['price_cents'] ?? 0) > 0): ?>
                                <?php $familyBytes = (int) ($p['family_quota_bytes'] ?? $p['quota_bytes'] ?? 0); ?>
                                <option value="<?= e((string) $slug) ?>"><?= e((string) $p['name']) ?> · <?= e(format_price((int) $p['price_cents'])) ?>（纪念馆空间 <?= e(\App\Services\StorageQuotaService::formatBytes((int) ($p['quota_bytes'] ?? 0))) ?> / 家族档案库 <?= e(\App\Services\StorageQuotaService::formatBytes($familyBytes)) ?>）</option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="button button--small" type="submit">创建订单并前往收银台</button>
            </form>
        </section>
    </div>

    <?php endif; ?>

    <?php if ($familyQuotas !== []): ?>
    <section class="card" style="margin-bottom:1.5rem;">
        <h2>我所在的家族档案库容量</h2>
        <div class="grid grid--3">
            <?php foreach ($families as $fam): ?>
                <?php $fq = $familyQuotas[(int) $fam['id']] ?? null; if ($fq === null) continue; ?>
                <article style="border:1px solid var(--line);padding:0.8rem;border-radius:var(--radius);">
                    <p style="margin:0 0 0.25rem;"><strong><?= e((string) $fam['name']) ?></strong></p>
                    <p class="small muted" style="margin:0;"><?= e((string) $fq['plan_name']) ?> · <?= e(\App\Services\StorageQuotaService::formatBytes((int) $fq['used_bytes'])) ?> / <?= e(\App\Services\StorageQuotaService::formatBytes((int) $fq['quota_bytes'])) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($commerceEnabled): ?>
    <section class="card">
        <h2>支付交易记录</h2>
        <?php if ($transactions === []): ?>
            <p class="muted">暂无在线支付交易记录。</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>交易号</th><th>业务类型</th><th>金额</th><th>渠道</th><th>状态</th><th>操作</th></tr></thead>
                <tbody>
                <?php foreach ($transactions as $tx): ?>
                    <tr>
                        <td><code><?= e((string) $tx['trade_no']) ?></code></td>
                        <td><?= e((string) $tx['biz_type']) ?></td>
                        <td><?= e(format_price((int) $tx['amount_cents'])) ?></td>
                        <td><?= e((string) $tx['provider']) ?></td>
                        <td><?= e((string) $tx['status']) ?></td>
                        <td>
                            <?php if ($tx['status'] === 'pending'): ?>
                                <a class="button button--small" href="<?= e(url('/billing/pay/' . (string) $tx['trade_no'])) ?>">继续支付</a>
                            <?php else: ?>
                                <span class="small muted"><?= e((string) ($tx['paid_at'] ?? '—')) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>
