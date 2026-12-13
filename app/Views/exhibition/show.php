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
    <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
        <div><p class="eyebrow">数字展馆</p><h1><?= e($exhibition['title']) ?></h1></div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <button type="button" class="button button--small" data-exhibition-slideshow-btn>全屏沉浸式轮播</button>
            <button type="button" class="button button--small button--ghost" data-bgm-toggle aria-pressed="false">播放舒缓轻音乐</button>
            <a class="button button--ghost button--small" href="<?= e(url('/families/'.$familyId.'/exhibitions')) ?>">返回列表</a>
        </div>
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
        <h2>编辑展览信息</h2>
        <form class="form card" method="post" action="<?= e(url('/exhibitions/' . (int) $exhibition['id'] . '/edit')) ?>">
            <?= csrf_field() ?>
            <div class="field"><label>展览标题</label><input name="title" required maxlength="180" value="<?= e((string) $exhibition['title']) ?>"></div>
            <div class="field"><label>展览简介</label><textarea name="description" rows="3" maxlength="4000"><?= e((string) ($exhibition['description'] ?? '')) ?></textarea></div>
            <div class="grid grid--2">
                <div class="field"><label>访问范围</label>
                    <select name="privacy">
                        <?php foreach (['private' => '私密', 'family' => '家族内', 'public' => '公开'] as $pv => $pl): ?>
                            <option value="<?= e($pv) ?>"<?= ($exhibition['privacy'] ?? '') === $pv ? ' selected' : '' ?>><?= e($pl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field"><label>封面档案（选填）</label>
                    <select name="cover_archive_id">
                        <option value="0">不设封面</option>
                        <?php foreach ($archives as $archive): ?>
                            <option value="<?= (int) $archive['id'] ?>"<?= (int) ($exhibition['cover_archive_id'] ?? 0) === (int) $archive['id'] ? ' selected' : '' ?>><?= e($archive['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <button class="button button--small" type="submit">保存展览信息</button>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($canEdit): ?>
    <section class="section section--tight">
        <h2>展馆视觉主题与背景音乐</h2>
        <form class="form card" method="post" action="<?= e(url('/exhibitions/' . (int) $exhibition['id'] . '/theme')) ?>">
            <?= csrf_field() ?>
            <?php $curTheme = \App\Core\Theme::normalize((string) ($exhibition['theme'] ?? 'ink')); ?>
            <div class="manage-grid">
                <?php foreach (\App\Core\Theme::all() as $tKey => $tMeta): ?>
                    <label class="manage-option<?= $curTheme === $tKey ? ' manage-option--active' : '' ?>" style="cursor:pointer;">
                        <input type="radio" name="theme" value="<?= e($tKey) ?>"<?= $curTheme === $tKey ? ' checked' : '' ?>>
                        <strong><?= e($tMeta['label']) ?></strong>
                        <span class="small muted"><?= e($tMeta['desc']) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <label class="checkbox" style="margin-top:0.5rem;">
                <input type="checkbox" name="bgm_enabled" value="1"<?= !empty($exhibition['bgm_enabled']) ? ' checked' : '' ?>>
                <span>观展与轮播时展示舒缓轻音乐开关</span>
            </label>
            <button class="button button--small" type="submit">保存展馆主题</button>
        </form>
    </section>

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
            <?php if (!empty($item['caption'])): ?>
            <p class="muted small"><?= e((string) $item['caption']) ?></p>
            <?php endif; ?>
            <?php if ($canEdit): ?>
            <p class="small muted">栏目：<?= e($item['section']) ?> · 排序：<?= (int) $item['sort_order'] ?></p>
            <details>
                <summary class="small">编辑展品</summary>
                <form class="form" method="post" action="<?= e(url('/exhibitions/' . (int) $exhibition['id'] . '/items/' . (int) $item['id'] . '/edit')) ?>">
                    <?= csrf_field() ?>
                    <div class="grid grid--2">
                        <div class="field"><label>栏目</label><input name="section" maxlength="80" value="<?= e((string) $item['section']) ?>"></div>
                        <div class="field"><label>排序（数字越小越靠前）</label><input type="number" name="sort_order" min="0" value="<?= (int) $item['sort_order'] ?>"></div>
                    </div>
                    <div class="field"><label>展品说明</label><input name="caption" maxlength="255" value="<?= e((string) ($item['caption'] ?? '')) ?>" placeholder="选填，一句话说明这件藏品的意义"></div>
                    <button class="button button--small" type="submit">保存展品</button>
                </form>
                <form method="post" action="<?= e(url('/exhibitions/' . (int) $exhibition['id'] . '/items/' . (int) $item['id'] . '/delete')) ?>" onsubmit="return confirm('从展览中移除该展品？原始资料不会被删除。');">
                    <?= csrf_field() ?>
                    <button class="button button--small button--ghost" type="submit">从展览移除</button>
                </form>
            </details>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </section>
</div>
<?php
$slidesPayload = [];
foreach ($chapters as $idx => $ch) {
    $slidesPayload[] = [
        'title' => (string) ($ch['title'] ?? ''),
        'subtitle' => '第 ' . ($idx + 1) . ' 章' . (!empty($ch['subtitle']) ? ' · ' . (string) $ch['subtitle'] : ''),
        'body' => (string) ($ch['body'] ?? ($ch['narration'] ?? '')),
    ];
}
foreach ($items as $it) {
    $slidesPayload[] = [
        'title' => (string) ($it['label'] ?? ''),
        'subtitle' => '馆藏展品 · ' . (string) ($it['section'] ?? 'default'),
        'body' => (string) ($it['caption'] ?? ''),
    ];
}
?>
<div class="exh-slideshow" data-exhibition-slideshow data-slides="<?= e((string) json_encode($slidesPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>" hidden>
    <div class="exh-slideshow__bar">
        <span data-exh-slide-page>1 / <?= max(1, count($slidesPayload)) ?></span>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <button type="button" class="button button--small button--ghost" data-bgm-toggle aria-pressed="false">播放舒缓轻音乐</button>
            <button type="button" class="button button--small button--ghost" data-exh-prev>上一幕</button>
            <button type="button" class="button button--small button--ghost" data-exh-autoplay>暂停轮播</button>
            <button type="button" class="button button--small button--ghost" data-exh-next>下一幕</button>
            <button type="button" class="button button--small" data-exh-close>退出轮播</button>
        </div>
    </div>
    <div class="exh-slideshow__stage">
        <p class="screen-eyebrow" data-exh-slide-sub></p>
        <h2 class="exh-slideshow__title" data-exh-slide-title></h2>
        <p class="exh-slideshow__body" data-exh-slide-body></p>
    </div>
</div>
<script src="<?= e(asset('js/presentation.js')) ?>" defer></script>
