<section class="shell" style="max-width:46rem;padding:2.5rem 0;">
    <?php if ($gathering === null): ?>
        <div class="card">
            <p class="eyebrow">线上追思会</p>
            <h1>追思会链接无效</h1>
            <p class="muted">该追思会链接无效或已失效，请联系家属确认。</p>
            <a class="button button--ghost" href="<?= e(url('/')) ?>">返回首页</a>
        </div>
    <?php else: ?>
        <header class="page-head" style="padding-top:0;">
            <p class="eyebrow">线上同步追思会 · <?= e((string) $gathering['deceased_name']) ?></p>
            <h1><?= e((string) $gathering['title']) ?></h1>
            <?php if (!empty($gathering['description'])): ?>
                <p class="page-head__meta"><?= nl2br(e((string) $gathering['description'])) ?></p>
            <?php endif; ?>
            <p class="small muted">
                状态：<strong><?= $gathering['status'] === 'active' ? '进行中' : '已结束并归档' ?></strong>
                <?php if (!empty($gathering['starts_at'])): ?> · 开始：<?= e(format_datetime((string) $gathering['starts_at'])) ?><?php endif; ?>
                <?php if (!empty($gathering['ends_at'])): ?> · 截止：<?= e(format_datetime((string) $gathering['ends_at'])) ?><?php endif; ?>
            </p>
            <p style="margin-top:0.75rem;">
                <a class="button button--small button--ghost" href="<?= e(url('/gathering/' . (string) $token . '/screen')) ?>">打开现场大屏投屏模式</a>
            </p>
        </header>

        <?php if ($gathering['status'] === 'active'): ?>
            <section class="card" style="margin-bottom:2rem;">
                <h2 style="margin-top:0;">线上签到与悼念</h2>
                <?php if (!empty($errors['form'])): ?>
                    <div class="form-error" role="alert"><p><?= e($errors['form']) ?></p></div>
                <?php endif; ?>
                <form class="form" method="post" action="<?= e(url('/gathering/' . (string) $token)) ?>">
                    <?= csrf_field() ?>
                    <label class="field">
                        <span>您的称呼</span>
                        <input type="text" name="attendee_name" value="<?= e((string) ($old['attendee_name'] ?? (auth_user()['display_name'] ?? ''))) ?>" maxlength="80" required>
                    </label>
                    <label class="field">
                        <span>与逝者关系（选填）</span>
                        <input type="text" name="relation" value="<?= e((string) ($old['relation'] ?? '')) ?>" maxlength="80" placeholder="例如：外孙、挚友、同事">
                    </label>
                    <label class="field">
                        <span>祭奠仪式</span>
                        <select name="tribute_type">
                            <option value="flower">献一束白菊</option>
                            <option value="candle">点一盏心灯</option>
                            <option value="incense">敬一炷清香</option>
                            <option value="bow">静默三鞠躬</option>
                        </select>
                    </label>
                    <label class="field">
                        <span>悼词与寄语（选填，2000 字以内）</span>
                        <textarea name="eulogy" rows="4" maxlength="2000" placeholder="写下想送别的话……"><?= e((string) ($old['eulogy'] ?? '')) ?></textarea>
                    </label>
                    <label class="field">
                        <span>验证：<?= (int) $captcha['a'] ?> + <?= (int) $captcha['b'] ?> = ?</span>
                        <input type="text" name="captcha" inputmode="numeric" autocomplete="off" required>
                        <?php if (!empty($errors['captcha'])): ?><small class="field__error"><?= e($errors['captcha']) ?></small><?php endif; ?>
                    </label>
                    <button class="button" type="submit">签到并致哀</button>
                </form>
            </section>
        <?php endif; ?>

        <section>
            <h2>亲友签到簿（<?= count($entries) ?>）</h2>
            <?php if ($entries === []): ?>
                <p class="muted">还没有亲友签到。</p>
            <?php else: ?>
                <?php foreach ($entries as $entry): ?>
                    <article class="msg-card" style="margin-bottom:0.8rem;">
                        <p class="msg-card__head">
                            <strong><?= e((string) $entry['attendee_name']) ?><?php if (!empty($entry['relation'])): ?>（<?= e((string) $entry['relation']) ?>）<?php endif; ?></strong>
                            <span><?= e(tribute_label((string) $entry['tribute_type'])) ?> · <?= e(format_datetime((string) $entry['created_at'])) ?></span>
                        </p>
                        <?php if (!empty($entry['eulogy'])): ?>
                            <p class="msg-card__content"><?= nl2br(e((string) $entry['eulogy'])) ?></p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</section>
