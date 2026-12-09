<?php
/** @var array<string,mixed> $family */
/** @var list<array<string,mixed>> $approvals */
/** @var array<string,string> $actions */
/** @var bool $isOwner */
/** @var int $currentUserId */
$familyId = (int) $family['id'];
$enabled = !empty($family['dual_approval_enabled']);
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">家族治理护栏</p>
            <h1><?= e((string) $family['name']) ?> · 高敏操作双人共审</h1>
        </div>
        <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId)) ?>">返回家族空间</a>
    </div>

    <section class="card" style="margin-bottom:1.25rem;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;">
            <div>
                <h2 style="margin-bottom:0.25rem;">双人共审状态：<?= $enabled ? '已开启' : '未开启' ?></h2>
                <p class="small muted">开启后，家族高敏感操作（变更家族公开/私密、归档重要档案、授予负责人权限）由一位管理员发起后，必须由另一位不同的管理员复核通过方可生效。</p>
            </div>
            <?php if ($isOwner): ?>
                <form method="post" action="<?= e(url('/families/' . $familyId . '/approvals/toggle')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="enabled" value="<?= $enabled ? '0' : '1' ?>">
                    <button class="button button--small <?= $enabled ? 'button--ghost' : '' ?>" type="submit"><?= $enabled ? '关闭双人共审' : '开启双人共审' ?></button>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <section class="card" style="margin-bottom:1.25rem;">
        <h2>发起高敏操作共审提案</h2>
        <form class="form" method="post" action="<?= e(url('/families/' . $familyId . '/approvals')) ?>">
            <?= csrf_field() ?>
            <div class="grid grid--3">
                <label class="field">
                    <span>操作类型</span>
                    <select name="action_type" required>
                        <?php foreach ($actions as $k => $label): ?>
                            <option value="<?= e($k) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    <span>目标 ID（档案/成员 ID，改家族隐私可填 0）</span>
                    <input type="number" name="target_id" min="0" value="0">
                </label>
                <label class="field">
                    <span>参数（改家族隐私填 public 或 private）</span>
                    <input type="text" name="privacy" placeholder="private / public">
                </label>
            </div>
            <label class="field">
                <span>操作原因与背景说明（300 字以内）</span>
                <input type="text" name="reason" required maxlength="300" placeholder="说明为何执行此变更，方便第二位管理员核对">
            </label>
            <button class="button button--small" type="submit">提交共审提案</button>
        </form>
    </section>

    <section class="card">
        <h2>共审提案记录</h2>
        <?php if ($approvals === []): ?>
            <p class="small muted">暂无高敏操作共审记录。</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>操作</th><th>发起人与理由</th><th>状态</th><th>复核操作</th></tr></thead>
                    <tbody>
                    <?php foreach ($approvals as $ap): ?>
                        <tr>
                            <td>
                                <strong><?= e($actions[$ap['action_type']] ?? (string) $ap['action_type']) ?></strong><br>
                                <span class="small muted">目标 #<?= (int) $ap['target_id'] ?> · 截止 <?= e(substr((string) $ap['expires_at'], 0, 10)) ?></span>
                            </td>
                            <td class="small">
                                <?= e((string) $ap['requester_name']) ?>：<?= e((string) $ap['reason']) ?>
                                <?php if (!empty($ap['approver_name'])): ?>
                                    <div class="muted">复核人：<?= e((string) $ap['approver_name']) ?> <?= !empty($ap['review_note']) ? '（' . e((string) $ap['review_note']) . '）' : '' ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span class="chip"><?= e((string) $ap['status']) ?></span></td>
                            <td>
                                <?php if ((string) $ap['status'] === 'pending' && (int) $ap['requested_by'] !== $currentUserId): ?>
                                    <form method="post" action="<?= e(url('/families/' . $familyId . '/approvals/' . (int) $ap['id'] . '/review')) ?>" style="display:inline-flex;gap:0.35rem;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="decision" value="approve">
                                        <button class="button button--small" type="submit">同意执行</button>
                                    </form>
                                    <form method="post" action="<?= e(url('/families/' . $familyId . '/approvals/' . (int) $ap['id'] . '/review')) ?>" style="display:inline-flex;gap:0.35rem;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="decision" value="reject">
                                        <button class="button button--small button--ghost" type="submit">驳回</button>
                                    </form>
                                <?php elseif ((string) $ap['status'] === 'pending'): ?>
                                    <span class="small muted">等待另一位管理员复核</span>
                                <?php else: ?>
                                    <span class="small muted">已结案</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
