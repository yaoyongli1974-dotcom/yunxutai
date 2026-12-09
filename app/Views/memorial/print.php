<style>
.book-shell { max-width: 48rem; margin: 2rem auto 4rem; }
.book-toolbar {
    display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem;
    padding: 0.9rem 1.2rem; margin-bottom: 1.5rem;
    background: var(--paper-card); border: 1px solid var(--line);
}
.book-cover {
    background: var(--paper-card); border: 1px solid var(--line-strong);
    padding: 3.2rem 2.4rem; text-align: center; margin-bottom: 2rem;
}
.book-cover__qr { width: 120px; height: 120px; margin: 1.4rem auto 0.6rem; padding: 0.35rem; background: #fff; border: 1px solid var(--line); }
.book-cover__qr svg { width: 100%; height: 100%; display: block; }
.book-section { background: var(--paper-card); border: 1px solid var(--line); padding: 2rem 2.2rem; margin-bottom: 1.5rem; }
.book-section h2 { margin-top: 0; border-bottom: 1px solid var(--line); padding-bottom: 0.5rem; }
.book-photos { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1rem; }
.book-photos figure { margin: 0; }
.book-photos img { width: 100%; height: auto; display: block; border: 1px solid var(--line); }
.book-photos figcaption { font-size: 0.82rem; color: var(--muted); margin-top: 0.35rem; }
@media print {
    .book-toolbar { display: none !important; }
    .book-shell { max-width: 100%; margin: 0; }
    .book-cover { page-break-after: always; border: 1px solid #aaa; }
    .book-section { border: 0; padding: 0.8rem 0; page-break-inside: avoid; }
}
</style>
<article class="shell book-shell">
    <div class="book-toolbar">
        <div>
            <strong>可打印纪念册</strong>
            <span class="muted small"> · 点击右侧按钮即可直接打印或另存为 PDF 成册</span>
        </div>
        <div style="display:flex;gap:0.6rem;flex-wrap:wrap;">
            <button class="button button--small" type="button" data-print-trigger>打印 / 另存为 PDF</button>
            <a class="button button--small button--ghost" href="<?= e(url('/m/' . $memorial['slug'] . '/poster')) ?>">纪念码海报</a>
            <a class="button button--small button--ghost" href="<?= e(url('/m/' . $memorial['slug'])) ?>">返回纪念馆</a>
        </div>
    </div>

    <header class="book-cover">
        <p class="eyebrow">云叙台 · 纪念册</p>
        <h1 style="font-size:2.2rem;margin:0.4rem 0;"><?= e((string) $memorial['title']) ?></h1>
        <p style="font-size:1.15rem;margin:0.2rem 0;"><?= e((string) $memorial['full_name']) ?></p>
        <?php if (life_dates($memorial) !== ''): ?>
            <p class="muted"><?= e(life_dates($memorial)) ?></p>
        <?php endif; ?>
        <?php if (!empty($memorial['birth_place']) || !empty($memorial['death_place'])): ?>
            <p class="small muted">
                <?php if (!empty($memorial['birth_place'])): ?>出生地：<?= e((string) $memorial['birth_place']) ?><?php endif; ?>
                <?php if (!empty($memorial['birth_place']) && !empty($memorial['death_place'])): ?> · <?php endif; ?>
                <?php if (!empty($memorial['death_place'])): ?>安葬地：<?= e((string) $memorial['death_place']) ?><?php endif; ?>
            </p>
        <?php endif; ?>
        <?php if (!empty($memorial['summary'])): ?>
            <p style="max-width:30rem;margin:1rem auto 0;color:var(--ink-soft);"><?= e((string) $memorial['summary']) ?></p>
        <?php endif; ?>
        <div class="book-cover__qr"><?= $qrSvg ?></div>
        <p class="small muted">扫码访问线上纪念馆 · 印制日期 <?= e(date('Y-m-d')) ?></p>
    </header>

    <?php if (!empty($memorial['bio'])): ?>
        <section class="book-section">
            <h2>生平简介</h2>
            <div class="prose"><?= nl2br(e((string) $memorial['bio'])) ?></div>
        </section>
    <?php endif; ?>

    <?php if ($lifeEvents !== []): ?>
        <section class="book-section">
            <h2>生平年表</h2>
            <ul style="list-style:none;padding:0;margin:0;">
                <?php foreach ($lifeEvents as $ev): ?>
                    <li style="padding:0.6rem 0;border-bottom:1px dashed var(--line);">
                        <strong><?= e((string) ($ev['event_date'] ?: ($ev['year_label'] ?? ''))) ?> · <?= e((string) $ev['title']) ?></strong>
                        <?php if (!empty($ev['description'])): ?>
                            <p class="small" style="margin:0.3rem 0 0;"><?= nl2br(e((string) $ev['description'])) ?></p>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($photos !== []): ?>
        <section class="book-section">
            <h2>精选影像（<?= count($photos) ?>）</h2>
            <div class="book-photos">
                <?php foreach ($photos as $photo): ?>
                    <figure>
                        <img src="<?= e(url('/media/' . (int) $photo['id'])) ?>" alt="<?= e((string) ($photo['caption'] ?: $photo['original_name'])) ?>">
                        <?php if (!empty($photo['caption'])): ?>
                            <figcaption><?= e((string) $photo['caption']) ?></figcaption>
                        <?php endif; ?>
                    </figure>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($articles !== []): ?>
        <section class="book-section">
            <h2>纪念文章（<?= count($articles) ?>）</h2>
            <?php foreach ($articles as $article): ?>
                <div style="padding:0.9rem 0;border-bottom:1px solid var(--line);">
                    <h3 style="margin:0 0 0.25rem;"><?= e((string) $article['title']) ?></h3>
                    <p class="small muted" style="margin:0 0 0.6rem;">
                        <?= e((string) ($article['author_name'] ?: '亲友')) ?>
                        <?php if (!empty($article['published_at'])): ?> · <?= e(format_date((string) $article['published_at'])) ?><?php endif; ?>
                    </p>
                    <div class="prose"><?= nl2br(e((string) $article['content'])) ?></div>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($messages !== []): ?>
        <section class="book-section">
            <h2>亲友留言（<?= count($messages) ?>）</h2>
            <?php foreach ($messages as $msg): ?>
                <div style="padding:0.7rem 0;border-bottom:1px dashed var(--line);">
                    <p style="margin:0 0 0.3rem;"><strong><?= e((string) $msg['author_name']) ?></strong> <span class="small muted">· <?= e(format_date((string) $msg['created_at'])) ?></span></p>
                    <p class="small" style="margin:0;"><?= nl2br(e((string) $msg['content'])) ?></p>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</article>
