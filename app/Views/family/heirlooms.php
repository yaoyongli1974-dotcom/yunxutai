<?php
/** @var array<string,mixed> $family */
/** @var list<array<string,mixed>> $heirlooms */
/** @var list<array<string,mixed>> $archives */
/** @var bool $canUpload */
/** @var bool $canEdit */
$familyId = (int) $family['id'];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">数字器物馆</p>
            <h1><?= e((string) $family['name']) ?> · 传家宝与老物件</h1>
        </div>
        <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId)) ?>">返回家族空间</a>
    </div>

    <div class="notice-card" style="margin-bottom:1.25rem;">
        <p>为家族里的勋章、怀表、旧书画、手稿、家训牌匾等实物建立数字档案：记下它的年代、材质、流传经过与当前保管人，让物件背后的故事代代不断档。</p>
    </div>

    <?php if ($canUpload): ?>
    <section class="card" style="margin-bottom:1.5rem;">
        <h2>登记一件传家宝 / 老物件</h2>
        <form class="form" method="post" action="<?= e(url('/families/' . $familyId . '/heirlooms')) ?>">
            <?= csrf_field() ?>
            <div class="grid grid--2">
                <label class="field">
                    <span>器物名称</span>
                    <input type="text" name="name" required maxlength="180" placeholder="如：爷爷 1956 年劳模奖章 / 祖传红木印盒">
                </label>
                <label class="field">
                    <span>年代</span>
                    <input type="text" name="era_label" maxlength="80" placeholder="如：1950 年代 / 清末民初">
                </label>
            </div>
            <div class="grid grid--3">
                <label class="field">
                    <span>材质</span>
                    <input type="text" name="material" maxlength="100" placeholder="如：铜质、宣纸、樟木">
                </label>
                <label class="field">
                    <span>尺寸/品相</span>
                    <input type="text" name="dimensions" maxlength="100" placeholder="如：直径 4.5cm，品相完好">
                </label>
                <label class="field">
                    <span>当前保管人</span>
                    <input type="text" name="current_custodian" maxlength="120" placeholder="如：大伯家中 / 长孙保管">
                </label>
            </div>
            <div class="grid grid--2">
                <label class="field">
                    <span>关联影像档案（选填，可关联多角度照片档案）</span>
                    <select name="archive_id">
                        <option value="0">暂不关联</option>
                        <?php foreach ($archives as $ar): ?>
                            <option value="<?= (int) $ar['id'] ?>">#<?= (int) $ar['id'] ?> · <?= e((string) $ar['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    <span>可见范围</span>
                    <select name="privacy">
                        <option value="family">家族成员可见</option>
                        <option value="private">仅自己与管理员可见</option>
                        <option value="public">公开家族可见</option>
                    </select>
                </label>
            </div>
            <label class="field">
                <span>流传经过（谁传给谁、何时获赠）</span>
                <textarea name="provenance" rows="2" maxlength="2000"></textarea>
            </label>
            <label class="field">
                <span>器物背后的故事</span>
                <textarea name="story" rows="4" maxlength="4000"></textarea>
            </label>
            <button class="button button--small" type="submit">收入器物馆</button>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($heirlooms === []): ?>
        <div class="empty"><p>家族器物馆暂未登记老物件。</p></div>
    <?php else: ?>
        <div class="grid grid--2">
        <?php foreach ($heirlooms as $h): ?>
            <article class="card">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:0.5rem;">
                    <div>
                        <h3 style="margin-bottom:0.2rem;"><?= e((string) $h['name']) ?></h3>
                        <p class="small muted">
                            <?= !empty($h['era_label']) ? e((string) $h['era_label']) . ' · ' : '' ?>
                            <?= !empty($h['material']) ? e((string) $h['material']) . ' · ' : '' ?>
                            <?= !empty($h['dimensions']) ? e((string) $h['dimensions']) : '' ?>
                        </p>
                    </div>
                    <span class="chip"><?= e((string) $h['privacy']) ?></span>
                </div>
                <?php if (!empty($h['current_custodian'])): ?>
                    <p class="small" style="margin-top:0.5rem;"><strong>当前保管人：</strong><?= e((string) $h['current_custodian']) ?></p>
                <?php endif; ?>
                <?php if (!empty($h['provenance'])): ?>
                    <p class="small" style="margin-top:0.35rem;"><strong>流传经过：</strong><?= nl2br(e((string) $h['provenance'])) ?></p>
                <?php endif; ?>
                <?php if (!empty($h['story'])): ?>
                    <p class="small" style="margin-top:0.35rem;line-height:1.75;"><?= nl2br(e((string) $h['story'])) ?></p>
                <?php endif; ?>
                <div style="margin-top:0.75rem;display:flex;gap:0.6rem;align-items:center;flex-wrap:wrap;">
                    <?php if (!empty($h['archive_id'])): ?>
                        <a class="text-link small" href="<?= e(url('/archives/' . (int) $h['archive_id'])) ?>">查看关联影像档案：<?= e((string) ($h['archive_title'] ?? ('#' . (int) $h['archive_id']))) ?></a>
                    <?php endif; ?>
                    <?php if ($canEdit): ?>
                        <form method="post" action="<?= e(url('/families/' . $familyId . '/heirlooms/' . (int) $h['id'] . '/archive')) ?>" style="margin-left:auto;">
                            <?= csrf_field() ?>
                            <button class="button button--small button--ghost" type="submit">归档</button>
                        </form>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
