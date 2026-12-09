<?php
/** @var array<string,mixed> $gathering */
/** @var list<array<string,mixed>> $entries */
/** @var list<array<string,mixed>> $photos */
/** @var string $qrSvg */
/** @var string $feedUrl */
/** @var string $token */
$photoPayload = array_map(static fn (array $p): array => [
    'id' => (int) $p['id'],
    'url' => url('/media/' . (int) $p['id']),
    'caption' => (string) ($p['caption'] ?: $p['original_name']),
], $photos);
$intervalSec = max(3, (int) ($gathering['slideshow_interval_sec'] ?? 8));
?>
<div class="screen-stage"
     data-gathering-screen
     data-feed-url="<?= e($feedUrl) ?>"
     data-interval="<?= $intervalSec ?>"
     data-photos="<?= e((string) json_encode($photoPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
    <header class="screen-header">
        <div>
            <p class="screen-eyebrow">云叙台 · 现场追思大屏</p>
            <h1 class="screen-title"><?= e((string) $gathering['title']) ?></h1>
            <p class="screen-sub">深切怀念 <strong><?= e((string) $gathering['deceased_name']) ?></strong> · 已有 <strong data-entry-count><?= count($entries) ?></strong> 位亲友签到致哀</p>
        </div>
        <div class="screen-controls">
            <button type="button" class="button button--small button--ghost" data-bgm-toggle aria-pressed="false">播放舒缓轻音乐</button>
            <button type="button" class="button button--small button--ghost" data-fullscreen-btn>全屏投屏</button>
            <a class="button button--small button--ghost" href="<?= e(url('/gathering/' . $token)) ?>">返回签到页</a>
        </div>
    </header>

    <div class="screen-grid">
        <section class="screen-media">
            <?php if ($photoPayload !== []): ?>
                <img class="screen-slide-img" data-slide-img src="<?= e($photoPayload[0]['url']) ?>" alt="<?= e($photoPayload[0]['caption']) ?>">
                <p class="screen-slide-cap" data-slide-caption><?= e($photoPayload[0]['caption']) ?></p>
            <?php else: ?>
                <div class="screen-empty-photo">
                    <p class="screen-quote"><?= e((string) ($gathering['description'] ?: '记取来时路，安放未尽言')) ?></p>
                </div>
            <?php endif; ?>
        </section>

        <aside class="screen-sidebar">
            <div class="screen-qr-card">
                <div class="screen-qr"><?= $qrSvg ?></div>
                <p class="small">手机微信扫码签到致哀</p>
            </div>
            <div class="screen-entries" data-entry-list>
                <?php foreach (array_slice($entries, 0, 12) as $entry): ?>
                    <article class="screen-entry">
                        <p class="screen-entry__head">
                            <strong><?= e((string) $entry['attendee_name']) ?><?php if (!empty($entry['relation'])): ?>（<?= e((string) $entry['relation']) ?>）<?php endif; ?></strong>
                            <span><?= e(tribute_label((string) $entry['tribute_type'])) ?></span>
                        </p>
                        <?php if (!empty($entry['eulogy'])): ?>
                            <p class="screen-entry__body"><?= e((string) $entry['eulogy']) ?></p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </aside>
    </div>
</div>
<script src="<?= e(asset('js/presentation.js')) ?>" defer></script>
