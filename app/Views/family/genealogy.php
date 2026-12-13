<?php
/** @var array<string,mixed> $family */
/** @var array{persons:list<array<string,mixed>>,relations:list<array<string,mixed>>,truncated:bool} $tree */
/** @var int $focusId */
/** @var array<int,array{term:string,generation:int,path:string}> $kinship */
/** @var list<array<string,mixed>> $relations */
/** @var list<array<string,mixed>> $branches */
/** @var array<string,array<string,mixed>> $relationTypes */
?>
<div class="shell" style="padding:2.5rem 0;">
    <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:1rem;flex-wrap:wrap;margin-bottom:1rem;">
        <div>
            <p class="eyebrow">家族谱系</p>
            <h1 style="margin-bottom:0;"><?= e($family['name']) ?> · 世系与亲属称谓</h1>
        </div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <a class="button button--small" href="<?= e(url('/families/' . (int) $family['id'] . '/genealogy/book')) ?>">可印刷《家族世谱》</a>
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . (int) $family['id'] . '/genealogy/transfer')) ?>">GEDCOM / CSV 导入导出</a>
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . (int) $family['id'])) ?>">返回家族空间</a>
        </div>
    </div>
    <?php if ($tree['truncated']): ?><div class="notice-card"><p>人物较多，已按限制截取部分节点，请按人物定位查看局部谱系。</p></div><?php endif; ?>

    <?php $graphData = json_encode([
        'focus_id' => $focusId,
        'persons' => $tree['persons'] ?? [],
        'relations' => $tree['relations'] ?? [],
        'kinship' => $kinship,
        'graph_url' => url('/families/' . (int) $family['id'] . '/genealogy/graph'),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
    <section class="card">
        <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
            <h2>可交互世系图与称谓推算</h2>
            <div style="display:flex;gap:0.4rem;flex-wrap:wrap;align-items:center;">
                <?php if (!empty($tree['persons'])): ?>
                <label class="small muted" for="genealogy-focus-select">以谁的视角称呼：</label>
                <select id="genealogy-focus-select" data-genealogy-focus style="padding:0.25rem 0.5rem;">
                    <?php foreach ($tree['persons'] as $p): ?>
                        <option value="<?= (int) $p['id'] ?>" <?= (int) $p['id'] === $focusId ? 'selected' : '' ?>><?= e($p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
                <button type="button" class="button button--small button--ghost" data-graph-action="layout-tree">世系分层</button>
                <button type="button" class="button button--small button--ghost" data-graph-action="layout-circle">环形排布</button>
                <button type="button" class="button button--small button--ghost" data-graph-action="zoom-in" aria-label="放大">＋</button>
                <button type="button" class="button button--small button--ghost" data-graph-action="zoom-out" aria-label="缩小">－</button>
                <button type="button" class="button button--small button--ghost" data-graph-action="reset">重置</button>
            </div>
        </div>
        <div id="genealogy-graph" data-tree="<?= e((string) $graphData) ?>"></div>
        <p class="muted small" style="margin-top:0.5rem;">默认按辈分自上而下排布，朱红节点为当前观察视角（本人）；点击任意人物节点可切换称谓视角；拖动节点可微调位置，空白处拖动平移，滚轮缩放。</p>
    </section>

    <section class="card" style="margin-top:1rem;">
        <h2>当前视角亲属称谓对照</h2>
        <?php if (empty($tree['persons'])): ?>
            <p class="muted">家族暂未添加人物，请先在家族空间录入人物。</p>
        <?php else: ?>
            <table class="table" id="genealogy-kinship-table">
                <thead><tr><th>人物</th><th>相对辈分</th><th>称谓</th></tr></thead>
                <tbody>
                <?php foreach ($tree['persons'] as $p): ?>
                    <?php
                    $pid = (int) $p['id'];
                    $k = $kinship[$pid] ?? ['term' => '族人', 'generation' => 0, 'path' => ''];
                    $gen = (int) $k['generation'];
                    $genLabel = $gen === 0 ? '同辈' : ($gen < 0 ? '长 ' . abs($gen) . ' 辈' : '晚 ' . $gen . ' 辈');
                    ?>
                    <tr data-person-row="<?= $pid ?>">
                        <td><a href="<?= e(url('/families/' . (int) $family['id'] . '/persons/' . $pid)) ?>"><?= e($p['name']) ?></a></td>
                        <td><?= e($genLabel) ?></td>
                        <td><strong><?= e($k['term']) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="card" style="margin-top:1rem;">
        <h2>已确认人物关系</h2>
        <?php if ($tree['relations'] === []): ?><p class="muted">尚未有已确认的关系。提交关系并经管理员审核后显示在这里。</p><?php endif; ?>
        <ul>
        <?php foreach ($tree['relations'] as $rel): ?>
            <li><?= e($rel['person_a_name']) ?> → <?= e($relationTypes[$rel['relationship_type']]['label'] ?? $rel['relationship_type']) ?> → <?= e($rel['person_b_name']) ?></li>
        <?php endforeach; ?>
        </ul>
        <p class="small muted">当前显示 <?= count($tree['persons']) ?> 位人物、<?= count($tree['relations']) ?> 条已确认关系（按需加载）。</p>
    </section>

    <?php if ($canEdit): ?>
    <section class="card" style="margin-top:1rem;">
        <h2>提交关系候选</h2>
        <form class="form form--quiet" method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/genealogy/relationships')) ?>">
            <?= csrf_field() ?>
            <label class="field">人物 A
                <select name="person_a_id"><?php foreach ($tree['persons'] as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?></select>
            </label>
            <label class="field">关系（A 的视角）
                <select name="relationship_type"><?php foreach ($relationTypes as $key => $def): ?><option value="<?= e($key) ?>"><?= e($def['label']) ?></option><?php endforeach; ?></select>
            </label>
            <label class="field">人物 B
                <select name="person_b_id"><?php foreach ($tree['persons'] as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?></select>
            </label>
            <label class="field">备注 <input name="note" maxlength="255"></label>
            <button class="button" type="submit">提交审核</button>
        </form>
    </section>

    <section class="card" style="margin-top:1rem;">
        <h2>新增支系</h2>
        <form class="form form--quiet" method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/genealogy/branches')) ?>">
            <?= csrf_field() ?>
            <label class="field">名称 <input name="name" required maxlength="190"></label>
            <label class="field">上级支系（可空）
                <select name="parent_id">
                    <option value="">无</option>
                    <?php foreach ($branches as $branch): ?><option value="<?= (int) $branch['id'] ?>"><?= e($branch['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
            <button class="button button--small" type="submit">创建支系</button>
        </form>
    </section>

    <?php if ($branches !== []): ?>
    <section class="card" style="margin-top:1rem;">
        <h2>支系维护</h2>
        <table class="table"><thead><tr><th>支系</th><th>上级</th><th>操作</th></tr></thead><tbody>
        <?php
        $branchNames = [];
        foreach ($branches as $branch) { $branchNames[(int) $branch['id']] = (string) $branch['name']; }
        foreach ($branches as $branch):
            $bid = (int) $branch['id'];
        ?>
            <tr>
                <td>
                    <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/genealogy/branches/' . $bid . '/edit')) ?>" style="display:flex;gap:0.4rem;align-items:center;">
                        <?= csrf_field() ?>
                        <input name="name" value="<?= e($branch['name']) ?>" required maxlength="190" style="max-width:160px;">
                        <select name="parent_id">
                            <option value="">无上级</option>
                            <?php foreach ($branches as $parent): if ((int) $parent['id'] === $bid) { continue; } ?>
                                <option value="<?= (int) $parent['id'] ?>" <?= (int) $parent['id'] === (int) ($branch['parent_branch_id'] ?? 0) ? 'selected' : '' ?>><?= e($parent['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="button button--small button--ghost" type="submit">保存</button>
                    </form>
                </td>
                <td><?= e($branchNames[(int) ($branch['parent_branch_id'] ?? 0)] ?? '—') ?></td>
                <td>
                    <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/genealogy/branches/' . $bid . '/delete')) ?>" style="display:inline;" onsubmit="return confirm('删除支系不会删除人物，仅解除支系归属。确认删除？');">
                        <?= csrf_field() ?><button class="button button--small button--danger" type="submit">删除</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <section class="card" style="margin-top:1rem;">
        <h2>关系与审核</h2>
        <table class="table"><thead><tr><th>关系</th><th>状态</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($relations as $rel): ?>
            <tr>
                <td><?= e($rel['person_a_name']) ?> → <?= e($relationTypes[$rel['relationship_type']]['label'] ?? $rel['relationship_type']) ?> → <?= e($rel['person_b_name']) ?></td>
                <td><?= e($rel['status']) ?></td>
                <td>
                    <?php if ($canReview && in_array($rel['status'], ['pending', 'disputed'], true)): ?>
                        <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/genealogy/relationships/' . (int) $rel['id'] . '/review')) ?>" style="display:inline;">
                            <?= csrf_field() ?><input type="hidden" name="status" value="confirmed">
                            <button class="button button--small" type="submit">确认</button>
                        </form>
                        <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/genealogy/relationships/' . (int) $rel['id'] . '/review')) ?>" style="display:inline;">
                            <?= csrf_field() ?><input type="hidden" name="status" value="disputed">
                            <button class="button button--small button--ghost" type="submit">标记争议</button>
                        </form>
                    <?php endif; ?>
                    <?php if (in_array($rel['status'], ['pending', 'confirmed', 'disputed'], true)): ?>
                        <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/genealogy/relationships/' . (int) $rel['id'] . '/revoke')) ?>" style="display:inline;">
                            <?= csrf_field() ?><button class="button button--small button--ghost" type="submit">撤销</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
    </section>
</div>
<script src="<?= e(url('assets/js/genealogy.js')) ?>" defer></script>
