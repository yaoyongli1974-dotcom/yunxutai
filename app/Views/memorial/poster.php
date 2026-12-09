<style>
.poster-shell { max-width: 34rem; margin: 2.5rem auto; }
.poster-card {
    background: var(--paper-card);
    border: 1px solid var(--line-strong);
    padding: 2.6rem 2.2rem;
    text-align: center;
    box-shadow: var(--shadow-soft);
}
.poster-card__seal {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 2.4rem;
    height: 2.4rem;
    border-radius: 4px;
    background: var(--seal);
    color: var(--paper-card);
    font-family: var(--serif);
    font-size: 1.15rem;
    margin-bottom: 1rem;
}
.poster-card__qr {
    width: 210px;
    height: 210px;
    margin: 1.5rem auto;
    padding: 0.6rem;
    background: #fff;
    border: 1px solid var(--line);
}
.poster-card__qr svg { width: 100%; height: 100%; display: block; }
@media print {
    .poster-actions { display: none !important; }
    .poster-shell { margin: 0 auto; max-width: 100%; }
    .poster-card { box-shadow: none; border: 1px solid #999; }
}
</style>
<section class="shell poster-shell">
    <div class="poster-card">
        <div class="poster-card__seal" aria-hidden="true">叙</div>
        <p class="eyebrow" style="margin-bottom:0.4rem;">云叙台 · 专属纪念码</p>
        <h1 style="margin:0.2rem 0 0.4rem;font-size:1.8rem;"><?= e((string) $memorial['full_name']) ?></h1>
        <?php if (life_dates($memorial) !== ''): ?>
            <p class="muted" style="margin:0 0 0.6rem;"><?= e(life_dates($memorial)) ?></p>
        <?php endif; ?>
        <?php if (!empty($memorial['summary'])): ?>
            <p class="small muted" style="max-width:26rem;margin:0 auto;"><?= e((string) $memorial['summary']) ?></p>
        <?php endif; ?>

        <div class="poster-card__qr"><?= $qrSvg ?></div>

        <p class="small" style="margin:0.4rem 0 0.2rem;">微信或手机扫码，进入「<?= e((string) $memorial['title']) ?>」</p>
        <p class="small muted" style="word-break:break-all;margin:0;"><?= e((string) $shareUrl) ?></p>
        <p class="small muted" style="margin-top:1.2rem;border-top:1px solid var(--line);padding-top:0.8rem;">
            记取来时路，安放未尽言 · 适合印刷于纪念相册扉页、追思会桌卡或纪念铭牌
        </p>
    </div>

    <div class="poster-actions" style="margin-top:1.4rem;display:flex;gap:0.75rem;justify-content:center;flex-wrap:wrap;">
        <button class="button" type="button" data-print-trigger>打印 / 保存海报</button>
        <a class="button button--ghost" href="<?= e(url('/m/' . $memorial['slug'] . '/qr.svg')) ?>">下载 SVG 纪念码</a>
        <a class="button button--ghost" href="<?= e(url('/m/' . $memorial['slug'] . '/print')) ?>">打开可打印纪念册</a>
        <a class="button button--ghost" href="<?= e(url('/m/' . $memorial['slug'])) ?>">返回纪念馆</a>
    </div>
</section>
