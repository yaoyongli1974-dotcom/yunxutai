<?php
$statusOptions = ['' => '全部状态', 'active' => '正常', 'suspended' => '已暂停', 'archived' => '已归档'];
$privacyLabels = ['private' => '私密', 'unlisted' => '不公开收录', 'public' => '公开'];
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'families']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">家族空间</p>
                    <h1>家族管理</h1>
                    <p class="muted">检索家族空间、查看成员结构与内容规模，处置违规或存在争议的家族。</p>
                </div>
            </div>

            <form class="admin-filters" method="get" action="<?= e(url('/admin/families')) ?>">
                <label class="field">
                    <span>搜索</span>
                    <input type="search" name="q" value="<?= e($filters['q']) ?>" maxlength="80" placeholder="家族名称或标识">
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
                <a class="button button--small button--ghost" href="<?= e(url('/admin/families')) ?>">重置</a>
            </form>

            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>家族</th><th>创建者</th><th>隐私</th><th>成员</th><th>状态</th><th>创建时间</th><th>操作</th></tr></thead>
                    <tbody>
                    <?php if ($families === []): ?>
                        <tr><td colspan="7" class="muted">没有符合条件的家族。</td></tr>
                    <?php endif; ?>
                    <?php foreach ($families as $family): ?>
                        <tr>
                            <td>
                                <a href="<?= e(url('/admin/families/' . (int) $family['id'])) ?>"><strong><?= e($family['name']) ?></strong></a>
                                <p class="muted"><?= e($family['slug']) ?></p>
                            </td>
                            <td><?= e($family['owner_name'] ?: '未知') ?></td>
                            <td><?= e($privacyLabels[$family['privacy']] ?? $family['privacy']) ?></td>
                            <td><?= (int) $family['member_count'] ?></td>
                            <td><span class="admin-badge admin-badge--<?= e($family['status']) ?>"><?= e(status_label($family['status'])) ?></span></td>
                            <td class="muted"><?= e(format_datetime($family['created_at'])) ?></td>
                            <td><a class="text-link" href="<?= e(url('/admin/families/' . (int) $family['id'])) ?>">查看详情</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php App\Core\View::partial('admin/_pagination', [
                'paginator' => $paginator,
                'path' => '/admin/families',
                'query' => $query,
            ]); ?>
        </div>
    </div>
</section>
