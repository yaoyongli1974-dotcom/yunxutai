<?php
$privacyLabels = ['private' => '私密', 'unlisted' => '不公开收录', 'public' => '公开'];
$roleLabels = ['owner' => '创建者', 'admin' => '管理员', 'genealogy_editor' => '谱系编辑', 'archive_editor' => '档案编辑', 'member' => '成员', 'guest' => '访客'];
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'families']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow"><a class="text-link" href="<?= e(url('/admin/families')) ?>">← 返回家族列表</a></p>
                    <h1><?= e($family['name']) ?></h1>
                    <p class="muted"><?= e($family['slug']) ?><?= !empty($family['surname']) ? ' · ' . e($family['surname']) . '氏' : '' ?></p>
                </div>
                <div class="admin-actions">
                    <span class="admin-badge admin-badge--<?= e($family['status']) ?>"><?= e(status_label($family['status'])) ?></span>
                </div>
            </div>

            <div class="admin-stats">
                <div class="admin-stat"><strong><?= (int) $counts['members'] ?></strong><span>有效成员</span></div>
                <div class="admin-stat"><strong><?= (int) $counts['persons'] ?></strong><span>人物</span></div>
                <div class="admin-stat"><strong><?= (int) $counts['archives'] ?></strong><span>档案</span></div>
                <div class="admin-stat"><strong><?= (int) $counts['events'] ?></strong><span>大事记</span></div>
            </div>

            <div class="admin-panel">
                <div class="admin-panel__head">
                    <h2>基本信息</h2>
                    <p class="muted">创建于 <?= e(format_datetime($family['created_at'])) ?></p>
                </div>
                <dl class="admin-definition">
                    <div><dt>隐私设置</dt><dd><?= e($privacyLabels[$family['privacy']] ?? $family['privacy']) ?></dd></div>
                    <div><dt>创建者</dt><dd><?= e($family['owner_name'] ?: '未知') ?></dd></div>
                    <?php if (!empty($family['origin_place'])): ?><div><dt>发源地</dt><dd><?= e($family['origin_place']) ?></dd></div><?php endif; ?>
                </dl>
                <?php if (!empty($family['description'])): ?>
                    <p class="muted" style="margin-top:1rem;"><?= nl2br(e(excerpt_text($family['description'], 800))) ?></p>
                <?php endif; ?>
            </div>

            <div class="admin-panel">
                <div class="admin-panel__head"><h2>成员</h2></div>
                <?php if ($recentMembers === []): ?>
                    <p class="admin-empty">暂无成员。</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead><tr><th>成员</th><th>角色</th><th>加入时间</th></tr></thead>
                            <tbody>
                            <?php foreach ($recentMembers as $member): ?>
                                <tr>
                                    <td><strong><?= e($member['display_name']) ?></strong><p class="muted"><?= e($member['email']) ?></p></td>
                                    <td><?= e($roleLabels[$member['role']] ?? $member['role']) ?></td>
                                    <td class="muted"><?= e(format_datetime($member['joined_at'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($family['status'] === 'active'): ?>
                <div class="admin-panel admin-danger">
                    <h2>暂停家族空间</h2>
                    <p class="muted">适用于违规、侵权或存在身份争议等情形。暂停后成员暂时无法访问家族页面，但不会删除任何数据。</p>
                    <?php if (!empty($errors['reason'])): ?>
                        <div class="form-error" role="alert"><?= e($errors['reason']) ?></div>
                    <?php endif; ?>
                    <form class="form" method="post" action="<?= e(url('/admin/families/' . (int) $family['id'] . '/suspend')) ?>">
                        <?= csrf_field() ?>
                        <label class="field">
                            <span>暂停理由（5–500 字）</span>
                            <textarea name="reason" maxlength="500" required placeholder="请写明已核实的事实、依据与处理范围。"><?= e($old['reason'] ?? '') ?></textarea>
                        </label>
                        <div><button class="button button--danger" type="submit">确认暂停家族</button></div>
                    </form>
                </div>
            <?php else: ?>
                <div class="admin-panel">
                    <h2>恢复家族空间</h2>
                    <p class="muted">恢复后成员将重新按原有隐私设置访问家族页面。请确认暂停原因已消除。</p>
                    <form method="post" action="<?= e(url('/admin/families/' . (int) $family['id'] . '/restore')) ?>">
                        <?= csrf_field() ?>
                        <button class="button" type="submit">确认恢复家族</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>
