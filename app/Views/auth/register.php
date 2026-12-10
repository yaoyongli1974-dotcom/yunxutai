<?php
$flags = $authFlags ?? [];
$registerEnabled = (bool) ($registerEnabled ?? true);
$minLen = max(8, min(32, (int) ($passwordMin ?? 10)));
$phoneLoginEnabled = (bool) ($flags['phoneLoginEnabled'] ?? true);
$wechatQrEnabled = (bool) ($flags['wechatQrEnabled'] ?? true);
?>
<section class="auth-shell auth-shell--split">
    <div class="auth-intro" aria-hidden="true">
        <p class="eyebrow">开始纪念</p>
        <h2>把来路，留给后来的人</h2>
        <p class="auth-intro__lead">一座纪念馆，收拢生平、影像与亲友的留言。多年以后，仍能按姓名找到。</p>
        <?php if ($registerEnabled): ?>
            <ol class="auth-intro__steps">
                <li><span>壹</span><strong>创建账号</strong><small>只需称呼与邮箱，不公开。</small></li>
                <li><span>贰</span><strong>建立纪念馆</strong><small>填写生平，上传老照片。</small></li>
                <li><span>叁</span><strong>邀请家人</strong><small>一起补充、订正与留言。</small></li>
            </ol>
        <?php else: ?>
            <p class="auth-intro__lead">平台当前暂停开放邮箱注册；已有账号可直接登录。</p>
        <?php endif; ?>
        <span class="seal seal--plain">叙</span>
    </div>
    <div class="auth-card">
        <p class="eyebrow">开始纪念</p>
        <h1>创建账号</h1>
        <?php if (!$registerEnabled): ?>
            <p class="auth-card__lead">平台当前已暂停开放邮箱新用户注册。</p>
            <?php if (!empty($errors['form'])): ?>
                <div class="form-error" role="alert" style="margin-bottom:1.2rem;">
                    <p><?= e($errors['form']) ?></p>
                </div>
            <?php endif; ?>
            <div style="display:flex;flex-direction:column;gap:0.7rem;margin-top:1.2rem;">
                <a class="button button--wide" href="<?= e(url('/login')) ?>">前往登录</a>
                <?php if ($wechatQrEnabled): ?>
                    <a class="button button--ghost button--wide" href="<?= e(url('/login/wechat')) ?>">微信扫码登录</a>
                <?php endif; ?>
                <?php if ($phoneLoginEnabled): ?>
                    <a class="button button--ghost button--wide" href="<?= e(url('/login/phone')) ?>">手机号验证码登录</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <p class="auth-card__lead">一个账号可以创建或参与多座纪念馆。创建一座纪念馆是免费的。</p>

            <?php if (!empty($errors['form'])): ?>
                <div class="form-error" role="alert" style="margin-bottom:1.2rem;">
                    <p><?= e($errors['form']) ?></p>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('/register')) ?>" class="form">
                <?= csrf_field() ?>
                <label class="field">
                    <span>你的称呼（将显示在祭奠与留言旁）</span>
                    <input type="text" name="display_name" value="<?= e($old['display_name'] ?? '') ?>" maxlength="40" autocomplete="name" required>
                    <?php if (!empty($errors['display_name'])): ?><small class="field__error"><?= e($errors['display_name']) ?></small><?php endif; ?>
                </label>
                <label class="field">
                    <span>邮箱（用于登录，不公开）</span>
                    <input type="email" name="email" value="<?= e($old['email'] ?? '') ?>" maxlength="190" autocomplete="email" required>
                    <?php if (!empty($errors['email'])): ?><small class="field__error"><?= e($errors['email']) ?></small><?php endif; ?>
                </label>
                <label class="field">
                    <span>密码</span>
                    <input type="password" name="password" minlength="<?= $minLen ?>" maxlength="72" autocomplete="new-password" required>
                    <small class="field__hint">至少 <?= $minLen ?> 位，需包含字母和数字。</small>
                    <?php if (!empty($errors['password'])): ?><small class="field__error"><?= e($errors['password']) ?></small><?php endif; ?>
                </label>
                <label class="field">
                    <span>确认密码</span>
                    <input type="password" name="password_confirmation" minlength="<?= $minLen ?>" maxlength="72" autocomplete="new-password" required>
                    <?php if (!empty($errors['password_confirmation'])): ?><small class="field__error"><?= e($errors['password_confirmation']) ?></small><?php endif; ?>
                </label>
                <label class="field">
                    <span>验证：<?= (int) ($captcha['a'] ?? 0) ?> + <?= (int) ($captcha['b'] ?? 0) ?> = ?</span>
                    <input type="text" name="captcha" inputmode="numeric" autocomplete="off" required aria-label="验证码">
                    <?php if (!empty($errors['captcha'])): ?><small class="field__error"><?= e($errors['captcha']) ?></small><?php endif; ?>
                </label>
                <div>
                    <label class="checkbox">
                        <input type="checkbox" name="terms" value="1" <?= !empty($old['terms']) ? 'checked' : '' ?>>
                        <span>我已阅读并同意<a href="<?= e(url('/terms')) ?>" target="_blank" rel="noopener">服务条款</a>与<a href="<?= e(url('/privacy')) ?>" target="_blank" rel="noopener">隐私说明</a></span>
                    </label>
                    <?php if (!empty($errors['terms'])): ?><small class="field__error"><?= e($errors['terms']) ?></small><?php endif; ?>
                </div>
                <button class="button button--wide" type="submit">创建账号</button>
                <p class="field__hint" style="text-align:center;margin:0;">创建即视为你确认：你将在平台上祭奠的逝者确已离去，并有权以亲属身份整理这些资料。</p>
            </form>

            <p class="auth-card__foot">已有账号？<a href="<?= e(url('/login')) ?>">登录</a></p>
        <?php endif; ?>
    </div>
</section>
