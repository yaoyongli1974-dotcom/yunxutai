<?php
/** @var list<array<string,mixed>> $institutions */
/** @var array<int,list<array<string,mixed>>> $familiesByInst */
/** @var array<int,list<array<string,mixed>>> $membersByInst */
/** @var list<array<string,mixed>> $unassignedFamilies */
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'institutions']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">机构租户</p>
                    <h1>机构管理</h1>
                    <p class="muted">管理合作纪念园区或服务机构、机构成员以及与家族的显式关联关系。</p>
                </div>
            </div>

            <div class="admin-note" style="margin-bottom:1.25rem;">
                机构与家族通过显式关联表挂载，不改变任何家族内部的隐私设置与成员角色，也不存在任何隐式接管。
            </div>

            <section class="card" style="margin-bottom:1.5rem;">
                <h2>新建合作机构</h2>
                <form class="form" method="post" action="<?= e(url('/admin/institutions')) ?>" style="max-width:36rem;">
                    <?= csrf_field() ?>
                    <div class="grid grid--2">
                        <label class="field">
                            <span>机构名称</span>
                            <input type="text" name="name" required maxlength="190" placeholder="如：青松纪念园">
                        </label>
                        <label class="field">
                            <span>机构标识（Slug）</span>
                            <input type="text" name="slug" required maxlength="64" placeholder="如：qingsong-park">
                        </label>
                    </div>
                    <label class="field">
                        <span>联系方式 / 备注（选填）</span>
                        <input type="text" name="contact" maxlength="200" placeholder="联系人与电话">
                    </label>
                    <button class="button button--small" type="submit">创建机构</button>
                </form>
            </section>

            <?php if ($institutions === []): ?>
                <div class="card"><p class="muted">暂无已创建的合作机构。</p></div>
            <?php else: ?>
                <?php foreach ($institutions as $inst): ?>
                    <?php
                    $iid = (int) $inst['id'];
                    $attached = $familiesByInst[$iid] ?? [];
                    $members = $membersByInst[$iid] ?? [];
                    $cfg = json_decode((string) ($inst['config_json'] ?? ''), true);
                    ?>
                    <section class="card" style="margin-bottom:1.25rem;">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;">
                            <div>
                                <h2 style="margin-bottom:0.25rem;"><?= e((string) $inst['name']) ?> <code class="small"><?= e((string) $inst['slug']) ?></code></h2>
                                <p class="small muted">
                                    状态：<strong><?= e(['active' => '正常启用', 'suspended' => '暂停服务', 'disabled' => '已停用'][(string) $inst['status']] ?? (string) $inst['status']) ?></strong> ·
                                    成员 <?= (int) $inst['member_count'] ?> 人 ·
                                    关联家族 <?= (int) $inst['family_count'] ?> 个
                                    <?php if (is_array($cfg) && !empty($cfg['contact'])): ?> · 联系：<?= e((string) $cfg['contact']) ?><?php endif; ?>
                                </p>
                            </div>
                            <form method="post" action="<?= e(url('/admin/institutions/' . $iid . '/status')) ?>">
                                <?= csrf_field() ?>
                                <?php $nextStatus = (string) $inst['status'] === 'active' ? 'suspended' : 'active'; ?>
                                <input type="hidden" name="status" value="<?= e($nextStatus) ?>">
                                <button class="button button--small button--ghost" type="submit"><?= $nextStatus === 'suspended' ? '暂停机构' : '恢复启用' ?></button>
                            </form>
                        </div>

                        <div class="grid grid--2" style="margin-top:1rem;">
                            <div>
                                <h3 style="font-size:1rem;">已关联家族</h3>
                                <?php if ($attached === []): ?>
                                    <p class="small muted">暂未关联家族。</p>
                                <?php else: ?>
                                    <ul class="small" style="padding-left:1.1rem;">
                                    <?php foreach ($attached as $fam): ?>
                                        <li style="margin-bottom:0.35rem;">
                                            <?= e((string) $fam['name']) ?> (<code>#<?= (int) $fam['id'] ?></code>)
                                            <form method="post" action="<?= e(url('/admin/institutions/' . $iid . '/families/detach')) ?>" style="display:inline;margin-left:0.4rem;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="family_id" value="<?= (int) $fam['id'] ?>">
                                                <button class="button button--small button--ghost" type="submit">解除</button>
                                            </form>
                                        </li>
                                    <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>

                                <?php if ((string) $inst['status'] === 'active' && $unassignedFamilies !== []): ?>
                                    <form method="post" action="<?= e(url('/admin/institutions/' . $iid . '/families')) ?>" style="display:flex;gap:0.4rem;margin-top:0.6rem;flex-wrap:wrap;">
                                        <?= csrf_field() ?>
                                        <select name="family_id" required>
                                            <option value="">选择未归属家族…</option>
                                            <?php foreach ($unassignedFamilies as $uf): ?>
                                                <option value="<?= (int) $uf['id'] ?>">#<?= (int) $uf['id'] ?> · <?= e((string) $uf['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="button button--small" type="submit">挂载家族</button>
                                    </form>
                                <?php endif; ?>
                            </div>

                            <div>
                                <h3 style="font-size:1rem;">机构成员</h3>
                                <ul class="small" style="padding-left:1.1rem;">
                                <?php foreach ($members as $m): ?>
                                    <li><?= e((string) $m['display_name']) ?> (<?= e((string) $m['email']) ?>) · <strong><?= e((string) $m['role']) ?></strong></li>
                                <?php endforeach; ?>
                                </ul>
                                <?php if ((string) $inst['status'] === 'active'): ?>
                                    <form method="post" action="<?= e(url('/admin/institutions/' . $iid . '/members')) ?>" style="display:flex;gap:0.4rem;margin-top:0.6rem;flex-wrap:wrap;">
                                        <?= csrf_field() ?>
                                        <input type="email" name="email" required placeholder="用户邮箱" style="flex:1;min-width:140px;">
                                        <select name="role">
                                            <option value="member">member</option>
                                            <option value="admin">admin</option>
                                            <option value="owner">owner</option>
                                        </select>
                                        <button class="button button--small" type="submit">添加成员</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</section>
