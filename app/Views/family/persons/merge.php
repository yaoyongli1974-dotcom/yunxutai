<?php
/** @var array<string,mixed> $family */
/** @var list<array<string,mixed>> $persons */
/** @var list<string> $errors */
?>
<div class="shell" style="padding:2.5rem 0;max-width:760px;">
    <p class="eyebrow">人物管理</p><h1>合并重复人物</h1>
    <p class="muted">合并只迁移关联关系，被合并人物保留可追溯记录，不直接删除档案或纪念馆关联。合并前会保存可验证快照，若合并后人物或关联未再变更，可由家族管理员核对撤销。</p>
    <?php foreach ($errors as $error): ?><div class="banner banner--veil"><p><?= e($error) ?></p></div><?php endforeach; ?>
    <form class="form form--quiet" method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/persons/merge')) ?>" data-confirm="合并将写入可验证快照，可在合并历史中核对撤销；若合并后数据发生变化需人工处理。确认继续？">
        <?= csrf_field() ?>
        <label class="field">保留的主人物
            <select name="primary_id"><?php foreach ($persons as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?> #<?= (int) $p['id'] ?></option><?php endforeach; ?></select>
        </label>
        <label class="field">被合并人物
            <select name="duplicate_id"><?php foreach ($persons as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?> #<?= (int) $p['id'] ?></option><?php endforeach; ?></select>
        </label>
        <button class="button" type="submit">确认合并</button>
    </form>

    <?php if (($mergeCandidates ?? []) !== []): ?>
        <section class="card" style="margin-top:1.5rem;">
            <h2>待审核重复人物候选</h2>
            <table class="table"><thead><tr><th>人物</th><th>候选</th><th>原因</th><th>操作</th></tr></thead><tbody>
            <?php foreach ($mergeCandidates as $candidate): ?>
                <tr>
                    <td><?= e($candidate['person_name']) ?> #<?= (int) $candidate['person_id'] ?></td>
                    <td><?= e($candidate['candidate_name']) ?> #<?= (int) $candidate['candidate_person_id'] ?></td>
                    <td><?= e($candidate['reason']) ?></td>
                    <td>
                        <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/persons/merge-candidates/' . (int) $candidate['id'] . '/review')) ?>" style="display:inline;">
                            <?= csrf_field() ?><input type="hidden" name="decision" value="merge">
                            <button class="button button--small" type="submit">合并</button>
                        </form>
                        <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/persons/merge-candidates/' . (int) $candidate['id'] . '/review')) ?>" style="display:inline;">
                            <?= csrf_field() ?><input type="hidden" name="decision" value="reject">
                            <button class="button button--small" type="submit">忽略</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        </section>
    <?php endif; ?>

    <?php if (($mergeLogs ?? []) !== []): ?>
        <section class="card" style="margin-top:1.5rem;">
            <h2>合并历史与撤销</h2>
            <p class="small muted">仅当合并后数据仍与快照一致时允许撤销；若人物或关联已被修改，将拒绝自动撤销并提示人工处理。</p>
            <table class="table"><thead><tr><th>时间</th><th>主人物</th><th>被合并人物</th><th>状态</th><th>操作</th></tr></thead><tbody>
            <?php foreach ($mergeLogs as $log): ?>
                <tr>
                    <td><?= e((string) $log['created_at']) ?></td>
                    <td><?= e((string) ($log['primary_name'] ?? '')) ?> #<?= (int) $log['primary_id'] ?></td>
                    <td><?= e((string) ($log['duplicate_name'] ?? '')) ?> #<?= (int) $log['duplicate_id'] ?></td>
                    <td><?= e((string) $log['status']) ?></td>
                    <td>
                        <?php if ((string) $log['status'] === 'merged'): ?>
                            <form method="post" action="<?= e(url('/families/' . (int) $family['id'] . '/persons/merge/' . (int) $log['id'] . '/restore')) ?>" style="display:inline;">
                                <?= csrf_field() ?><button class="button button--small" type="submit">撤销合并</button>
                            </form>
                        <?php else: ?>
                            <span class="muted small">已撤销</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        </section>
    <?php endif; ?>
</div>
