<?php
/** @var string $token */
/** @var array<string,mixed>|null $qrSession */
/** @var array<string,mixed>|null $user */
?>
<section class="auth-shell">
    <div class="auth-card" style="max-width:28rem;text-align:center;">
        <p class="eyebrow">微信扫码确认</p>
        <?php if ($qrSession === null): ?>
            <h1>二维码已失效</h1>
            <p class="auth-card__lead">该扫码登录二维码已过期或不存在，请在电脑端刷新二维码后重新扫描。</p>
            <a class="button button--ghost" href="<?= e(url('/')) ?>">返回首页</a>
        <?php elseif (in_array((string) $qrSession['status'], ['confirmed', 'consumed'], true)): ?>
            <h1>已完成确认</h1>
            <p class="auth-card__lead">您已确认电脑端登录，请返回电脑页面继续使用云叙台。</p>
            <a class="button" href="<?= e(url('/dashboard')) ?>">前往我的纪念馆</a>
        <?php elseif ((string) $qrSession['status'] === 'cancelled'): ?>
            <h1>已取消本次登录</h1>
            <p class="auth-card__lead">本次扫码登录请求已取消，如需登录请在电脑端刷新二维码。</p>
        <?php elseif ($user === null): ?>
            <h1>请先登录手机端账号</h1>
            <p class="auth-card__lead">手机端登录后即可一键确认电脑端登录（也可先使用手机号验证码快捷登录）。</p>
            <div style="display:flex;flex-direction:column;gap:0.6rem;margin-top:1rem;">
                <a class="button" href="<?= e(url('/login/phone?next=' . rawurlencode('/login/wechat/confirm/' . $token))) ?>">手机号验证码快捷登录</a>
                <a class="button button--ghost" href="<?= e(url('/login?next=' . rawurlencode('/login/wechat/confirm/' . $token))) ?>">使用邮箱密码登录</a>
            </div>
        <?php else: ?>
            <h1>确认登录电脑端云叙台</h1>
            <p class="auth-card__lead">当前手机端已登录账号：<strong><?= e((string) $user['display_name']) ?></strong></p>
            <form method="post" action="<?= e(url('/login/wechat/confirm/' . $token)) ?>" style="display:flex;gap:0.75rem;justify-content:center;flex-wrap:wrap;margin-top:1rem;">
                <?= csrf_field() ?>
                <button class="button" type="submit" name="action" value="confirm">确认登录电脑端</button>
                <button class="button button--ghost" type="submit" name="action" value="cancel">取消</button>
            </form>
        <?php endif; ?>
    </div>
</section>
