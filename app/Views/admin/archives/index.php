<?php
$statusOptions = ['' => '全部状态', 'active' => '在用', 'archived' => '已归档', 'delete_requested' => '待删除审批', 'deleted' => '已删除'];
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'archives']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">档案</p>
                    <h1>档案管理</h1>
                    <p class="muted">检索跨家族档案、查看详情并处置删除申请。</p>
                </div>
            </div>

            <form class="admin-filters" method="get" action="<?= e(url('/admin/archives')) ?>">
                <label class="field">
                    <span>搜索</span>
                    <input type="search" name="q" value="<?= e($filters['q']) ?>" maxlength="80" placeholder="档案标题">
                </label>
                <label class="field">
                    <span>状态</span>
                    <select name="status">
                        <?php foreach ($statusOptions as $value => $label): ?>
                            <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="button button--small" type="submit">筛选</button>
                <a class="button button--small button--ghost" href="<?= e(url('/admin/archives')) ?>">重置</a>
            </form>

            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>档案</th><th>家族</th><th>创建者</th><th>状态</th><th>创建时间</th><th>操作</th></tr></thead>
                    <tbody>
                    <?php if ($archives === []): ?>
                        <tr><td colspan="6" class="muted">没有符合条件的档案。</td></tr>
                    <?php endif; ?>
                    <?php foreach ($archives as $archive): ?>
                        <tr>
                            <td>
                                <a href="<?= e(url('/admin/archives/' . (int) $archive['id'])) ?>"><strong><?= e($archive['title']) ?></strong></a>
                                <p class="muted"><?= e($archive['archive_type']) ?></p>
                            </td>
                            <td>
                                <?php if (!empty($archive['family_id'])): ?>
                                    <a class="text-link" href="<?= e(url('/admin/families/' . (int) $archive['family_id'])) ?>"><?= e($archive['family_name'] ?: ('#' . (int) $archive['family_id'])) ?></a>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <td><?= e($archive['creator_name'] ?: '未知') ?></td>
                            <td><span class="admin-badge admin-badge--<?= e($archive['status']) ?>"><?= e(status_label($archive['status'])) ?></span></td>
                            <td class="muted"><?= e(format_datetime($archive['created_at'])) ?></td>
                            <td><a class="text-link" href="<?= e(url('/admin/archives/' . (int) $archive['id'])) ?>">查看详情</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php App\Core\View::partial('admin/_pagination', [
                'paginator' => $paginator,
                'path' => '/admin/archives',
                'query' => $query,
            ]); ?>
        </div>
    </div>
</section>
