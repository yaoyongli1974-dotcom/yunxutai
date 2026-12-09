<?php
$flags = $authFlags ?? [];
$phoneLoginEnabled = (bool) ($phoneLoginEnabled ?? true);
$phoneAutoRegister = (bool) ($phoneAutoRegister ?? true);
$wechatQrEnabled = (bool) ($flags['wechatQrEnabled'] ?? true);
$emailRegisterEnabled = (bool) ($flags['emailRegisterEnabled'] ?? true);

$footLinks = [];
if ($wechatQrEnabled) {
    $footLinks[] = '<a href="' . e(url('/login/wechat')) . '">微信扫码登录</a>';
}
$footLinks[] = '<a href="' . e(url('/login')) . '">改用邮箱密码登录</a>';
if ($emailRegisterEnabled) {
    $footLinks[] = '<a href="' . e(url('/register')) . '">邮箱注册</a>';
}
?>
<section class="auth-shell">
    <div class="auth-card">
        <p class="eyebrow">快捷免密登录</p>
        <h1>手机号验证码登录</h1>
        <?php if (!$phoneLoginEnabled): ?>
            <p class="auth-card__lead">平台当前已关闭手机号短信验证码登录，请改用其他登录方式。</p>
            <?php if (!empty($errors['form'])): ?>
                <div class="form-error" role="alert" style="margin-bottom:1.2rem;">
                    <p><?= e($errors['form']) ?></p>
                </div>
            <?php endif; ?>
            <p style="margin-top:1.2rem;">
                <a class="button button--wide" href="<?= e(url('/login')) ?>">返回登录</a>
            </p>
        <?php else: ?>
            <p class="auth-card__lead">
                <?= $phoneAutoRegister
                    ? '适合长辈与亲友快速登录；未注册的手机号验证后将自动开通账号。'
                    : '仅限已绑定手机号的现有账号登录（当前未开放手机号自动注册）。' ?>
            </p>

            <?php if (!empty($errors['form'])): ?>
                <div class="form-error" role="alert" style="margin-bottom:1.2rem;">
                    <p><?= e($errors['form']) ?></p>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('/login/phone/send')) ?>" class="form" style="margin-bottom:1.2rem;">
                <?= csrf_field() ?>
                <input type="hidden" name="next" value="<?= e($next ?? '/dashboard') ?>">
                <label class="field">
                    <span>手机号码（中国大陆 11 位）</span>
                    <input type="tel" name="phone" value="<?= e($old['phone'] ?? '') ?>" placeholder="例如 13800001234" autocomplete="tel" required>
                </label>
                <button class="button button--ghost button--wide" type="submit"><?= !empty($codeSent) ? '重新发送验证码' : '获取短信验证码' ?></button>
            </form>

            <form method="post" action="<?= e(url('/login/phone/verify')) ?>" class="form">
                <?= csrf_field() ?>
                <input type="hidden" name="next" value="<?= e($next ?? '/dashboard') ?>">
                <input type="hidden" name="phone" value="<?= e($old['phone'] ?? '') ?>">
                <label class="field">
                    <span>6 位短信验证码</span>
                    <input type="text" name="code" inputmode="numeric" maxlength="6" pattern="\d{6}" placeholder="输入 6 位验证码" required>
                </label>
                <button class="button button--wide" type="submit">验证并登录</button>
            </form>
        <?php endif; ?>

        <p class="auth-card__foot"><?= implode(' · ', $footLinks) ?></p>
    </div>
</section>
