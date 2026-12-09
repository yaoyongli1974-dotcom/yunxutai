<?php $resetEnabled = (bool) ($resetEnabled ?? true); ?>
<section class="auth-shell">
    <div class="auth-card">
        <p class="eyebrow">账号找回</p>
        <h1>重置密码</h1>
        <?php if (!$resetEnabled): ?>
            <p class="auth-card__lead">平台当前已关闭自助找回密码功能，如需找回账号请联系平台管理员。</p>
            <?php if (!empty($errors['form'])): ?>
                <div class="form-error" role="alert" style="margin-bottom:1.2rem;">
                    <p><?= e($errors['form']) ?></p>
                </div>
            <?php endif; ?>
            <p class="auth-card__foot"><a href="<?= e(url('/login')) ?>">返回登录</a></p>
        <?php else: ?>
            <p class="auth-card__lead">输入你注册时使用的邮箱，我们会向该邮箱发送一次性重置链接（30 分钟内有效）。</p>

            <?php if (!empty($errors['form'])): ?>
                <div class="form-error" role="alert" style="margin-bottom:1.2rem;">
                    <p><?= e($errors['form']) ?></p>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('/forgot-password')) ?>" class="form">
                <?= csrf_field() ?>
                <label class="field">
                    <span>注册邮箱</span>
                    <input type="email" name="email" value="<?= e($old['email'] ?? '') ?>" maxlength="190" autocomplete="email" required>
                    <?php if (!empty($errors['email'])): ?><small class="field__error"><?= e($errors['email']) ?></small><?php endif; ?>
                </label>
                <label class="field">
                    <span>验证：<?= (int) $captcha['a'] ?> + <?= (int) $captcha['b'] ?> = ?</span>
                    <input type="text" name="captcha" inputmode="numeric" autocomplete="off" required aria-label="验证码">
                    <?php if (!empty($errors['captcha'])): ?><small class="field__error"><?= e($errors['captcha']) ?></small><?php endif; ?>
                </label>
                <button class="button button--wide" type="submit">发送重置链接</button>
                <p class="field__hint" style="text-align:center;margin:0;">为保护账号隐私，系统不会提示某个邮箱是否已注册。</p>
            </form>

            <p class="auth-card__foot">记起密码了？<a href="<?= e(url('/login')) ?>">返回登录</a></p>
        <?php endif; ?>
    </div>
</section>
