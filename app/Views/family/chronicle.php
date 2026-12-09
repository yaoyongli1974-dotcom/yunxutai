<?php
/** @var array<string,mixed> $family */
/** @var array<string,mixed> $report */
/** @var bool $canUpload */
$familyId = (int) $family['id'];
$year = (int) $report['year'];
$stats = $report['stats'];
$currentYear = (int) date('Y');
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row no-print" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">家族记忆年记</p>
            <h1><?= e($family['name']) ?> · <?= $year ?> 年度回顾</h1>
        </div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId . '/chronicle?year=' . ($year - 1))) ?>">← <?= $year - 1 ?> 年</a>
            <?php if ($year < $currentYear): ?>
                <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId . '/chronicle?year=' . ($year + 1))) ?>"><?= $year + 1 ?> 年 →</a>
            <?php endif; ?>
            <button type="button" class="button button--small button--ghost" data-print-trigger>打印 / 存为 PDF</button>
            <?php if ($canUpload): ?>
                <form method="post" action="<?= e(url('/families/' . $familyId . '/chronicle/archive')) ?>" style="display:inline;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="year" value="<?= $year ?>">
                    <button type="submit" class="button button--small">归档至数字档案馆</button>
                </form>
            <?php endif; ?>
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId)) ?>">返回家族</a>
        </div>
    </div>

    <div class="card" style="margin-bottom:1.25rem;">
        <p class="small muted">静默年记 · 不设排行、不作打卡，只为把这一年家族共同保存下来的记忆静静汇成一册。</p>
        <div class="grid grid--4" style="margin-top:1rem;">
            <div class="card card--num"><div class="card__num"><?= (int) $stats['new_archives'] ?></div><p class="small muted">新入藏档案</p></div>
            <div class="card card--num"><div class="card__num"><?= (int) $stats['new_files'] ?></div><p class="small muted">原始影像/音频</p></div>
            <div class="card card--num"><div class="card__num"><?= (int) $stats['new_persons'] ?></div><p class="small muted">新增人物</p></div>
            <div class="card card--num"><div class="card__num"><?= (int) $stats['new_events'] ?></div><p class="small muted">记入大事</p></div>
        </div>
        <div class="grid grid--4" style="margin-top:0.75rem;">
            <div class="card card--num"><div class="card__num"><?= (int) $stats['confirmed_relations'] ?></div><p class="small muted">确认世系关系</p></div>
            <div class="card card--num"><div class="card__num"><?= (int) $stats['oral_segments'] ?></div><p class="small muted">口述史片段</p></div>
            <div class="card card--num"><div class="card__num"><?= (int) $stats['memorial_tributes'] ?></div><p class="small muted">关联馆献花心意</p></div>
            <div class="card card--num"><div class="card__num"><?= (int) $stats['memorial_messages'] ?></div><p class="small muted">关联馆追思留言</p></div>
        </div>
    </div>

    <section class="card" style="margin-bottom:1.25rem;">
        <h2>年记综述</h2>
        <p style="white-space:pre-line;line-height:1.9;"><?= e((string) $report['summary_text']) ?></p>
    </section>

    <?php if (!empty($report['events'])): ?>
    <section class="card" style="margin-bottom:1.25rem;">
        <h2><?= $year ?> 年大事记</h2>
        <ul>
        <?php foreach ($report['events'] as $ev): ?>
            <li style="margin-bottom:0.5rem;">
                <strong><?= e((string) $ev['event_date']) ?></strong> · <?= e((string) $ev['title']) ?>
                <?php if (!empty($ev['location'])): ?><span class="small muted">（<?= e((string) $ev['location']) ?>）</span><?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if (!empty($report['archives'])): ?>
    <section class="card" style="margin-bottom:1.25rem;">
        <h2>本年度新入藏档案</h2>
        <ul>
        <?php foreach ($report['archives'] as $ar): ?>
            <li style="margin-bottom:0.4rem;">
                <a class="text-link" href="<?= e(url('/archives/' . (int) $ar['id'])) ?>"><?= e((string) $ar['title']) ?></a>
                <span class="small muted">· <?= e((string) $ar['archive_type']) ?> · <?= e(substr((string) $ar['created_at'], 0, 10)) ?></span>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
</div>
