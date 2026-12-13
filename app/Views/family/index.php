<?php
/** @var list<array<string,mixed>> $families */
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row">
        <div><p class="eyebrow">家族空间</p><h1>我的家族</h1></div>
        <a class="button button--small" href="<?= e(url('/families/new')) ?>">创建家族</a>
    </div>
    <?php if ($families === []): ?>
        <div class="empty"><p>你还没有加入任何家族。创建家族后，可以邀请亲属共同整理人物、档案与记忆。</p></div>
    <?php else: ?>
        <div class="grid grid--3">
            <?php foreach ($families as $family): ?>
                <?php $desc = trim((string) ($family['description'] ?? '')); ?>
                <a class="card family-card" href="<?= e(url('/families/' . (int) $family['id'])) ?>">
                    <h2 class="family-card__name"><?= e((string) $family['name']) ?></h2>
                    <p class="family-card__meta">
                        <?= e(role_label((string) $family['member_role'])) ?>
                        <span aria-hidden="true">·</span>
                        <?= e(visibility_label((string) $family['privacy'])) ?>
                    </p>
                    <?php if ($desc !== ''): ?>
                        <p class="family-card__desc"><?= e(excerpt_text($desc, 90)) ?></p>
                    <?php endif; ?>
                    <span class="family-card__enter">进入家族 <span aria-hidden="true">→</span></span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if (($restorableFamilies ?? []) !== []): ?>
        <section class="card" style="margin-top:1.5rem;">
            <h2>已归档 / 停用的家族</h2>
            <p class="small muted">以下家族当前不可访问，你作为负责人/管理员可恢复为启用状态。</p>
            <table class="table"><thead><tr><th>家族</th><th>状态</th><th>操作</th></tr></thead><tbody>
            <?php foreach ($restorableFamilies as $rf): ?>
                <tr>
                    <td><?= e((string) $rf['name']) ?></td>
                    <td><?= e((string) $rf['status']) ?></td>
                    <td>
                        <form method="post" action="<?= e(url('/families/' . (int) $rf['id'] . '/status/restore')) ?>" style="display:inline;">
                            <?= csrf_field() ?><button class="button button--small" type="submit">恢复启用</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        </section>
    <?php endif; ?>
</div>
