<?php
/** @var array<string,mixed> $family */
/** @var list<array<string,mixed>> $events */
/** @var array<int,list<array<string,mixed>>> $withPersons */
/** @var bool $canEdit */
/** @var list<array<string,mixed>> $archivedEvents */
/** @var list<array<string,mixed>> $persons */
$familyId=(int)$family['id'];
$privacyOptions=['family'=>'家族可见','private'=>'仅自己','public'=>'公开'];
$sourceOptions=['user_input'=>'家属提交','archive'=>'档案提取','oral_history'=>'采访转写','person_profile'=>'人物资料','imported'=>'导入数据'];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row">
        <div><p class="eyebrow">家族时间轴</p><h1><?= e($family['name']) ?> · 家族事件</h1></div>
        <a class="button button--ghost button--small" href="<?= e(url('/families/'.$familyId)) ?>">返回家族</a>
    </div>
    <?php if ($canEdit): ?>
    <section class="section section--tight">
        <h2>添加家族事件</h2>
        <form class="form" method="post" action="<?= e(url('/families/'.$familyId.'/timeline')) ?>">
            <?= csrf_field() ?>
            <div class="field"><label>标题</label><input name="title" required></div>
            <div class="field"><label>日期</label><input name="event_date" type="date" required></div>
            <div class="field"><label>地点</label><input name="location"></div>
            <div class="field"><label>类型</label><input name="event_type" value="other"></div>
            <div class="field"><label>说明</label><textarea name="description" rows="3"></textarea></div>
            <div class="field"><label>隐私</label><select name="privacy"><?php foreach ($privacyOptions as $v=>$l): ?><option value="<?= e($v) ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label>来源</label><select name="source_type"><?php foreach ($sourceOptions as $v=>$l): ?><option value="<?= e($v) ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
            <?php if (($persons ?? []) !== []): ?>
            <div class="field"><label>关联人物（可多选，按住 Ctrl/⌘）</label>
                <select name="person_ids[]" multiple size="<?= min(6, count($persons)) ?>">
                    <?php foreach ($persons as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e((string) $p['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <button class="button" type="submit">保存事件</button>
        </form>
    </section>
    <?php endif; ?>
    <section class="section section--tight">
        <?php if ($events === []): ?><div class="empty"><p>暂无可见事件。</p></div><?php endif; ?>
        <?php foreach ($events as $event): ?>
        <?php $eventId=(int)$event['id']; ?>
        <div class="card" style="margin-bottom:.75rem;">
            <p class="eyebrow"><?= e($event['event_date']) ?> · <?= e($event['event_type']) ?></p>
            <h2><?= e($event['title']) ?></h2>
            <p class="small"><?= e($event['location'] ?? '') ?> · 来源：<?= e($event['source_type']) ?></p>
            <p><?= e(mb_substr((string)($event['description'] ?? ''),0,500)) ?></p>
            <?php if (($withPersons[$event['id']] ?? []) !== []): ?>
            <p class="small muted">关联人物：<?php foreach ($withPersons[$event['id']] as $person) { echo e($person['name']).' '; } ?></p>
            <?php endif; ?>
            <?php if ($canEdit): ?>
            <form method="post" action="<?= e(url('/family-events/'.$eventId.'/archive')) ?>" style="display:inline;">
                <?= csrf_field() ?><button class="button button--ghost button--small" type="submit">归档</button>
            </form>
            <details style="margin-top:.5rem;">
                <summary class="small">编辑事件</summary>
                <form class="form form--quiet" method="post" action="<?= e(url('/family-events/'.$eventId.'/edit')) ?>">
                    <?= csrf_field() ?>
                    <div class="field"><label>标题</label><input name="title" value="<?= e($event['title']) ?>" required></div>
                    <div class="field"><label>日期</label><input name="event_date" type="date" value="<?= e($event['event_date']) ?>" required></div>
                    <div class="field"><label>结束日期</label><input name="end_date" type="date" value="<?= e((string)($event['end_date'] ?? '')) ?>"></div>
                    <div class="field"><label>地点</label><input name="location" value="<?= e((string)($event['location'] ?? '')) ?>"></div>
                    <div class="field"><label>类型</label><input name="event_type" value="<?= e((string)($event['event_type'] ?? 'other')) ?>"></div>
                    <div class="field"><label>说明</label><textarea name="description" rows="3"><?= e((string)($event['description'] ?? '')) ?></textarea></div>
                    <div class="field"><label>隐私</label><select name="privacy"><?php foreach ($privacyOptions as $v=>$l): ?><option value="<?= e($v) ?>" <?= (string)($event['privacy'] ?? '') === $v ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label>来源</label><select name="source_type"><?php foreach ($sourceOptions as $v=>$l): ?><option value="<?= e($v) ?>" <?= (string)($event['source_type'] ?? '') === $v ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                    <?php if (($persons ?? []) !== []): ?>
                    <?php $currentPersonIds = array_map(static fn(array $p):int => (int) $p['id'], $withPersons[$event['id']] ?? []); ?>
                    <div class="field"><label>关联人物（重新选择将覆盖原关联）</label>
                        <select name="person_ids[]" multiple size="<?= min(6, count($persons)) ?>">
                            <?php foreach ($persons as $p): ?><option value="<?= (int) $p['id'] ?>" <?= in_array((int) $p['id'], $currentPersonIds, true) ? 'selected' : '' ?>><?= e((string) $p['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <button class="button button--small" type="submit">保存修改</button>
                </form>
            </details>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </section>

    <?php if ($canEdit && ($archivedEvents ?? []) !== []): ?>
    <section class="section section--tight">
        <h2>已归档事件（可恢复）</h2>
        <?php foreach ($archivedEvents as $event): ?>
        <div class="card" style="margin-bottom:.75rem;">
            <p class="eyebrow"><?= e($event['event_date']) ?> · <?= e($event['event_type']) ?></p>
            <h2><?= e($event['title']) ?></h2>
            <form method="post" action="<?= e(url('/family-events/'.(int)$event['id'].'/restore')) ?>" style="display:inline;">
                <?= csrf_field() ?><button class="button button--small" type="submit">恢复事件</button>
            </form>
        </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
</div>
