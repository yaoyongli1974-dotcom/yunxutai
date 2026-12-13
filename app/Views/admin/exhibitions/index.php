<?php
$statusOptions = ['' => '全部状态', 'draft' => '草稿', 'review' => '待审', 'published' => '已发布', 'offline' => '已下线'];
$privacyLabels = ['private' => '私密', 'family' => '家族内', 'public' => '公开'];
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'exhibitions']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">展馆</p>
                    <h1>展馆管理</h1>
                    <p class="muted">检索数字展览、查看内容并强制下线违规对外展览。</p>
                </div>
            </div>

            <form class="admin-filters" method="get" action="<?= e(url('/admin/exhibitions')) ?>">
                <label class="field">
                    <span>搜索</span>
                    <input type="search" name="q" value="<?= e($filters['q']) ?>" maxlength="80" placeholder="展览标题">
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
                <a class="button button--small button--ghost" href="<?= e(url('/admin/exhibitions')) ?>">重置</a>
            </form>

            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>展览</th><th>家族</th><th>隐私</th><th>状态</th><th>创建时间</th><th>操作</th></tr></thead>
                    <tbody>
                    <?php if ($exhibitions === []): ?>
                        <tr><td colspan="6" class="muted">没有符合条件的展览。</td></tr>
                    <?php endif; ?>
                    <?php foreach ($exhibitions as $exhibition): ?>
                        <tr>
                            <td><a href="<?= e(url('/admin/exhibitions/' . (int) $exhibition['id'])) ?>"><strong><?= e($exhibition['title']) ?></strong></a></td>
                            <td>
                                <?php if (!empty($exhibition['family_id'])): ?>
                                    <a class="text-link" href="<?= e(url('/admin/families/' . (int) $exhibition['family_id'])) ?>"><?= e($exhibition['family_name'] ?: ('#' . (int) $exhibition['family_id'])) ?></a>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <td><?= e($privacyLabels[$exhibition['privacy']] ?? $exhibition['privacy']) ?></td>
                            <td><span class="admin-badge admin-badge--<?= e($exhibition['status']) ?>"><?= e(status_label($exhibition['status'])) ?></span></td>
                            <td class="muted"><?= e(format_datetime($exhibition['created_at'])) ?></td>
                            <td><a class="text-link" href="<?= e(url('/admin/exhibitions/' . (int) $exhibition['id'])) ?>">查看详情</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php App\Core\View::partial('admin/_pagination', [
                'paginator' => $paginator,
                'path' => '/admin/exhibitions',
                'query' => $query,
            ]); ?>
        </div>
    </div>
</section>
