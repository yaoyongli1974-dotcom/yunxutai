<?php
/** @var array<string,mixed>|null $qr */
/** @var bool|null $qrEnabled */
/** @var string $next */
/** @var bool $oauthConfigured */
/** @var bool $demoAllowed */
$isEnabled = (bool) ($qrEnabled ?? ($qr !== null));
$footLinks = ['<a href="' . e(url('/login')) . '">邮箱密码登录</a>'];
if ((bool) ($phoneLoginEnabled ?? true)) {
    $footLinks[] = '<a href="' . e(url('/login/phone')) . '">手机号验证码登录</a>';
}
if ((bool) ($registerEnabled ?? true)) {
    $footLinks[] = '<a href="' . e(url('/register')) . '">注册账号</a>';
}
?>
<?php if (!$isEnabled || !is_array($qr)): ?>
<section class="auth-shell">
    <div class="auth-card" style="max-width:32rem;text-align:center;">
        <p class="eyebrow">免密快捷登录</p>
        <h1>微信扫码登录</h1>
        <p class="auth-card__lead">平台当前已关闭微信扫码登录，请改用其他登录方式。</p>
        <p style="margin-top:1.2rem;">
            <a class="button button--wide" href="<?= e(url('/login')) ?>">返回登录</a>
        </p>
        <p class="auth-card__foot" style="margin-bottom:0;"><?= implode(' · ', $footLinks) ?></p>
    </div>
</section>
<?php else: ?>
<?php $token = (string) $qr['token']; ?>
<section class="auth-shell">
    <div class="auth-card" style="max-width:32rem;text-align:center;"
         data-wechat-qr-box
         data-status-url="<?= e(url('/login/wechat/status/' . $token)) ?>"
         data-consume-url="<?= e(url('/login/wechat/consume/' . $token)) ?>"
         data-create-url="<?= e(url('/login/wechat/create')) ?>"
         data-demo-url="<?= e(url('/login/wechat/demo-confirm/' . $token)) ?>"
         data-csrf="<?= e(\App\Core\Csrf::token()) ?>"
         data-next="<?= e($next) ?>"
         data-expires-in="<?= (int) $qr['expires_in'] ?>">
        <p class="eyebrow">免密快捷登录</p>
        <h1>微信扫码登录</h1>
        <p class="auth-card__lead">使用手机微信或“云叙台”微信小程序扫描下方二维码，确认后即可安全登录电脑端。</p>

        <div data-qr-svg style="width:220px;height:220px;margin:1.25rem auto;padding:0.65rem;background:#fff;border:1px solid var(--line);"><?= $qr['qr_svg'] ?></div>

        <p data-qr-status style="font-weight:600;margin:0.5rem 0 0.25rem;" role="status" aria-live="polite">请使用微信或“云叙台”微信小程序扫码</p>
        <p class="small muted" data-qr-countdown style="margin:0 0 1rem;">二维码有效期剩余 <?= (int) $qr['expires_in'] ?> 秒</p>

        <div style="display:flex;gap:0.6rem;justify-content:center;flex-wrap:wrap;margin-bottom:1rem;">
            <button type="button" class="button button--small" data-qr-refresh>刷新二维码</button>
            <?php if (!empty($oauthConfigured)): ?>
                <a class="button button--small button--ghost" href="<?= e(url('/login/wechat/oauth?next=' . rawurlencode($next))) ?>">微信开放平台官方扫码</a>
            <?php endif; ?>
            <?php if (!empty($oaOauthConfigured)): ?>
                <a class="button button--small button--ghost" href="<?= e(url('/login/wechat/oa?next=' . rawurlencode($next))) ?>">公众号授权登录（<?= e((string) ($oaName ?? '微信内打开')) ?>）</a>
            <?php endif; ?>
            <?php if (!empty($demoAllowed)): ?>
                <button type="button" class="button button--small button--ghost" data-qr-demo>模拟微信扫码确认（本地测试）</button>
            <?php endif; ?>
        </div>

        <p class="small muted" style="word-break:break-all;margin:0 0 1rem;">
            手机端可直接访问确认页：<a class="text-link" href="<?= e(url('/login/wechat/confirm/' . $token)) ?>">打开扫码确认页</a>
        </p>

        <p class="auth-card__foot" style="margin-bottom:0;"><?= implode(' · ', $footLinks) ?></p>
    </div>
</section>
<script src="<?= e(asset('js/wechat-qr.js')) ?>" defer></script>
<?php endif; ?>
