<?php
/** @var array<string,mixed> $tx */
/** @var bool $isDemoAllowed */
/** @var string|null $wechatQrSvg */
?>
<div class="shell" style="padding:2.5rem 0;max-width:38rem;">
    <div class="card">
        <p class="eyebrow">云叙台 · 收银台</p>
        <h1 style="margin-top:0;">确认支付</h1>
        <p class="small muted">交易单号：<code><?= e((string) $tx['trade_no']) ?></code></p>
        <p>业务类型：<strong><?= e((string) $tx['biz_type']) ?></strong></p>
        <p>应付金额：<strong style="font-size:1.4rem;"><?= e(format_price((int) $tx['amount_cents'])) ?></strong></p>
        <p>当前状态：<span class="chip"><?= e((string) $tx['status']) ?></span></p>

        <?php if ($tx['status'] === 'paid'): ?>
            <div class="notice-card"><p style="margin:0;">该订单已支付完成并即时生效。</p></div>
        <?php elseif ($isDemoAllowed): ?>
            <div class="notice-card" style="margin:1rem 0;">
                <p style="margin:0;">当前处于本地 / 测试模式（<code>PAYMENT_DRIVER=demo</code>），点击下方按钮可模拟支付网关回调核销并立即开通权益。</p>
            </div>
            <form method="post" action="<?= e(url('/billing/pay/' . (string) $tx['trade_no'] . '/confirm-demo')) ?>">
                <?= csrf_field() ?>
                <button class="button button--wide" type="submit">模拟支付成功并开通权益</button>
            </form>
        <?php elseif (!empty($wechatQrSvg)): ?>
            <div class="notice-card" style="margin:1rem 0;text-align:center;">
                <p style="margin:0 0 0.7rem;">请使用微信扫一扫下方二维码完成支付，支付成功后页面会自动核销并开通权益。</p>
                <div style="display:inline-block;padding:10px;border:1px solid var(--line);border-radius:var(--radius);background:#fff;">
                    <?= $wechatQrSvg ?>
                </div>
                <p class="small muted" style="margin:0.8rem 0 0;">二维码有效期 30 分钟；若已支付请刷新本页查看状态。</p>
            </div>
            <p><a class="button button--small" href="<?= e(url('/billing/pay/' . (string) $tx['trade_no'])) ?>">刷新支付状态</a></p>
        <?php else: ?>
            <p class="small muted">请使用已配置的微信支付或支付宝通道完成扫码/拉起支付，支付结果将通过签名回调自动核销。</p>
        <?php endif; ?>

        <p style="margin-top:1.2rem;"><a class="text-link" href="<?= e(url('/billing')) ?>">返回存储配额与账单中心</a></p>
    </div>
</div>
