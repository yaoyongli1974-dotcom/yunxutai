<?php
/** @var array<string,mixed> $memorial */
/** @var list<array<string,mixed>> $media */
/** @var bool $isMember */
$photos = array_values(array_filter($media, static fn (array $item): bool => ($item['kind'] ?? '') === 'photo'));
$others = array_values(array_filter($media, static fn (array $item): bool => ($item['kind'] ?? '') !== 'photo'));
?>
<article>
    <div class="shell">
        <div class="page-head">
            <nav class="crumbs" aria-label="位置">
                <a href="<?= e(url('/')) ?>">首页</a>
                <span class="crumbs__sep" aria-hidden="true">·</span>
                <a href="<?= e(url('/m/' . $memorial['slug'])) ?>"><?= e($memorial['title']) ?></a>
                <span class="crumbs__sep" aria-hidden="true">·</span>
                <span>影音与文献</span>
            </nav>
            <p class="eyebrow"><?= e((string) $memorial['full_name']) ?> 的影音与文献</p>
            <h1>相册与文献</h1>
            <p class="page-head__meta"><?= $media !== [] ? '共 ' . count($media) . ' 份影音与文献。' : '' ?>
                <?php if (!$isMember): ?>部分内容仅家人与受邀成员可见，这里展示的每一份都已获家属授权。<?php endif; ?>
            </p>
        </div>

        <?php if ($photos !== []): ?>
            <?php /* 点击展开的灯箱：:target 即灯箱，无需 JS。第一个灯箱够用，回退锚点用 #gallery-top */ ?>
            <div class="section--tight" id="gallery-top" style="padding-bottom:3rem;">
                <div class="gallery">
                    <?php foreach ($photos as $photo): ?>
                        <?php $memberOnly = $photo['visibility'] === 'members'; ?>
                        <a class="gallery__item" href="#ph-<?= (int) $photo['id'] ?>">
                            <img src="<?= e(url('/media/' . (int) $photo['id'])) ?>" alt="<?= e((string) $photo['caption'] ?: $memorial['full_name'] . '的照片') ?>" loading="lazy">
                            <?php if ($memberOnly): ?><span class="gallery__flag">家人可见</span><?php endif; ?>
                            <?php if ((string) $photo['caption'] !== ''): ?><span class="gallery__cap"><?= e($photo['caption']) ?></span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>

                <?php foreach ($photos as $photo): ?>
                    <div class="lightbox" id="ph-<?= (int) $photo['id'] ?>">
                        <a class="lightbox__backdrop" href="#gallery-top" aria-label="关闭大图" tabindex="-1"></a>
                        <figure class="lightbox__frame">
                            <img src="<?= e(url('/media/' . (int) $photo['id'])) ?>" alt="<?= e((string) $photo['caption'] ?: $memorial['full_name'] . '的照片') ?>">
                            <figcaption>
                                <?= (string) $photo['caption'] !== '' ? e($photo['caption']) : '' ?>
                                <br><span style="color:#a89e8c;"><a href="#gallery-top" style="color:#a89e8c;">✕ 关闭</a></span>
                            </figcaption>
                            <a class="lightbox__close" href="#gallery-top" aria-label="关闭大图" style="position:absolute;top:0;right:0;">✕</a>
                        </figure>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($others !== []): ?>
            <section class="section--tight">
                <div class="section-heading">
                    <h2>视频、音频与文献</h2>
                    <p class="muted small">视频与音频可直接播放，文档可下载原件；仅家人可见的内容不会向访客展示。</p>
                </div>
                <div class="grid grid--2" style="gap:1rem;">
                    <?php foreach ($others as $item): ?>
                        <?php
                        $memberOnly = ($item['visibility'] ?? 'visitors') === 'members';
                        $kind = (string) ($item['kind'] ?? 'document');
                        $label = (string) ($item['caption'] ?: $item['original_name']);
                        $mediaUrl = url('/media/' . (int) $item['id']);
                        ?>
                        <div class="card" style="padding:1rem;">
                            <div style="display:flex;gap:0.6rem;align-items:center;justify-content:space-between;margin-bottom:0.6rem;">
                                <strong><?= e($label) ?></strong>
                                <?php if ($memberOnly): ?><span class="gallery__flag">家人可见</span><?php endif; ?>
                            </div>
                            <?php if ($kind === 'video'): ?>
                                <video controls preload="metadata" style="width:100%;max-height:22rem;background:#000;" src="<?= e($mediaUrl) ?>"></video>
                            <?php elseif ($kind === 'audio'): ?>
                                <audio controls preload="metadata" style="width:100%;" src="<?= e($mediaUrl) ?>"></audio>
                            <?php else: ?>
                                <p class="muted small" style="margin:0.25rem 0 0.75rem;">
                                    <?= e((string) $item['original_name']) ?>
                                    · <?= e(number_format(((int) $item['size_bytes']) / 1024 / 1024, 1)) ?> MB
                                </p>
                                <a class="button button--small button--ghost" href="<?= e($mediaUrl) ?>">下载文献</a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($media === []): ?>
            <div class="section--tight" id="gallery-top">
                <?php App\Core\View::partial('partials/empty-state', [
                    'title' => '影音与文献还是空的',
                    'text' => '老照片、录音和旧文献是纪念馆里最容易被惦记的部分。家人登录后可在管理后台的「影像」里上传与整理。',
                    'glyph' => '影',
                    'action' => $isMember
                        ? ['href' => url('/manage/memorials/' . (int) $memorial['id'] . '/media'), 'label' => '去上传文件']
                        : ['href' => url('/m/' . $memorial['slug']), 'label' => '返回纪念馆'],
                ]); ?>
            </div>
        <?php endif; ?>
    </div>
</article>
