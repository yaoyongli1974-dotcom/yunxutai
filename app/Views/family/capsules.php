<?php
/** @var array<string,mixed> $family */
/** @var list<array<string,mixed>> $capsules */
/** @var bool $isMember */
/** @var int $currentUserId */
$familyId = (int) $family['id'];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">代际寄语</p>
            <h1><?= e((string) $family['name']) ?> · 时间胶囊</h1>
        </div>
        <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId)) ?>">返回家族空间</a>
    </div>

    <div class="notice-card" style="margin-bottom:1.25rem;">
        <p>写给未来某一天的一封家书或嘱托：在到达设定的开启日期之前，信件正文将保持封存，不向任何访客或家人提前展示；到期后自动拆封留存于家族记忆中。</p>
    </div>

    <?php if ($isMember): ?>
    <section class="card" style="margin-bottom:1.5rem;">
        <h2>封存一封时间胶囊</h2>
        <form class="form" method="post" action="<?= e(url('/families/' . $familyId . '/capsules')) ?>">
            <?= csrf_field() ?>
            <div class="grid grid--3">
                <label class="field">
                    <span>信件标题</span>
                    <input type="text" name="title" required maxlength="180" placeholder="如：写给五年后清明节的孩子们">
                </label>
                <label class="field">
                    <span>致谁</span>
                    <input type="text" name="recipient_label" required maxlength="120" placeholder="如：给二十岁的孙女 / 给全体家人">
                </label>
                <label class="field">
                    <span>约定开启日期（公历）</span>
                    <input type="date" name="unlock_date" required value="<?= e(date('Y-m-d', strtotime('+1 year'))) ?>">
                </label>
            </div>
            <label class="field">
                <span>信件正文（到期前严格封存）</span>
                <textarea name="content" rows="6" required maxlength="8000" placeholder="把现在想对未来的家人说的话慢慢写下来…"></textarea>
            </label>
            <button class="button button--small" type="submit">封存时间胶囊</button>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($capsules === []): ?>
        <div class="empty"><p>家族暂无封存或已开启的时间胶囊。</p></div>
    <?php else: ?>
        <div class="grid grid--2">
        <?php foreach ($capsules as $c): ?>
            <?php $isUnlocked = (string) $c['status'] === 'unlocked'; ?>
            <article class="card" style="<?= $isUnlocked ? 'border-color:#5d6f55;' : 'border-style:dashed;' ?>">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:0.5rem;">
                    <div>
                        <h3 style="margin-bottom:0.2rem;"><?= e((string) $c['title']) ?></h3>
                        <p class="small muted">致 <?= e((string) $c['recipient_label']) ?> · 寄信人：<?= e((string) $c['sender_name']) ?></p>
                    </div>
                    <span class="chip"><?= $isUnlocked ? '已拆封' : ('还有 ' . (int) $c['days_left'] . ' 天') ?></span>
                </div>
                <p class="small muted" style="margin-top:0.4rem;">
                    开启日期：<?= e(substr((string) $c['unlock_at'], 0, 10)) ?>
                    <?= !empty($c['unlock_lunar_label']) ? '（' . e((string) $c['unlock_lunar_label']) . '）' : '' ?>
                </p>
                <?php if ($isUnlocked): ?>
                    <div class="prose" id="capsule-body-<?= (int) $c['id'] ?>" style="margin-top:0.75rem;padding:0.8rem;background:#fbf8f1;border-radius:3px;">
                        <p><?= nl2br(e((string) $c['content'])) ?></p>
                    </div>
                    <p style="margin-top:0.5rem;">
                        <button type="button" class="button button--small button--ghost" data-tts-btn data-tts-target="#capsule-body-<?= (int) $c['id'] ?>" aria-pressed="false">语音朗读</button>
                    </p>
                <?php else: ?>
                    <p class="small muted" style="margin-top:0.75rem;">🔒 信件正文已封存，到达开启日后自动向家人展现。</p>
                    <?php if ((int) $c['sender_user_id'] === $currentUserId): ?>
                        <form method="post" action="<?= e(url('/families/' . $familyId . '/capsules/' . (int) $c['id'] . '/revoke')) ?>" style="margin-top:0.6rem;">
                            <?= csrf_field() ?>
                            <button class="button button--small button--ghost" type="submit">撤回封存</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
