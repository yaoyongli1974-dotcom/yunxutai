<?php
$privacyLabels = ['private' => '私密', 'family' => '家族内', 'public' => '公开'];
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'archives']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow"><a class="text-link" href="<?= e(url('/admin/archives')) ?>">← 返回档案列表</a></p>
                    <h1><?= e($archive['title']) ?></h1>
                    <p class="muted"><?= e($archive['family_name'] ? ('家族 · ' . $archive['family_name']) : '无归属家族') ?></p>
                </div>
                <div class="admin-actions">
                    <span class="admin-badge admin-badge--<?= e($archive['status']) ?>"><?= e(status_label($archive['status'])) ?></span>
                </div>
            </div>

            <div class="admin-panel">
                <div class="admin-panel__head"><h2>基本信息</h2></div>
                <dl class="admin-definition">
                    <div><dt>类型</dt><dd><?= e($archive['archive_type']) ?></dd></div>
                    <div><dt>隐私</dt><dd><?= e($privacyLabels[$archive['privacy']] ?? $archive['privacy']) ?></dd></div>
                    <div><dt>事件日期</dt><dd><?= e(format_date($archive['event_date'] ?? null) ?: '未填写') ?></dd></div>
                    <div><dt>地点</dt><dd><?= e($archive['location'] ?: '未填写') ?></dd></div>
                    <div><dt>创建者</dt><dd><?= e($archive['creator_name'] ?: '未知') ?></dd></div>
                    <div><dt>创建时间</dt><dd><?= e(format_datetime($archive['created_at'])) ?></dd></div>
                </dl>
                <?php if (!empty($archive['description'])): ?>
                    <p class="muted" style="margin-top:1rem;"><?= nl2br(e(excerpt_text($archive['description'], 1000))) ?></p>
                <?php endif; ?>
            </div>

            <div class="admin-panel">
                <div class="admin-panel__head"><h2>档案文件（<?= count($files) ?>）</h2></div>
                <?php if ($files === []): ?>
                    <p class="admin-empty">暂无文件。</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead><tr><th>文件</th><th>类型</th><th>大小</th><th>上传时间</th></tr></thead>
                            <tbody>
                            <?php foreach ($files as $file): ?>
                                <tr>
                                    <td><?= e($file['original_name'] ?? $file['storage_key'] ?? ('#' . (int) $file['id'])) ?></td>
                                    <td class="muted"><?= e($file['mime_type'] ?? '') ?></td>
                                    <td class="muted"><?= (int) ($file['size_bytes'] ?? 0) ?> B</td>
                                    <td class="muted"><?= e(format_datetime($file['created_at'] ?? null)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($archive['status'] === 'delete_requested'): ?>
                <div class="admin-panel admin-danger">
                    <h2>删除申请审批</h2>
                    <p class="muted">通过后档案将标记删除并进入物理文件清理流程；驳回则恢复为在用状态。二者均不在此页直接删除数据。</p>
                    <form method="post" action="<?= e(url('/admin/archives/' . (int) $archive['id'] . '/delete-decision')) ?>" style="display:flex;gap:0.6rem;flex-wrap:wrap;">
                        <?= csrf_field() ?>
                        <button class="button button--danger" type="submit" name="approve" value="1">通过删除申请</button>
                        <button class="button button--ghost" type="submit" name="approve" value="0">驳回并恢复</button>
                    </form>
                </div>
            <?php else: ?>
                <div class="admin-note">仅对待审批删除申请的档案提供处置入口。如需干预其他档案状态，应通过数据申请与家族协作流程处理。</div>
            <?php endif; ?>
        </div>
    </div>
</section>
