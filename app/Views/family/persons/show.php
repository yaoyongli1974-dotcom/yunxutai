<?php
/** @var array<string,mixed> $family */
/** @var array<string,mixed> $person */
/** @var list<array<string,mixed>> $links */
/** @var list<array<string,mixed>> $memorials */
/** @var list<array<string,mixed>> $branches */
/** @var list<mixed> $assigned */
?>
<div class="shell" style="padding:2.5rem 0;">
    <p class="eyebrow">家族人物</p>
    <h1><?= e($person['name']) ?></h1>
    <p class="muted"><?= e(life_dates($person)) ?> · <?= e($person['privacy']) ?> · <?= e($person['verification_status']) ?></p>
    <div class="prose" style="margin:1rem 0;"><?= nl2br(e($person['biography'] ?? '')) ?></div>
    <?php if ($canEdit): ?><p><a class="button button--small button--ghost" href="<?= e(url('/families/' . (int) $family['id'] . '/persons/' . (int) $person['id'] . '/edit')) ?>">编辑资料</a></p><?php endif; ?>
    <?php if (($canDelete ?? false) || (($transferFamilies ?? []) !== [])): ?>
    <div class="card card--danger" style="margin-top:1rem;">
        <h2>生命周期操作</h2>
        <?php if (($transferFamilies ?? []) !== []): ?>
        <form class="form form--quiet" method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/persons/' . (int) $person['id'] . '/transfer')) ?>" onsubmit="return confirm('确认将该人物转移到所选家族？支系与关联将按目标家族重新整理。');">
            <?= csrf_field() ?>
            <label class="field">转移到家族
                <select name="target_family_id" required>
                    <?php foreach ($transferFamilies as $tf): ?><option value="<?= (int) $tf['id'] ?>"><?= e((string) $tf['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
            <button class="button button--small button--ghost" type="submit">转移到该家族</button>
        </form>
        <?php endif; ?>
        <?php if ($canDelete ?? false): ?>
        <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/persons/' . (int) $person['id'] . '/delete')) ?>" onsubmit="return confirm('删除后人物将从谱系中隐藏，可由管理员恢复。确认删除？');">
            <?= csrf_field() ?>
            <button class="button button--small button--danger" type="submit">删除人物</button>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <section class="card" style="margin-top:1rem;">
        <h2>关联纪念馆</h2>
        <?php foreach ($links as $link): ?><p><a href="<?= e(url('/m/' . $link['memorial_slug'])) ?>"><?= e($link['memorial_title']) ?></a></p><?php endforeach; ?>
        <?php if ($links === []): ?><p class="muted">尚未关联纪念馆。</p><?php endif; ?>
        <?php if ($canEdit): ?>
            <?php if ($memorials !== []): ?>
                <form class="form form--quiet" method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/persons/' . (int) $person['id'] . '/memorial')) ?>">
                    <?= csrf_field() ?>
                    <label class="field">选择纪念馆
                        <select name="memorial_id">
                            <?php foreach ($memorials as $memorial): ?><option value="<?= (int) $memorial['id'] ?>"><?= e($memorial['title']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="field">关联说明 <input name="note" maxlength="255"></label>
                    <button class="button button--small" type="submit">关联</button>
                </form>
            <?php else: ?>
                <p class="muted small">暂无可关联的纪念馆；请先在您有编辑权限的纪念馆中完成建馆。</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php if ($canEdit && $branches !== []): ?>
        <section class="card" style="margin-top:1rem;">
            <h2>所属支系</h2>
            <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/persons/' . (int) $person['id'] . '/branch')) ?>">
                <?= csrf_field() ?>
                <select name="branch_id"><?php foreach ($branches as $branch): ?><option value="<?= (int) $branch['id'] ?>" <?= in_array((int) $branch['id'], array_map('intval', $assigned), true) ? 'selected' : '' ?>><?= e($branch['name']) ?></option><?php endforeach; ?></select>
                <button class="button button--small" type="submit">保存支系</button>
            </form>
        </section>
    <?php endif; ?>

    <section class="card" style="margin-top:1rem;">
        <h2>关联档案</h2>
        <?php if (($linkedArchives ?? []) !== []): ?>
            <ul style="list-style:none;padding:0;margin:0;">
                <?php foreach ($linkedArchives as $linkedArchive): ?>
                    <li style="padding:0.3rem 0;"><a class="text-link" href="<?= e(url('/archives/' . (int) $linkedArchive['id'])) ?>"><?= e((string) $linkedArchive['title']) ?></a> <span class="muted small">· <?= e((string) $linkedArchive['privacy']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="muted">暂无关联档案。可在档案详情页把本人物关联到档案。</p>
        <?php endif; ?>
    </section>

    <section class="card" style="margin-top:1rem;">
        <h2>生平时间线</h2>
        <?php if (($timeline ?? []) !== []): ?>
            <ol style="list-style:none;padding:0;margin:0;">
                <?php foreach ($timeline as $entry): ?>
                    <li style="padding:0.4rem 0;border-bottom:1px solid var(--border,#eee);">
                        <div class="muted small"><?= e(($entry['event_date'] ?? '') !== '' && $entry['event_date'] !== null ? (string) $entry['event_date'] : '时间不详') ?> · <?= e((string) $entry['origin']) ?></div>
                        <div><strong><?= e((string) $entry['title']) ?></strong><?php if (($entry['location'] ?? null) !== null && $entry['location'] !== ''): ?> <span class="muted small">· <?= e((string) $entry['location']) ?></span><?php endif; ?></div>
                        <?php if (($entry['description'] ?? null) !== null && $entry['description'] !== ''): ?><div class="muted small"><?= nl2br(e((string) $entry['description'])) ?></div><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php else: ?>
            <p class="muted small">暂无时间线记录。可在家族时间轴中添加家族大事，或在关联纪念馆中补充生平。</p>
        <?php endif; ?>
        <p><a class="button button--small button--ghost" href="<?= e(url('/families/' . (int) $family['id'] . '/timeline')) ?>">查看家族时间轴</a></p>
    </section>
</div>
