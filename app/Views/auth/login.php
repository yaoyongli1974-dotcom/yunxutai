<?php
$flags = $authFlags ?? [];
$emailLoginEnabled = (bool) ($flags['emailLoginEnabled'] ?? true);
$wechatQrEnabled = (bool) ($flags['wechatQrEnabled'] ?? true);
$phoneLoginEnabled = (bool) ($flags['phoneLoginEnabled'] ?? true);
$emailRegisterEnabled = (bool) ($flags['emailRegisterEnabled'] ?? true);
$passwordResetEnabled = (bool) ($flags['passwordResetEnabled'] ?? true);

$footLinks = [];
if ($wechatQrEnabled) {
    $footLinks[] = '<a href="' . e(url('/login/wechat')) . '">微信扫码登录</a>';
}
if ($phoneLoginEnabled) {
    $footLinks[] = '<a href="' . e(url('/login/phone')) . '">手机号验证码登录</a>';
}
if ($emailRegisterEnabled) {
    $footLinks[] = '还没有账号？<a href="' . e(url('/register')) . '">创建一个</a>';
}
if ($passwordResetEnabled) {
    $footLinks[] = '<a href="' . e(url('/forgot-password')) . '">忘记密码？</a>';
}
?>
<section class="auth-shell auth-shell--split">
    <div class="auth-intro" aria-hidden="true">
        <p class="eyebrow">云叙台</p>
        <h2>回来看看，他们还在那里</h2>
        <p class="auth-intro__lead">纪念馆、留言与祭奠记录都留在原处；家人也许正等你一起补充一段旧事。</p>
        <blockquote class="auth-intro__quote">记取来时路，安放未尽言。</blockquote>
        <span class="seal seal--plain">叙</span>
    </div>
    <div class="auth-card">
        <p class="eyebrow">欢迎回来</p>
        <h1>登录</h1>
        <p class="auth-card__lead">登录后可以管理纪念馆、祭奠与留言。</p>

        <?php if (!$emailLoginEnabled): ?>
            <div class="notice" style="margin-bottom:1.2rem;">
                <p>当前已关闭普通用户邮箱密码登录（管理员仍可通过此表单登录后台）；普通用户请使用下方的其他登录方式。</p>
            </div>
        <?php endif; ?>

        <?php if (!empty($errors['form'])): ?>
            <div class="form-error" role="alert" style="margin-bottom:1.2rem;">
                <p><?= e($errors['form']) ?></p>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('/login')) ?>" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="next" value="<?= e($next ?? '') ?>">
            <label class="field">
                <span>邮箱</span>
                <input type="email" name="email" value="<?= e($old['email'] ?? '') ?>" autocomplete="email" required>
                <?php if (!empty($errors['email'])): ?><small class="field__error"><?= e($errors['email']) ?></small><?php endif; ?>
            </label>
            <label class="field">
                <span>密码</span>
                <input type="password" name="password" autocomplete="current-password" required>
                <?php if (!empty($errors['password'])): ?><small class="field__error"><?= e($errors['password']) ?></small><?php endif; ?>
            </label>
            <button class="button button--wide" type="submit">登录</button>
            <p class="field__hint" style="text-align:center;margin:0;">连续出错会暂停几分钟，请留意邮箱大小写。</p>
        </form>

        <?php if ($footLinks !== []): ?>
            <p class="auth-card__foot"><?= implode(' · ', $footLinks) ?></p>
        <?php endif; ?>
    </div>
    <p class="auth-side">登录会话由 Cookie 维持，详见<a href="<?= e(url('/privacy')) ?>">隐私与数据保护</a>。</p>
</section>
