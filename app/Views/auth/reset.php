<?php $minLen = max(8, min(32, (int) ($passwordMin ?? 10))); ?>
<section class="auth-shell">
    <div class="auth-card">
        <p class="eyebrow">账号找回</p>
        <?php if (empty($valid)): ?>
            <h1>重置链接已失效</h1>
            <p class="auth-card__lead">该密码重置链接无效、已过期或已被使用。请重新发起密码重置申请。</p>
            <p style="margin-top:1.4rem;">
                <a class="button button--wide" href="<?= e(url('/forgot-password')) ?>">重新申请重置链接</a>
            </p>
            <p class="auth-card__foot"><a href="<?= e(url('/login')) ?>">返回登录</a></p>
        <?php else: ?>
            <h1>设置新密码</h1>
            <p class="auth-card__lead">请为你的账号设置一个新的强密码。重置完成后，所有旧登录凭证将自动失效。</p>

            <?php if (!empty($errors['form'])): ?>
                <div class="form-error" role="alert" style="margin-bottom:1.2rem;">
                    <p><?= e($errors['form']) ?></p>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('/reset-password/' . (string) $token)) ?>" class="form">
                <?= csrf_field() ?>
                <label class="field">
                    <span>新密码</span>
                    <input type="password" name="password" minlength="<?= $minLen ?>" maxlength="72" autocomplete="new-password" required>
                    <small class="field__hint">至少 <?= $minLen ?> 位，需包含字母和数字。</small>
                    <?php if (!empty($errors['password'])): ?><small class="field__error"><?= e($errors['password']) ?></small><?php endif; ?>
                </label>
                <label class="field">
                    <span>确认新密码</span>
                    <input type="password" name="password_confirmation" minlength="<?= $minLen ?>" maxlength="72" autocomplete="new-password" required>
                    <?php if (!empty($errors['password_confirmation'])): ?><small class="field__error"><?= e($errors['password_confirmation']) ?></small><?php endif; ?>
                </label>
                <button class="button button--wide" type="submit">确认修改密码</button>
            </form>

            <p class="auth-card__foot"><a href="<?= e(url('/login')) ?>">返回登录</a></p>
        <?php endif; ?>
    </div>
</section>
