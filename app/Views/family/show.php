<?php
/** @var array<string,mixed> $family */
/** @var array<string,int> $counts */
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row">
        <div>
            <p class="eyebrow">家族空间</p>
            <h1><?= e($family['name']) ?></h1>
        </div>
        <div style="display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;">
            <?php if ($canManage): ?>
                <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/export-zip')) ?>" style="display:inline;">
                    <?= csrf_field() ?>
                    <button class="button button--small button--ghost" type="submit">导出家族离线包 (ZIP)</button>
                </form>
            <?php endif; ?>
            <a class="button button--ghost button--small" href="<?= e(url('/families')) ?>">返回全部家族</a>
        </div>
    </div>
    <p class="muted"><?= e($family['description'] ?? '') ?></p>
    <p class="chip">角色：<?= e($role ?? '访客') ?></p>
    <div class="grid grid--4" style="margin:1.5rem 0;">
        <div class="card card--num"><div class="card__num"><?= (int) $counts['members'] ?></div><p class="muted small">家族成员</p></div>
        <div class="card card--num"><div class="card__num"><?= (int) $counts['persons'] ?></div><p class="muted small">人物档案</p></div>
        <div class="card card--num"><div class="card__num"><?= (int) $counts['archives'] ?></div><p class="muted small">数字档案</p></div>
        <div class="card card--num"><div class="card__num"><?= (int) $counts['events'] ?></div><p class="muted small">家族事件</p></div>
    </div>
    <div class="grid grid--3">
        <a class="card" href="<?= e(url('/families/' . (int) $family['id'] . '/persons')) ?>"><h2>人物档案</h2><p class="small">建立人物、补充生平与照片，可关联纪念馆。</p></a>
        <a class="card" href="<?= e(url('/families/' . (int) $family['id'] . '/genealogy')) ?>"><h2>家族谱系</h2><p class="small">提交亲属关系、维护支系，审核后进入谱系图。</p></a>
        <a class="card" href="<?= e(url('/families/' . (int) $family['id'] . '/archives')) ?>"><h2>数字档案馆</h2><p class="small">上传老照片、音视频与文献，支持标签、版本与人物标注。</p></a>
        <a class="card" href="<?= e(url('/families/' . (int) $family['id'] . '/ai')) ?>"><h2>AI 记忆工坊</h2><p class="small">OCR、语音转写、口述史与传记草稿，均经人工审核入库。</p></a>
        <a class="card" href="<?= e(url('/families/' . (int) $family['id'] . '/timeline')) ?>"><h2>家族时间轴</h2><p class="small">记录家族大事、迁徙历程与纪念日，保留来源追踪。</p></a>
        <a class="card" href="<?= e(url('/families/' . (int) $family['id'] . '/chronicle')) ?>"><h2>家族记忆年记</h2><p class="small">按自然年汇集家族新增档案、大事与追思记忆，可打印或归档。</p></a>
        <a class="card" href="<?= e(url('/families/' . (int) $family['id'] . '/exhibitions')) ?>"><h2>数字展馆</h2><p class="small">按专题策展家族档案与人物，发布前复核展品权限。</p></a>
        <?php if ($canManage): ?>
            <a class="card" href="<?= e(url('/families/' . (int) $family['id'] . '/members')) ?>"><h2>成员管理</h2><p class="small">邀请亲属，分配与管理角色。</p></a>
            <a class="card" href="<?= e(url('/families/' . (int) $family['id'] . '/edit')) ?>"><h2>家族资料</h2><p class="small">修改名称、简介与可见范围。</p></a>
        <?php endif; ?>
    </div>
    <?php if ($pending > 0 && ($canManage ?? false)): ?>
        <div class="notice-card" style="margin-top:1.5rem;"><p>有 <?= (int) $pending ?> 条亲属关系待审核。<a class="text-link" href="<?= e(url('/families/' . (int) $family['id'] . '/genealogy')) ?>">前往审核</a></p></div>
    <?php endif; ?>
</div>
