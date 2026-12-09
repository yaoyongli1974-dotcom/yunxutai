<?php
/** @var array<string,mixed> $family */
/** @var bool $canEdit */
/** @var array<string,mixed>|null $preview */
$familyId = (int) $family['id'];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">家谱标准互通</p>
            <h1><?= e((string) $family['name']) ?> · GEDCOM / CSV 导入导出</h1>
        </div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <a class="button button--small" href="<?= e(url('/families/' . $familyId . '/genealogy/export.ged')) ?>">下载标准 GEDCOM (.ged)</a>
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId . '/genealogy')) ?>">返回世系图</a>
        </div>
    </div>

    <div class="notice-card" style="margin-bottom:1.25rem;">
        <p><strong>数据跨代自主权：</strong>支持导出国际通用 GEDCOM 5.5.1 格式，方便长期异地存档或迁移至其他专业家谱软件；批量导入时，在世人物自动设为私密，亲属关系进入待审核队列以确保世系准确。</p>
    </div>

    <?php if ($preview !== null): ?>
    <section class="card" style="margin-bottom:1.5rem;border-color:#9c3d33;">
        <h2><?= e((string) $preview['format']) ?> 导入预览结果（未写入数据库）</h2>
        <p class="small">共解析人物 <strong><?= (int) $preview['person_count'] ?></strong> 位<?php if (isset($preview['relation_count'])): ?>，解析关系 <strong><?= (int) $preview['relation_count'] ?></strong> 条<?php endif; ?>。</p>
        <?php if (!empty($preview['duplicates'])): ?>
            <p class="small" style="color:#9c3d33;">重名提示（与现有族人同名）：<?= e(implode('、', $preview['duplicates'])) ?></p>
        <?php endif; ?>
        <?php if (!empty($preview['preview_persons'])): ?>
            <table class="table" style="margin-top:0.5rem;">
                <thead><tr><th>姓名</th><th>性别</th><th>出生</th><th>逝世</th><th>出生地</th></tr></thead>
                <tbody>
                <?php foreach ($preview['preview_persons'] as $p): ?>
                    <tr>
                        <td><?= e((string) $p['name']) ?></td>
                        <td><?= e((string) $p['gender']) ?></td>
                        <td><?= e((string) ($p['birth_date'] ?: '—')) ?></td>
                        <td><?= e((string) ($p['death_date'] ?: '—')) ?></td>
                        <td><?= e((string) ($p['birth_place'] ?: '—')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canEdit): ?>
    <div class="grid grid--2">
        <section class="card">
            <h2>导入标准 GEDCOM (.ged)</h2>
            <form class="form" method="post" enctype="multipart/form-data" action="<?= e(url('/families/' . $familyId . '/genealogy/import-gedcom')) ?>">
                <?= csrf_field() ?>
                <label class="field">
                    <span>选择 .ged 文件（UTF-8，2 MB 以内）</span>
                    <input type="file" name="gedcom_file" accept=".ged,.txt,text/plain">
                </label>
                <label class="field">
                    <span>或直接粘贴 GEDCOM 文本</span>
                    <textarea name="gedcom_text" rows="6" placeholder="0 @I1@ INDI&#10;1 NAME 张三&#10;1 SEX M"></textarea>
                </label>
                <label class="small" style="display:flex;gap:0.4rem;align-items:center;">
                    <input type="checkbox" name="dry_run" value="1" checked> 仅预览与重名检测（取消勾选即正式写入）
                </label>
                <button class="button button--small" type="submit">执行 GEDCOM 解析 / 导入</button>
            </form>
        </section>

        <section class="card">
            <h2>CSV 批量导入人物与关系</h2>
            <p class="small muted">列顺序：<code>姓名,性别,出生日期,逝世日期,出生地,是否在世,父亲姓名,母亲姓名,配偶姓名,简介</code></p>
            <form class="form" method="post" enctype="multipart/form-data" action="<?= e(url('/families/' . $familyId . '/genealogy/import-csv')) ?>">
                <?= csrf_field() ?>
                <label class="field">
                    <span>选择 CSV 文件（UTF-8）</span>
                    <input type="file" name="csv_file" accept=".csv,text/csv">
                </label>
                <label class="field">
                    <span>或直接粘贴 CSV 内容</span>
                    <textarea name="csv_text" rows="6" placeholder="姓名,性别,出生日期,逝世日期,出生地,是否在世,父亲姓名,母亲姓名,配偶姓名,简介&#10;张守仁,男,1920-03-10,1998-11-02,江苏苏州,否,,,,家族长辈"></textarea>
                </label>
                <label class="small" style="display:flex;gap:0.4rem;align-items:center;">
                    <input type="checkbox" name="dry_run" value="1" checked> 仅预览与重名检测（取消勾选即正式写入）
                </label>
                <button class="button button--small" type="submit">执行 CSV 解析 / 导入</button>
            </form>
        </section>
    </div>
    <?php endif; ?>
</div>
