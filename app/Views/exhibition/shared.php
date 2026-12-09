<?php
/** @var array<string,mixed> $exhibition */
/** @var string $token */
/** @var bool $unlocked */
/** @var bool $needsPass */
/** @var list<array<string,mixed>> $chapters */
/** @var list<array<string,mixed>> $items */
?>
<div class="shell" style="padding:2.5rem 0;max-width:52rem;">
    <header style="text-align:center;margin-bottom:2rem;">
        <p class="eyebrow">云叙台 · 专题数字展馆</p>
        <h1><?= e((string) $exhibition['title']) ?></h1>
        <?php if (!empty($exhibition['description'])): ?>
            <p class="muted"><?= e((string) $exhibition['description']) ?></p>
        <?php endif; ?>
    </header>

    <?php if (!$unlocked && $needsPass): ?>
        <section class="card" style="max-width:26rem;margin:0 auto;text-align:center;">
            <h2>本展馆设有观展口令</h2>
            <p class="small muted">请输入家族分享时附带的口令后进入浏览。</p>
            <form class="form" method="post" action="<?= e(url('/exhibitions/share/' . $token . '/unlock')) ?>" style="margin-top:1rem;">
                <?= csrf_field() ?>
                <label class="field">
                    <span>观展口令</span>
                    <input type="password" name="passcode" required autocomplete="off">
                </label>
                <button class="button" type="submit">进入展馆</button>
            </form>
        </section>
    <?php else: ?>
        <?php foreach ($chapters as $idx => $ch): ?>
            <article class="card" style="margin-bottom:1.25rem;padding:1.5rem;">
                <p class="eyebrow">第 <?= $idx + 1 ?> 章<?= !empty($ch['subtitle']) ? ' · ' . e((string) $ch['subtitle']) : '' ?></p>
                <h2><?= e((string) $ch['title']) ?></h2>
                <?php if (!empty($ch['body'])): ?>
                    <div class="prose" id="shared-ch-<?= $idx ?>" style="margin-top:0.75rem;">
                        <p><?= nl2br(e((string) $ch['body'])) ?></p>
                    </div>
                <?php endif; ?>
                <?php if (!empty($ch['narration'])): ?>
                    <div class="notice-card" style="margin-top:0.85rem;">
                        <p class="small" id="shared-nar-<?= $idx ?>"><?= e((string) $ch['narration']) ?></p>
                        <button type="button" class="button button--small button--ghost" data-tts-btn data-tts-target="#shared-nar-<?= $idx ?>" aria-pressed="false">语音导览</button>
                    </div>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>

        <?php if ($items !== []): ?>
            <section class="card" style="margin-bottom:1.25rem;">
                <h2>展出条目（<?= count($items) ?>）</h2>
                <ul>
                <?php foreach ($items as $item): ?>
                    <li style="margin-bottom:0.4rem;">
                        <strong><?= e((string) $item['label']) ?></strong>
                        <?php if (!empty($item['caption'])): ?> <span class="small muted">· <?= e((string) $item['caption']) ?></span><?php endif; ?>
                    </li>
                <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <section class="card no-print" style="text-align:center;">
            <p class="small muted">展馆二维码展签（可打印张贴于家庭相册或追思会现场）</p>
            <img src="<?= e(url('/exhibitions/share/' . $token . '/qr.svg')) ?>" alt="数字展馆二维码" width="180" height="180" style="margin:0.5rem auto;display:block;">
            <button type="button" class="button button--small button--ghost" data-print-trigger>打印展签</button>
        </section>
    <?php endif; ?>
</div>
