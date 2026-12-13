<?php
$fmt = static function (int $bytes): string {
    if ($bytes >= 1073741824) { return number_format($bytes / 1073741824, 2) . ' GB'; }
    if ($bytes >= 1048576) { return number_format($bytes / 1048576, 1) . ' MB'; }
    if ($bytes >= 1024) { return number_format($bytes / 1024, 0) . ' KB'; }
    return $bytes . ' B';
};
$typeLabel = ['user' => '个人空间', 'family' => '家族空间'];
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'quotas']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow"><a class="text-link" href="<?= e(url('/admin/quotas')) ?>">← 返回配额列表</a></p>
                    <h1>存储配额详情</h1>
                    <p class="muted"><?= e($label) ?></p>
                </div>
            </div>

            <div class="admin-panel">
                <div class="admin-panel__head"><h2>配额概览</h2></div>
                <dl class="admin-definition">
                    <div><dt>空间类型</dt><dd><?= e($typeLabel[$quota['owner_type']] ?? $quota['owner_type']) ?></dd></div>
                    <div><dt>套餐</dt><dd><?= e($quota['plan_name']) ?>（<?= e($quota['plan_slug']) ?>）</dd></div>
                    <div><dt>已用</dt><dd><?= e($fmt($quota['used_bytes'])) ?></dd></div>
                    <div><dt>配额</dt><dd><?= e($fmt($quota['quota_bytes'])) ?></dd></div>
                    <div><dt>占比</dt><dd><?= (int) $quota['percent'] ?>%</dd></div>
                    <div><dt>到期</dt><dd><?= e(!empty($quota['expires_at']) ? format_datetime($quota['expires_at']) : '长期') ?></dd></div>
                </dl>
                <p class="muted" style="margin-top:1rem;">配额调整应通过会员套餐与容量设置流程处理，本页仅供运营核查，不直接修改配额数据。</p>
            </div>
        </div>
    </div>
</section>
