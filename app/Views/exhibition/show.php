<?php
use App\Core\Auth;
use App\Core\Policy;
/** @var array<string,mixed> $family */
/** @var array<string,mixed> $exhibition */
/** @var list<array<string,mixed>> $items */
/** @var bool $canEdit */
/** @var bool $canPublish */
/** @var list<array<string,mixed>> $archives */
$familyId=(int)$family['id'];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row">
        <div><p class="eyebrow">数字展馆</p><h1><?= e($exhibition['title']) ?></h1></div>
        <a class="button button--ghost button--small" href="<?= e(url('/families/'.$familyId.'/exhibitions')) ?>">返回列表</a>
    </div>
    <p class="muted"><?= e($exhibition['description'] ?? '') ?></p>
    <p class="chip"><?= e($exhibition['status']) ?> · <?= e($exhibition['privacy']) ?></p>

    <?php if ($canPublish): ?>
        <?php if ($exhibition['status'] !== 'published'): ?>
        <form method="post" action="<?= e(url('/exhibitions/'.(int)$exhibition['id'].'/publish')) ?>">
            <?= csrf_field() ?><button class="button button--small" type="submit">发布展馆</button>
        </form>
        <?php else: ?>
        <form method="post" action="<?= e(url('/exhibitions/'.(int)$exhibition['id'].'/offline')) ?>">
            <?= csrf_field() ?><button class="button button--ghost button--small" type="submit">下线展馆</button>
        </form>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($canEdit): ?>
    <section class="section section--tight">
        <h2>新增沉浸式策展章节</h2>
        <form class="form card" method="post" action="<?= e(url('/exhibitions/'.(int)$exhibition['id'].'/chapters')) ?>">
            <?= csrf_field() ?>
            <div class="grid grid--2">
                <div class="field"><label>章节标题</label><input name="title" required maxlength="160" placeholder="如：第一章 · 苏州旧居与求学岁月"></div>
                <div class="field"><label>副标题 / 年代（选填）</label><input name="subtitle" maxlength="200" placeholder="如：1952 — 1966"></div>
            </div>
            <div class="field"><label>章节图文叙事</label><textarea name="body" rows="4" maxlength="5000"></textarea></div>
            <div class="field"><label>语音导览词（选填，供观展者点击语音朗读）</label><textarea name="narration" rows="2" maxlength="2000"></textarea></div>
            <button class="button button--small" type="submit">添加章节</button>
        </form>
    </section>

    <section class="section section--tight">
        <h2>添加档案内容</h2>
        <form class="form" method="post" action="<?= e(url('/exhibitions/'.(int)$exhibition['id'].'/items')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="item_type" value="archive">
            <div class="field"><label>档案</label><select name="item_id">
                <?php foreach ($archives as $archive): ?><option value="<?= (int)$archive['id'] ?>"><?= e($archive['title']) ?></option><?php endforeach; ?>
            </select></div>
            <div class="field"><label>栏目</label><input name="section" value="default"></div>
            <button class="button button--small" type="submit">加入展馆</button>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($canPublish && ($exhibition['status'] ?? '') === 'published'): ?>
    <section class="card" style="margin:1rem 0;">
        <h2>观展分享链接与口令保护</h2>
        <p class="small muted">生成亲友观展链接与二维码展签；可设置访问口令，随时可撤销失效。</p>
        <form class="form" method="post" action="<?= e(url('/exhibitions/'.(int)$exhibition['id'].'/share')) ?>" style="display:flex;gap:0.6rem;flex-wrap:wrap;align-items:flex-end;">
            <?= csrf_field() ?>
            <label class="field" style="margin:0;flex:1;min-width:200px;">
                <span>观展口令（留空则持链接直接观展）</span>
                <input type="text" name="passcode" maxlength="40" placeholder="选填，如 1958 或家族暗号">
            </label>
            <button class="button button--small" type="submit">生成 / 刷新分享链接</button>
        </form>
        <?php if (!empty($exhibition['share_token_hash'])): ?>
            <form method="post" action="<?= e(url('/exhibitions/'.(int)$exhibition['id'].'/share/revoke')) ?>" style="margin-top:0.6rem;">
                <?= csrf_field() ?>
                <button class="button button--small button--ghost" type="submit">撤销当前分享链接</button>
            </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if (!empty($chapters)): ?>
    <section class="section section--tight">
        <h2>策展章节（<?= count($chapters) ?>）</h2>
        <?php foreach ($chapters as $idx => $ch): ?>
            <article class="card" style="margin-bottom:0.85rem;">
                <p class="eyebrow">第 <?= $idx + 1 ?> 章<?= !empty($ch['subtitle']) ? ' · ' . e((string) $ch['subtitle']) : '' ?></p>
                <h3><?= e((string) $ch['title']) ?></h3>
                <?php if (!empty($ch['body'])): ?>
                    <div class="prose" id="exh-ch-<?= $idx ?>"><p><?= nl2br(e((string) $ch['body'])) ?></p></div>
                <?php endif; ?>
                <?php if (!empty($ch['narration'])): ?>
                    <p class="small muted" id="exh-nar-<?= $idx ?>" style="margin-top:0.5rem;">导览词：<?= e((string) $ch['narration']) ?></p>
                    <button type="button" class="button button--small button--ghost" data-tts-btn data-tts-target="#exh-nar-<?= $idx ?>" aria-pressed="false">语音播报导览</button>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <section class="section section--tight">
        <h2>展馆内容</h2>
        <?php if ($items === []): ?><div class="empty"><p>尚未添加内容。</p></div><?php endif; ?>
        <?php foreach ($items as $item): ?>
        <div class="card" style="margin-bottom:.5rem;">
            <p><?= e($item['label']) ?></p>
            <?php if ($canEdit): ?>
            <p class="small muted">栏目：<?= e($item['section']) ?></p>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </section>
</div>
