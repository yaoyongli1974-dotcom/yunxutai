<?php
/** @var array<string,mixed> $institution */
/** @var list<array<string,mixed>> $memorials */
?>
<div class="shell" style="padding:2.5rem 0;">
    <header class="page-head" style="padding-top:0;">
        <p class="eyebrow">云叙台 · 合作纪念机构</p>
        <h1><?= e((string) ($institution['brand_title'] ?: $institution['name'])) ?></h1>
        <?php if (!empty($institution['brand_intro'])): ?>
            <p class="page-head__meta"><?= nl2br(e((string) $institution['brand_intro'])) ?></p>
        <?php endif; ?>
        <?php if (!empty($institution['contact_phone']) || !empty($institution['contact_email'])): ?>
            <p class="small muted">
                <?php if (!empty($institution['contact_phone'])): ?>服务电话：<?= e((string) $institution['contact_phone']) ?><?php endif; ?>
                <?php if (!empty($institution['contact_phone']) && !empty($institution['contact_email'])): ?> · <?php endif; ?>
                <?php if (!empty($institution['contact_email'])): ?>联系邮箱：<?= e((string) $institution['contact_email']) ?><?php endif; ?>
            </p>
        <?php endif; ?>
    </header>

    <section>
        <h2>公开纪念名录（<?= count($memorials) ?>）</h2>
        <?php if ($memorials === []): ?>
            <div class="empty"><p>暂未公开展示任何纪念馆。</p></div>
        <?php else: ?>
            <div class="grid grid--3">
                <?php foreach ($memorials as $m): ?>
                    <article class="card">
                        <h3 style="margin-top:0;"><a href="<?= e(url('/m/' . (string) $m['slug'])) ?>" style="text-decoration:none;color:inherit;"><?= e((string) $m['title']) ?></a></h3>
                        <p class="small muted"><?= e((string) $m['full_name']) ?><?= !empty($m['birth_date']) || !empty($m['death_date']) ? ' · ' . e((string) ($m['birth_date'] ?: '?')) . ' — ' . e((string) ($m['death_date'] ?: '?')) : '' ?></p>
                        <?php if (!empty($m['summary'])): ?><p class="small"><?= e(mb_substr((string) $m['summary'], 0, 80)) ?></p><?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>
