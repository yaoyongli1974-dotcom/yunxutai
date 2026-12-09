<?php
/** @var array<string,mixed> $family */
/** @var array<string,mixed> $map */
$familyId = (int) $family['id'];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row no-print" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">家族地脉</p>
            <h1><?= e((string) $family['name']) ?> · 迁徙足迹与祖籍图</h1>
        </div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <button type="button" class="button button--small button--ghost" data-print-trigger>打印足迹图</button>
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId)) ?>">返回家族空间</a>
        </div>
    </div>

    <section class="card" style="margin-bottom:1.25rem;">
        <p class="small muted" style="margin-bottom:0.75rem;">完全离线绘制（不调用任何第三方地图服务，不外传家族地点信息）。朱红圆点代表祖籍地，青绿圆点代表族人生卒、大事与档案留痕地，虚线弧表示跨代迁徙轨迹。</p>
        <?= $map['svg'] ?>
    </section>

    <div class="grid grid--2">
        <section class="card">
            <h2>地点足迹汇总（<?= count($map['nodes']) ?> 处）</h2>
            <?php if (empty($map['nodes'])): ?>
                <p class="small muted">暂无可定位地点。请在家族资料填写“祖籍地”，或在人物档案与时间轴中补充省市地名。</p>
            <?php else: ?>
                <ul class="small" style="padding-left:1.1rem;line-height:1.8;">
                <?php foreach ($map['nodes'] as $node): ?>
                    <li style="margin-bottom:0.5rem;">
                        <strong><?= e((string) $node['place']) ?></strong>（<?= e((string) $node['province']) ?> · <?= (int) $node['count'] ?> 条记录）
                        <ul style="padding-left:1rem;margin-top:0.2rem;">
                            <?php foreach (array_slice($node['items'], 0, 5) as $item): ?>
                                <li class="muted"><?= e((string) $item['date']) ?> · <?= e((string) $item['label']) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="card">
            <h2>跨地迁徙轨迹（<?= count($map['routes']) ?> 段）</h2>
            <?php if (empty($map['routes'])): ?>
                <p class="small muted">当家族记录中出现两个及以上不同省市地点时，这里会自动按年代串联迁徙路线。</p>
            <?php else: ?>
                <ol class="small" style="padding-left:1.2rem;line-height:1.8;">
                <?php foreach ($map['routes'] as $rt): ?>
                    <li>
                        <strong><?= e((string) $rt['from']) ?> → <?= e((string) $rt['to']) ?></strong>
                        <?= !empty($rt['date']) ? '（' . e((string) $rt['date']) . ' 年）' : '' ?>
                        <span class="muted">· <?= e((string) $rt['label']) ?></span>
                    </li>
                <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </section>
    </div>
</div>
