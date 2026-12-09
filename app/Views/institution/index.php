<?php
/** @var list<array<string,mixed>> $institutions */
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading">
        <p class="eyebrow">机构工作台</p>
        <h1>我所属的机构</h1>
    </div>
    <?php if ($institutions === []): ?>
        <div class="notice-card">
            <p style="margin:0;">当前账号尚未加入任何合作纪念园区或服务机构。如需开通机构端，请联系平台管理员在管理后台挂接机构账号。</p>
        </div>
    <?php else: ?>
        <div class="grid grid--3">
            <?php foreach ($institutions as $inst): ?>
                <article class="card">
                    <h2 style="margin-top:0;"><?= e((string) ($inst['brand_title'] ?: $inst['name'])) ?></h2>
                    <p class="small muted">标识：<?= e((string) $inst['slug']) ?> · 角色：<?= e((string) $inst['member_role']) ?></p>
                    <a class="button button--small" href="<?= e(url('/institution/' . (int) $inst['id'])) ?>">进入工作台</a>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
