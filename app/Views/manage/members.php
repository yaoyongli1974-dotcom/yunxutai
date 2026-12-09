<?php
use App\Core\View;

$base = '/manage/memorials/' . (int) $memorial['id'];
$currentUserId = (int) (auth_user()['id'] ?? 0);
$inviteEmail = (string) ($old['email'] ?? '');
$inviteRole = (string) ($old['role'] ?? 'viewer');
?>
<div class="shell manage-shell">
    <?php View::partial('manage/_nav', ['memorial' => $memorial, 'active' => 'members']); ?>

    <div class="manage-main">
        <header class="manage-head">
            <div>
                <p class="eyebrow">成员与邀请</p>
                <h1>让家人一起维护</h1>
                <p class="muted" style="margin:0;">协作者可以补充内容与审核留言；亲友只能查看，不能修改。</p>
            </div>
        </header>

        <?php if (!empty($errors['form'])): ?>
            <div class="form-error" role="alert"><?= e($errors['form']) ?></div>
        <?php endif; ?>

        <section class="manage-section">
            <h2>邀请新成员</h2>
            <p class="manage-note" style="margin-top:-0.4rem;">
                邀请链接 7 天内有效。生成后请直接复制给受邀的家人，平台暂不代为发送邮件；留空邮箱则任何登录用户都可凭链接加入。
            </p>
            <form class="form manage-form manage-form--grid" method="post" action="<?= e(url($base . '/members/invite')) ?>">
                <?= csrf_field() ?>
                <label class="field">
                    <span>受邀邮箱（可选）</span>
                    <input type="email" name="email" value="<?= e($inviteEmail) ?>" maxlength="190" placeholder="用于备注，可留空">
                    <small class="field__hint">填写时仅作记录与提示，链接仍可被任何持有者使用。</small>
                    <?php if (!empty($errors['email'])): ?><small class="field__error"><?= e($errors['email']) ?></small><?php endif; ?>
                </label>
                <label class="field">
                    <span>角色</span>
                    <select name="role">
                        <option value="editor"<?= $inviteRole === 'editor' ? ' selected' : '' ?>>协作者 —— 可编辑内容、审核留言</option>
                        <option value="viewer"<?= $inviteRole === 'viewer' ? ' selected' : '' ?>>亲友 —— 仅可查看</option>
                    </select>
                    <?php if (!empty($errors['role'])): ?><small class="field__error"><?= e($errors['role']) ?></small><?php endif; ?>
                </label>
                <div class="field--wide">
                    <button class="button" type="submit">生成邀请链接</button>
                </div>
            </form>
        </section>

        <section class="manage-section">
            <h2>当前成员</h2>
            <table class="manage-table">
                <thead>
                <tr>
                    <th>成员</th>
                    <th>角色</th>
                    <th>最近登录</th>
                    <th>操作</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($members as $member): ?>
                    <?php
                    $isSelf = (int) $member['user_id'] === $currentUserId;
                    $roleValue = ($old['member_id'] ?? 0) === (int) $member['id'] && !empty($old['role'])
                        ? (string) $old['role']
                        : (string) $member['role'];
                    ?>
                    <tr>
                        <td>
                            <?= e($member['display_name']) ?>
                            <?php if ($isSelf): ?><span class="manage-pill">你</span><?php endif; ?>
                            <div class="manage-note"><?= e($member['email']) ?></div>
                        </td>
                        <td>
                            <?php if ($member['role'] === 'owner'): ?>
                                <span class="manage-pill">馆主</span>
                            <?php else: ?>
                                <form class="manage-table__actions" method="post" action="<?= e(url($base . '/members/' . (int) $member['id'] . '/role')) ?>">
                                    <?= csrf_field() ?>
                                    <select name="role" aria-label="修改 <?= e($member['display_name']) ?> 的角色">
                                        <option value="editor"<?= $roleValue === 'editor' ? ' selected' : '' ?>>协作者</option>
                                        <option value="viewer"<?= $roleValue === 'viewer' ? ' selected' : '' ?>>亲友</option>
                                    </select>
                                    <button class="button button--small button--ghost" type="submit">保存</button>
                                </form>
                                <?php if (($old['member_id'] ?? 0) === (int) $member['id'] && !empty($errors['role'])): ?>
                                    <small class="field__error"><?= e($errors['role']) ?></small>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td><?= e($member['last_login_at'] ? format_datetime($member['last_login_at']) : '尚未登录') ?></td>
                        <td>
                            <?php if ($member['role'] !== 'owner' && !$isSelf): ?>
                                <form method="post" action="<?= e(url($base . '/members/' . (int) $member['id'] . '/remove')) ?>" data-confirm="确认移除 <?= e($member['display_name']) ?>？移除后对方将无法再访问纪念馆管理。">
                                    <?= csrf_field() ?>
                                    <button class="button button--small button--danger" type="submit">移除</button>
                                </form>
                            <?php elseif ($member['role'] === 'owner'): ?>
                                <span class="manage-note">不可移除</span>
                            <?php else: ?>
                                <span class="manage-note">不能移除自己</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>

        <section class="manage-section">
            <h2>待接受的邀请</h2>
            <?php if ($invitations === []): ?>
                <p class="manage-empty">没有待接受的邀请。</p>
            <?php else: ?>
                <table class="manage-table">
                    <thead>
                    <tr>
                        <th>受邀人</th>
                        <th>角色</th>
                        <th>邀请链接</th>
                        <th>有效期至</th>
                        <th>操作</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($invitations as $invitation): ?>
                        <tr>
                            <td>
                                <?= e($invitation['email'] ?: '未指定邮箱') ?>
                                <div class="manage-note">由 <?= e($invitation['creator_name'] ?: '馆主') ?> 创建</div>
                            </td>
                            <td><?= e(role_label((string) $invitation['role'])) ?></td>
                            <td>
                                <input class="manage-invite-link" type="text" readonly value="<?= e($invitation['invite_url']) ?>" aria-label="邀请链接">
                                <div class="manage-note" style="display:flex;gap:0.6rem;align-items:center;flex-wrap:wrap;">
                                    <button class="button button--small button--ghost" type="button" data-copy="<?= e($invitation['invite_url']) ?>">复制链接</button>
                                    <a href="<?= e($invitation['invite_url']) ?>" target="_blank" rel="noopener">打开链接</a>
                                </div>
                            </td>
                            <td><?= e(format_datetime($invitation['expires_at'])) ?></td>
                            <td>
                                <form method="post" action="<?= e(url($base . '/invitations/' . (int) $invitation['id'] . '/revoke')) ?>" data-confirm="确认作废这条邀请？链接将立即失效。">
                                    <?= csrf_field() ?>
                                    <button class="button button--small button--danger" type="submit">作废</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>

        <section class="manage-section">
            <h2>长期托付 · 接任保管人</h2>
            <p class="manage-note" style="margin-top:-0.4rem;">
                提前指定一位可信赖的家人作为接任保管人；若未来长期无法登录维护，平台可据此协助家属核验并平滑交接。
            </p>
            <form class="form manage-form manage-form--grid" method="post" action="<?= e(url($base . '/steward')) ?>">
                <?= csrf_field() ?>
                <label class="field">
                    <span>接任保管人姓名</span>
                    <input type="text" name="steward_name" maxlength="80" required value="<?= e((string) ($steward['steward_name'] ?? '')) ?>">
                </label>
                <label class="field">
                    <span>联系邮箱</span>
                    <input type="email" name="steward_email" maxlength="190" required value="<?= e((string) ($steward['steward_email'] ?? '')) ?>">
                </label>
                <label class="field">
                    <span>与馆主/逝者关系</span>
                    <input type="text" name="relation" maxlength="80" placeholder="例如：女儿、弟弟" value="<?= e((string) ($steward['relation'] ?? '')) ?>">
                </label>
                <label class="field">
                    <span>长期未登录交接参考天数</span>
                    <input type="number" name="inactivity_days" min="90" max="1825" value="<?= (int) ($steward['inactivity_days'] ?? 365) ?>">
                </label>
                <label class="field field--wide">
                    <span>托付说明（选填）</span>
                    <textarea name="note" rows="2" maxlength="500" placeholder="可说明纪念馆资料备份方式或特别嘱托"><?= e((string) ($steward['note'] ?? '')) ?></textarea>
                </label>
                <div class="field--wide">
                    <button class="button button--small" type="submit">保存接任保管人</button>
                </div>
            </form>
        </section>

        <?php if (!empty($isOwner)): ?>
            <section class="manage-section">
                <h2>主动移交馆主身份</h2>
                <p class="manage-note" style="margin-top:-0.4rem;">
                    可将馆主身份移交给本馆其他有效成员。对方登录确认后生效，您本人将自动转为协作者，不会失去浏览和协作权限。
                </p>
                <?php
                $candidates = array_values(array_filter(
                    $members,
                    static fn (array $m): bool => (string) $m['role'] !== 'owner' && (int) $m['user_id'] !== $currentUserId
                ));
                ?>
                <?php if ($candidates === []): ?>
                    <p class="manage-empty">暂无可移交的成员。请先邀请家人加入纪念馆，再发起馆主移交。</p>
                <?php else: ?>
                    <form class="form manage-form" method="post" action="<?= e(url($base . '/transfer')) ?>" data-confirm="确认向该成员发起馆主移交？对方确认后您将成为协作者。" style="display:flex;gap:0.7rem;flex-wrap:wrap;align-items:end;">
                        <?= csrf_field() ?>
                        <label class="field" style="margin:0;min-width:16rem;">
                            <span>选择接任成员</span>
                            <select name="to_user_id" required>
                                <?php foreach ($candidates as $cand): ?>
                                    <option value="<?= (int) $cand['user_id'] ?>"><?= e((string) $cand['display_name']) ?>（<?= e((string) $cand['email']) ?>）</option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button class="button button--small button--ghost" type="submit">发起馆主移交</button>
                    </form>
                <?php endif; ?>

                <?php if (($pendingTransfers ?? []) !== []): ?>
                    <div style="margin-top:1rem;">
                        <?php foreach ($pendingTransfers as $tr): ?>
                            <div class="notice-card" style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;">
                                <p style="margin:0;">
                                    待确认移交：已向 <strong><?= e((string) $tr['to_name']) ?></strong>（<?= e((string) $tr['to_email']) ?>）发出邀请，有效期至 <?= e(format_datetime((string) $tr['expires_at'])) ?>。
                                </p>
                                <form method="post" action="<?= e(url($base . '/transfer/' . (int) $tr['id'] . '/cancel')) ?>">
                                    <?= csrf_field() ?>
                                    <button class="button button--small button--danger" type="submit">撤销移交</button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</div>
