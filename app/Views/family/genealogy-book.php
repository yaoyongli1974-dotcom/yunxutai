<?php
/** @var array<string,mixed> $book */
$family = $book['family'];
$familyId = (int) $family['id'];
$generations = $book['generations'];
$persons = $book['persons'];
$branches = $book['branches'];
$personRelations = $book['personRelations'];
$events = $book['events'];
?>
<style>
.genealogy-book { max-width: 50rem; margin: 2rem auto 4rem; }
.gbook-toolbar {
    display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; flex-wrap: wrap;
    padding: 0.9rem 1.2rem; margin-bottom: 1.5rem; background: var(--paper-card); border: 1px solid var(--line);
}
.gbook-cover {
    background: var(--paper-card); border: 2px solid var(--line-strong);
    padding: 3.5rem 2.5rem; text-align: center; margin-bottom: 2rem;
}
.gbook-section {
    background: var(--paper-card); border: 1px solid var(--line);
    padding: 2rem 2.2rem; margin-bottom: 1.5rem;
}
.gbook-section h2 { margin-top: 0; border-bottom: 1px solid var(--line); padding-bottom: 0.5rem; }
.gbook-gen-block { margin-bottom: 1.4rem; border-left: 3px solid var(--accent); padding-left: 1rem; }
.gbook-bio { padding: 0.9rem 0; border-bottom: 1px dashed var(--line); }
.gbook-bio:last-child { border-bottom: 0; }
@media print {
    .gbook-toolbar { display: none !important; }
    .genealogy-book { max-width: 100%; margin: 0; }
    .gbook-cover { page-break-after: always; }
    .gbook-section { border: 0; padding: 0.6rem 0; }
    .gbook-bio { page-break-inside: avoid; }
}
</style>
<article class="shell genealogy-book">
    <div class="gbook-toolbar no-print">
        <div>
            <strong>整族可印刷《家族世谱》</strong>
            <span class="small muted"> · 收录 <?= count($persons) ?> 位族人、<?= count($generations) ?> 个世代、<?= count($events) ?> 条大事</span>
        </div>
        <div style="display:flex;gap:0.6rem;flex-wrap:wrap;">
            <button type="button" class="button button--small" data-print-trigger>打印 / 另存为 PDF 世谱</button>
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId . '/genealogy')) ?>">返回谱系图</a>
        </div>
    </div>

    <header class="gbook-cover">
        <p class="eyebrow">云叙台 · 电子世谱印本</p>
        <h1 style="font-size:2.3rem;margin:0.5rem 0;"><?= e((string) $family['name']) ?>世谱</h1>
        <?php if (!empty($family['description'])): ?>
            <p class="muted" style="max-width:34rem;margin:0.8rem auto;line-height:1.8;"><?= e((string) $family['description']) ?></p>
        <?php endif; ?>
        <p class="small muted" style="margin-top:2rem;">
            载录人物 <?= count($persons) ?> 人 · 跨 <?= count($generations) ?> 世 · 支系 <?= max(1, count($branches)) ?> 支<br>
            编纂印制日期：<?= e((string) $book['printedAt']) ?>
        </p>
    </header>

    <?php if ($branches !== []): ?>
    <section class="gbook-section">
        <h2>一、支系源流目录</h2>
        <ul>
            <?php foreach ($branches as $b): ?>
                <li><strong><?= e((string) $b['name']) ?></strong><?php if (!empty($b['description'])): ?> <span class="small muted">— <?= e((string) $b['description']) ?></span><?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <section class="gbook-section">
        <h2><?= $branches !== [] ? '二' : '一' ?>、世系分代总表</h2>
        <?php if ($generations === []): ?>
            <p class="muted">家族暂未录入人物资料。</p>
        <?php else: ?>
            <?php foreach ($generations as $gen => $members): ?>
                <div class="gbook-gen-block">
                    <h3 style="margin:0 0 0.4rem;">第 <?= (int) $gen ?> 世（<?= count($members) ?> 人）</h3>
                    <ul style="margin:0;padding-left:1.1rem;">
                        <?php foreach ($members as $m): ?>
                            <li style="margin-bottom:0.35rem;">
                                <strong><?= e((string) $m['name']) ?></strong>
                                <span class="small muted">（<?= e((string) $m['branch_name']) ?>）</span>
                                <?php if (!empty($m['birth_date']) || !empty($m['death_date'])): ?>
                                    <span class="small muted"> · <?= e((string) ($m['birth_date'] ?: '?')) ?> — <?= e((string) ($m['death_date'] ?: '今')) ?></span>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="gbook-section">
        <h2><?= $branches !== [] ? '三' : '二' ?>、家族人物小传</h2>
        <?php foreach ($persons as $p): ?>
            <?php $pid = (int) $p['id']; ?>
            <div class="gbook-bio">
                <h3 style="margin:0 0 0.25rem;">
                    <?= e((string) $p['name']) ?>
                    <span class="small muted" style="font-weight:normal;"> · 第 <?= (int) $p['book_generation'] ?> 世 · <?= e((string) $p['branch_name']) ?></span>
                </h3>
                <p class="small muted" style="margin:0 0 0.4rem;">
                    <?php if (!empty($p['birth_date'])): ?>生于 <?= e((string) $p['birth_date']) ?><?= !empty($p['birth_lunar']) ? '（' . e((string) $p['birth_lunar']) . '）' : '' ?><?php endif; ?>
                    <?php if (!empty($p['birth_place'])): ?> · <?= e((string) $p['birth_place']) ?><?php endif; ?>
                    <?php if (!empty($p['death_date'])): ?> · 卒于 <?= e((string) $p['death_date']) ?><?= !empty($p['death_lunar']) ? '（' . e((string) $p['death_lunar']) . '）' : '' ?><?php endif; ?>
                    <?php if (!empty($p['death_place'])): ?> · 安葬/离世地：<?= e((string) $p['death_place']) ?><?php endif; ?>
                </p>
                <?php if (!empty($personRelations[$pid])): ?>
                    <p class="small" style="margin:0 0 0.4rem;">世系关系：<?= e(implode('；', array_unique($personRelations[$pid]))) ?></p>
                <?php endif; ?>
                <?php if (!empty($p['biography'])): ?>
                    <p style="margin:0;white-space:pre-line;line-height:1.8;"><?= e((string) $p['biography']) ?></p>
                <?php endif; ?>
                <?php if (!empty($p['memorial_slug'])): ?>
                    <p class="small muted" style="margin:0.35rem 0 0;">线上纪念馆：/m/<?= e((string) $p['memorial_slug']) ?></p>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>

    <?php if ($events !== []): ?>
    <section class="gbook-section">
        <h2><?= $branches !== [] ? '四' : '三' ?>、家族大事年表</h2>
        <ul style="list-style:none;padding:0;margin:0;">
            <?php foreach ($events as $ev): ?>
                <li style="padding:0.5rem 0;border-bottom:1px dashed var(--line);">
                    <strong><?= e((string) $ev['event_date']) ?></strong> · <?= e((string) $ev['title']) ?>
                    <?php if (!empty($ev['location'])): ?><span class="small muted">（<?= e((string) $ev['location']) ?>）</span><?php endif; ?>
                    <?php if (!empty($ev['description'])): ?><p class="small" style="margin:0.25rem 0 0;"><?= e((string) $ev['description']) ?></p><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
</article>
