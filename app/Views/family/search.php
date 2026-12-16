<?php
/** @var array<string,mixed> $family */
/** @var array<string,mixed> $result */
/** @var list<array<string,mixed>> $allPersons */
$familyId = (int) $family['id'];
$filters = $result['filters'];
$scopes = [
    'all' => '全部类型',
    'persons' => '人物档案',
    'archives' => '数字档案',
    'events' => '家族时间轴',
    'oral' => '口述历史',
    'heirlooms' => '传家宝器物',
    'memorials' => '关联纪念馆',
    'exhibitions' => '数字展馆',
];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">家族记忆检索</p>
            <h1><?= e((string) $family['name']) ?> · 统一全文检索</h1>
        </div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <a class="button button--small" href="<?= e(url('/families/' . $familyId . '/qa')) ?>">AI 家族史问答</a>
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId)) ?>">返回家族空间</a>
        </div>
    </div>

    <form class="card form" method="get" action="<?= e(url('/families/' . $familyId . '/search')) ?>" style="margin-bottom:1.5rem;">
        <div class="grid grid--3">
            <label class="field">
                <span>关键词</span>
                <input type="search" name="q" value="<?= e((string) $filters['q']) ?>" placeholder="姓名、事件、老照片说明、口述词…">
            </label>
            <label class="field">
                <span>范围</span>
                <select name="scope">
                    <?php foreach ($scopes as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $filters['scope'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="field">
                <span>地点关键词</span>
                <input type="text" name="location" value="<?= e((string) $filters['location']) ?>" placeholder="如：苏州、南京">
            </label>
        </div>
        <div class="grid grid--3">
            <label class="field">
                <span>起始年份</span>
                <input type="number" name="year_from" min="1800" max="2100" value="<?= e((string) $filters['year_from']) ?>" placeholder="如 1940">
            </label>
            <label class="field">
                <span>截止年份</span>
                <input type="number" name="year_to" min="1800" max="2100" value="<?= e((string) $filters['year_to']) ?>" placeholder="如 2026">
            </label>
            <label class="field">
                <span>关联人物</span>
                <select name="person_id">
                    <option value="0">不限人物</option>
                    <?php foreach ($allPersons as $p): ?>
                        <option value="<?= (int) $p['id'] ?>"<?= (int) $filters['person_id'] === (int) $p['id'] ? ' selected' : '' ?>><?= e((string) $p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <div style="display:flex;gap:0.6rem;align-items:center;">
            <button class="button button--small" type="submit">检索家族记忆</button>
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId . '/search')) ?>">清空条件</a>
            <span class="small muted">共命中 <strong><?= (int) $result['total'] ?></strong> 条有权限查看的记录</span>
        </div>
    </form>

    <?php if ((int) $result['total'] === 0): ?>
        <div class="empty"><p>未找到符合条件的家族记忆记录，可放宽年代或地点条件后再试。</p></div>
    <?php endif; ?>

    <?php if (!empty($result['persons'])): ?>
    <section class="card" style="margin-bottom:1rem;">
        <h2>人物档案（<?= count($result['persons']) ?>）</h2>
        <ul>
        <?php foreach ($result['persons'] as $p): ?>
            <li style="margin-bottom:0.4rem;">
                <a class="text-link" href="<?= e(url('/families/' . $familyId . '/persons/' . (int) $p['id'])) ?>"><strong><?= e((string) $p['name']) ?></strong></a>
                <span class="small muted">
                    <?= !empty($p['birth_date']) ? ' · 生于 ' . e((string) $p['birth_date']) : '' ?>
                    <?= !empty($p['birth_place']) ? ' · ' . e((string) $p['birth_place']) : '' ?>
                </span>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if (!empty($result['archives'])): ?>
    <section class="card" style="margin-bottom:1rem;">
        <h2>数字档案（<?= count($result['archives']) ?>）</h2>
        <ul>
        <?php foreach ($result['archives'] as $ar): ?>
            <li style="margin-bottom:0.4rem;">
                <a class="text-link" href="<?= e(url('/archives/' . (int) $ar['id'])) ?>"><strong><?= e((string) $ar['title']) ?></strong></a>
                <span class="small muted">
                    · <?= e((string) $ar['archive_type']) ?>
                    <?= !empty($ar['event_date']) ? ' · ' . e((string) $ar['event_date']) : '' ?>
                    <?= !empty($ar['location']) ? ' · ' . e((string) $ar['location']) : '' ?>
                </span>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if (!empty($result['events'])): ?>
    <section class="card" style="margin-bottom:1rem;">
        <h2>家族时间轴（<?= count($result['events']) ?>）</h2>
        <ul>
        <?php foreach ($result['events'] as $ev): ?>
            <li style="margin-bottom:0.4rem;">
                <strong><?= e((string) $ev['event_date']) ?></strong> · <?= e((string) $ev['title']) ?>
                <?= !empty($ev['location']) ? '<span class="small muted">（' . e((string) $ev['location']) . '）</span>' : '' ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if (!empty($result['oral'])): ?>
    <section class="card" style="margin-bottom:1rem;">
        <h2>口述历史片段（<?= count($result['oral']) ?>）</h2>
        <?php foreach ($result['oral'] as $seg): ?>
            <div class="notice-card" style="margin-bottom:0.5rem;">
                <p class="small muted"><?= e((string) $seg['session_title']) ?> · 讲述人：<?= e((string) ($seg['speaker'] ?: '未标注')) ?></p>
                <p><?= e(mb_substr((string) ($seg['corrected_transcript'] ?: $seg['transcript']), 0, 260)) ?></p>
            </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if (!empty($result['memorials'])): ?>
    <section class="card" style="margin-bottom:1rem;">
        <h2>关联纪念馆（<?= count($result['memorials']) ?>）</h2>
        <ul>
        <?php foreach ($result['memorials'] as $m): ?>
            <li style="margin-bottom:0.4rem;">
                <a class="text-link" href="<?= e(url('/m/' . $m['slug'])) ?>"><strong><?= e((string) $m['title']) ?></strong></a>
                <span class="small muted">· <?= e((string) $m['visibility']) ?></span>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if (!empty($result['exhibitions'])): ?>
    <section class="card" style="margin-bottom:1rem;">
        <h2>数字展馆（<?= count($result['exhibitions']) ?>）</h2>
        <ul>
        <?php foreach ($result['exhibitions'] as $x): ?>
            <li style="margin-bottom:0.4rem;">
                <a class="text-link" href="<?= e(url('/exhibitions/' . (int) $x['id'])) ?>"><strong><?= e((string) $x['title']) ?></strong></a>
                <span class="small muted">· <?= e((string) $x['privacy']) ?> · <?= e((string) $x['status']) ?></span>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if (!empty($result['heirlooms'])): ?>
    <section class="card" style="margin-bottom:1rem;">
        <h2>传家宝器物（<?= count($result['heirlooms']) ?>）</h2>
        <ul>
        <?php foreach ($result['heirlooms'] as $h): ?>
            <li style="margin-bottom:0.4rem;">
                <a class="text-link" href="<?= e(url('/families/' . $familyId . '/heirlooms')) ?>"><strong><?= e((string) $h['name']) ?></strong></a>
                <span class="small muted">
                    <?= !empty($h['era_label']) ? ' · ' . e((string) $h['era_label']) : '' ?>
                    <?= !empty($h['current_custodian']) ? ' · 保管人：' . e((string) $h['current_custodian']) : '' ?>
                </span>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
</div>
