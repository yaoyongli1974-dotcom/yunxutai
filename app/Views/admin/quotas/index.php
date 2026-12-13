<?php
$fmt = static function (int $bytes): string {
    if ($bytes >= 1073741824) { return number_format($bytes / 1073741824, 2) . ' GB'; }
    if ($bytes >= 1048576) { return number_format($bytes / 1048576, 1) . ' MB'; }
    if ($bytes >= 1024) { return number_format($bytes / 1024, 0) . ' KB'; }
    return $bytes . ' B';
};
$ownerOptions = ['' => '全部空间类型', 'user' => '个人空间', 'family' => '家族空间'];
$typeLabel = ['user' => '个人', 'family' => '家族'];
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'quotas']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">存储配额</p>
                    <h1>存储配额</h1>
                    <p class="muted">只读查看个人与家族空间的使用量、套餐与到期情况。</p>
                </div>
            </div>

            <form class="admin-filters" method="get" action="<?= e(url('/admin/quotas')) ?>">
                <label class="field">
                    <span>空间类型</span>
                    <select name="owner_type">
                        <?php foreach ($ownerOptions as $value => $label): ?>
                            <option value="<?= e($value) ?>"<?= $filters['owner_type'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    <span>空间 ID</span>
                    <input type="search" name="q" value="<?= e($filters['q']) ?>" maxlength="20" placeholder="按 owner_id 精确查询">
                </label>
                <button class="button button--small" type="submit">筛选</button>
                <a class="button button--small button--ghost" href="<?= e(url('/admin/quotas')) ?>">重置</a>
            </form>

            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>空间</th><th>类型</th><th>套餐</th><th>已用 / 配额</th><th>占比</th><th>到期</th><th>操作</th></tr></thead>
                    <tbody>
                    <?php if ($quotas === []): ?>
                        <tr><td colspan="7" class="muted">没有符合条件的配额记录。</td></tr>
                    <?php endif; ?>
                    <?php foreach ($quotas as $quota): ?>
                        <?php $key = $quota['owner_type'] . ':' . (int) $quota['owner_id']; ?>
                        <tr>
                            <td><strong><?= e($labels[$key] ?? ('#' . (int) $quota['owner_id'])) ?></strong></td>
                            <td><?= e($typeLabel[$quota['owner_type']] ?? $quota['owner_type']) ?></td>
                            <td><?= e((string) $quota['plan_slug']) ?></td>
                            <td class="muted"><?= e($fmt((int) $quota['used_bytes'])) ?> / <?= e($fmt((int) $quota['quota_bytes'])) ?></td>
                            <td class="muted"><?= (int) $quota['quota_bytes'] > 0 ? min(100, (int) round((int) $quota['used_bytes'] * 100 / (int) $quota['quota_bytes'])) : 100 ?>%</td>
                            <td class="muted"><?= e(!empty($quota['expires_at']) ? format_datetime($quota['expires_at']) : '长期') ?></td>
                            <td><a class="text-link" href="<?= e(url('/admin/quotas/' . $quota['owner_type'] . '/' . (int) $quota['owner_id'])) ?>">查看</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php App\Core\View::partial('admin/_pagination', [
                'paginator' => $paginator,
                'path' => '/admin/quotas',
                'query' => $query,
            ]); ?>
        </div>
    </div>
</section>
