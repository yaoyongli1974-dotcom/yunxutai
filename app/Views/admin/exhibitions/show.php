<?php
$privacyLabels = ['private' => '私密', 'family' => '家族内', 'public' => '公开'];
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'exhibitions']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow"><a class="text-link" href="<?= e(url('/admin/exhibitions')) ?>">← 返回展馆列表</a></p>
                    <h1><?= e($exhibition['title']) ?></h1>
                    <p class="muted"><?= e($exhibition['family_name'] ? ('家族 · ' . $exhibition['family_name']) : '无归属家族') ?></p>
                </div>
                <div class="admin-actions">
                    <span class="admin-badge admin-badge--<?= e($exhibition['status']) ?>"><?= e(status_label($exhibition['status'])) ?></span>
                </div>
            </div>

            <div class="admin-panel">
                <div class="admin-panel__head"><h2>基本信息</h2></div>
                <dl class="admin-definition">
                    <div><dt>隐私</dt><dd><?= e($privacyLabels[$exhibition['privacy']] ?? $exhibition['privacy']) ?></dd></div>
                    <div><dt>创建者</dt><dd><?= e($exhibition['creator_name'] ?: '未知') ?></dd></div>
                    <div><dt>创建时间</dt><dd><?= e(format_datetime($exhibition['created_at'])) ?></dd></div>
                    <div><dt>展品数</dt><dd><?= count($items) ?></dd></div>
                </dl>
                <?php if (!empty($exhibition['description'])): ?>
                    <p class="muted" style="margin-top:1rem;"><?= nl2br(e(excerpt_text($exhibition['description'], 800))) ?></p>
                <?php endif; ?>
            </div>

            <div class="admin-panel">
                <div class="admin-panel__head"><h2>展品（<?= count($items) ?>）</h2></div>
                <?php if ($items === []): ?>
                    <p class="admin-empty">暂无展品。</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead><tr><th>展品</th><th>栏目</th><th>排序</th><th>说明</th></tr></thead>
                            <tbody>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td><?= e((string) $item['label']) ?></td>
                                    <td class="muted"><?= e((string) $item['section']) ?></td>
                                    <td class="muted"><?= (int) $item['sort_order'] ?></td>
                                    <td class="muted"><?= e((string) ($item['caption'] ?? '')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($exhibition['status'] !== 'offline'): ?>
                <div class="admin-panel admin-danger">
                    <h2>强制下线</h2>
                    <p class="muted">适用于违规、侵权或敏感内容的对外展览。下线后访客不可访问，保留全部数据可复核。</p>
                    <?php if (!empty($errors['reason'])): ?>
                        <div class="form-error" role="alert"><?= e($errors['reason']) ?></div>
                    <?php endif; ?>
                    <form class="form" method="post" action="<?= e(url('/admin/exhibitions/' . (int) $exhibition['id'] . '/offline')) ?>">
                        <?= csrf_field() ?>
                        <label class="field">
                            <span>下线理由（5–500 字）</span>
                            <textarea name="reason" maxlength="500" required placeholder="请写明已核实的事实与依据。"><?= e($old['reason'] ?? '') ?></textarea>
                        </label>
                        <div><button class="button button--danger" type="submit">确认强制下线</button></div>
                    </form>
                </div>
            <?php else: ?>
                <div class="admin-note">该展览已下线，访客不可访问。如需恢复，应由家族成员自行重新发布。</div>
            <?php endif; ?>
        </div>
    </div>
</section>
