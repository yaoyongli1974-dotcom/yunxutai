<?php
/**
 * 纪念文章详情：正文按阅读宽度排版，右侧放「本馆其他文章」与本页相关操作。
 * 结构与条款/隐私页（.doc）一致，避免正文只有一条左轴、右半屏空着。
 *
 * @var array<string,mixed> $memorial
 * @var array<string,mixed> $article
 * @var list<array<string,mixed>> $articles
 */
$currentId = (int) $article['id'];
$otherArticles = array_values(array_filter(
    $articles ?? [],
    static fn (array $item): bool => (int) $item['id'] !== $currentId
));
?>
<article class="doc">
    <div class="shell">
        <div class="page-head">
            <nav class="crumbs" aria-label="位置">
                <a href="<?= e(url('/')) ?>">首页</a>
                <span class="crumbs__sep" aria-hidden="true">·</span>
                <a href="<?= e(url('/m/' . $memorial['slug'])) ?>"><?= e($memorial['title']) ?></a>
                <span class="crumbs__sep" aria-hidden="true">·</span>
                <a href="<?= e(url('/m/' . $memorial['slug'] . '/articles')) ?>">纪念文章</a>
                <span class="crumbs__sep" aria-hidden="true">·</span>
                <span><?= e($article['title']) ?></span>
            </nav>
        </div>

        <?php if ($article['status'] !== 'published' && $isMember): ?>
            <div class="banner banner--draft" style="margin-top:1rem;">
                <span class="banner__glyph" aria-hidden="true">审</span>
                <p>这篇<?= e(status_label((string) $article['status'])) ?>文章仅编辑与审核者可见，公开前会先经过确认。</p>
            </div>
        <?php endif; ?>

        <header class="page-head page-head--doc">
            <p class="eyebrow">纪念文章</p>
            <h1><?= e($article['title']) ?></h1>
            <p class="page-head__meta">
                <?= $article['author_name'] !== null ? '作者·' . e((string) $article['author_name']) . ' · ' : '' ?>
                <?= e(format_date((string) ($article['published_at'] ?? $article['created_at']), 'Y 年 n 月 j 日')) ?>
                <button type="button" class="button button--small button--ghost" data-tts-btn data-tts-target="#article-prose-body" aria-pressed="false">语音朗读全文</button>
            </p>
        </header>

        <div class="doc__body">
            <div class="prose article-body" id="article-prose-body">
                <?php /* 先转义再分段，杜绝注入 */ ?>
                <?php foreach (preg_split('/\n{2,}/u', (string) $article['content']) as $para): ?>
                    <?php if (trim($para) === '') { continue; } ?>
                    <p><?= nl2br(e(trim($para))) ?></p>
                <?php endforeach; ?>
            </div>

            <aside class="doc__aside" aria-label="文章导航">
                <?php if ($otherArticles !== []): ?>
                    <p class="doc__toc-title">本馆其他文章</p>
                    <ul class="article-rail">
                        <?php foreach ($otherArticles as $item): ?>
                            <li>
                                <a href="<?= e(url('/m/' . $memorial['slug'] . '/articles/' . (int) $item['id'])) ?>"><?= e((string) $item['title']) ?></a>
                                <span><?= e(format_date((string) ($item['published_at'] ?? $item['created_at']), 'Y 年 n 月 j 日')) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <p class="doc__toc-title<?= $otherArticles !== [] ? ' doc__toc-title--spaced' : '' ?>">这篇</p>
                <ul class="article-rail article-rail--links">
                    <li>
                        <a href="<?= e(url('/m/' . $memorial['slug'] . '/articles')) ?>">← 回到全部文章</a>
                    </li>
                    <li>
                        <a href="<?= e(url('/report?type=article&id=' . $currentId)) ?>">举报这篇文章</a>
                    </li>
                </ul>
            </aside>
        </div>
    </div>
</article>
