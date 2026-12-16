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

    <?php if (($disputes ?? []) !== []): ?>
        <section class="banner banner--veil" style="margin-top:1rem;" aria-label="争议提示">
            <strong>资料存在争议或待复核</strong>
            <ul style="margin:0.5rem 0 0;padding-left:1.2rem;">
                <?php foreach ($disputes as $dispute): ?><li class="small"><?= e((string) $dispute['title']) ?>（<?= e((string) $dispute['status']) ?>）</li><?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <section class="card" style="margin-top:1rem;">
        <h2>所属家族与关联人物</h2>
        <?php if (($linkedFamilies ?? []) !== []): ?>
            <p class="small muted">同一人物可在家谱中出现在多个家族空间；以下仅列出你有权访问的家族。</p>
            <ul style="list-style:none;padding:0;margin:0 0 1rem;">
                <?php foreach ($linkedFamilies as $lf): ?>
                    <li style="padding:0.25rem 0;">
                        <a class="text-link" href="<?= e(url('/families/' . (int) $lf['family_id'] . '/persons/' . (int) $lf['family_person_id'])) ?>"><?= e((string) $lf['family_name']) ?></a>
                        <span class="muted small">· <?= !empty($lf['is_current']) ? '当前家族' : e((string) ($lf['role'] ?? '可查看')) ?> · <?= e((string) $lf['privacy']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="muted small">暂无其他可访问的家族归属。</p>
        <?php endif; ?>
        <?php if (($relations ?? []) !== []): ?>
            <h3>亲属关系</h3>
            <ul style="padding-left:1.2rem;">
                <?php foreach ($relations as $relation): ?>
                    <li class="small"><?= e((string) $relation['person_a_name']) ?> · <?= e((string) $relation['relationship_type']) ?> · <?= e((string) $relation['person_b_name']) ?> <span class="muted">（<?= e((string) $relation['status']) ?>）</span></li>
                <?php endforeach; ?>
            </ul>
            <p><a class="button button--small button--ghost" href="<?= e(url('/families/' . (int) $family['id'] . '/genealogy')) ?>">查看谱系</a></p>
        <?php else: ?>
            <p class="muted small">暂无已记录亲属关系。</p>
        <?php endif; ?>
    </section>

    <section class="card" style="margin-top:1rem;">
        <h2>口述历史</h2>
        <?php if (($oralSessions ?? []) !== []): ?>
            <ul style="list-style:none;padding:0;margin:0;">
                <?php foreach ($oralSessions as $session): ?>
                    <li style="padding:0.3rem 0;">
                        <a class="text-link" href="<?= e(url('/families/' . (int) $family['id'] . '/ai')) ?>"><?= e((string) $session['title']) ?></a>
                        <span class="muted small">· <?= e((string) $session['processing_status']) ?> · <?= (int) ($session['segment_count'] ?? 0) ?> 个片段 · <?= e((string) $session['created_at']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="muted small">暂无与本人物关联且已授权的口述历史。</p>
        <?php endif; ?>
    </section>

    <section class="card" style="margin-top:1rem;">
        <h2>AI 整理事实与资料来源</h2>
        <p class="small muted">待确认/争议条目只是候选或待复核记录，不自动等同于已确认事实；每条记录保留来源与审核状态。</p>
        <?php if (($facts ?? []) !== []): ?>
            <table class="table"><thead><tr><th>事实</th><th>来源</th><th>状态</th><th>工作流</th></tr></thead><tbody>
            <?php foreach ($facts as $fact): ?>
                <tr>
                    <td><?= e((string) $fact['fact_content']) ?></td>
                    <td class="small muted">
                        <?= e((string) $fact['source_type']) ?>
                        <?php if (!empty($fact['source_location'])): ?> · <?= e((string) $fact['source_location']) ?><?php endif; ?>
                        <?php if (!empty($fact['source_excerpt'])): ?><br><?= e(mb_substr((string) $fact['source_excerpt'], 0, 120)) ?><?php endif; ?>
                        <?php if (!empty($fact['source_archive_title'])): ?><br><a class="text-link" href="<?= e(url('/archives/' . (int) $fact['source_archive_id'])) ?>">来源档案：<?= e((string) $fact['source_archive_title']) ?></a><?php endif; ?>
                    </td>
                    <td class="small"><?= e((string) $fact['verification_status']) ?> / <?= e((string) $fact['review_status']) ?></td>
                    <td class="small"><?php if (!empty($fact['workflow_id'])): ?><a class="text-link" href="<?= e(url('/families/' . (int) $family['id'] . '/ai')) ?>">#<?= (int) $fact['workflow_id'] ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php else: ?>
            <p class="muted small">暂无 AI 或人工整理的事实记录（仅家族成员可见）。</p>
        <?php endif; ?>
        <?php if (($aiLogs ?? []) !== []): ?>
            <h3>AI 生成记录</h3>
            <table class="table"><thead><tr><th>任务</th><th>Provider / 模型</th><th>提示词版本</th><th>审核状态</th><th>时间</th></tr></thead><tbody>
            <?php foreach ($aiLogs as $log): ?>
                <tr>
                    <td class="small">#<?= (int) $log['workflow_id'] ?></td>
                    <td class="small"><?= e((string) $log['provider']) ?> / <?= e((string) $log['model']) ?></td>
                    <td class="small"><?= e((string) $log['prompt_version']) ?></td>
                    <td class="small"><?= e((string) $log['review_status']) ?></td>
                    <td class="small"><?= e((string) $log['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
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
