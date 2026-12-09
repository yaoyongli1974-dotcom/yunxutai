<?php
/** @var array<string,mixed> $institution */
/** @var bool $canManage */
/** @var list<array<string,mixed>> $memorials */
/** @var list<array<string,mixed>> $families */
/** @var array<string,string> $declarations */
$instId = (int) $institution['id'];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">机构工作台 · B 端门户</p>
            <h1><?= e((string) ($institution['brand_title'] ?: $institution['name'])) ?></h1>
            <p class="small muted" style="margin:0;">机构标识：<code><?= e((string) $institution['slug']) ?></code></p>
        </div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <?php if (!empty($institution['public_enabled'])): ?>
                <a class="button button--small button--ghost" href="<?= e(url('/org/' . (string) $institution['slug'])) ?>">查看公开品牌页</a>
            <?php endif; ?>
            <?php if ($canManage): ?>
                <a class="button button--small button--ghost" href="<?= e(url('/institution/' . $instId . '/brand')) ?>">品牌配置</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="grid grid--3" style="margin-bottom:1.5rem;">
        <div class="card card--num"><div class="card__num"><?= count($memorials) ?></div><p class="small muted">代建/托管纪念馆</p></div>
        <div class="card card--num"><div class="card__num"><?= count($families) ?></div><p class="small muted">关联家族空间</p></div>
        <div class="card card--num"><div class="card__num"><?= !empty($institution['public_enabled']) ? '已开启' : '未公开' ?></div><p class="small muted">机构品牌展示页</p></div>
    </div>

    <section class="card" style="margin-bottom:1.5rem;">
        <h2>快捷代建纪念馆（默认私密，可随时移交家属）</h2>
        <form class="form" method="post" action="<?= e(url('/institution/' . $instId . '/memorials')) ?>">
            <?= csrf_field() ?>
            <div class="grid grid--4">
                <label class="field"><span>逝者姓名</span><input name="full_name" required maxlength="120"></label>
                <label class="field">
                    <span>性别</span>
                    <select name="gender" required>
                        <option value="unknown">未注明</option>
                        <option value="male">男</option>
                        <option value="female">女</option>
                    </select>
                </label>
                <label class="field"><span>纪念馆标题（选填）</span><input name="title" maxlength="190"></label>
                <label class="field">
                    <span>创建声明</span>
                    <select name="creator_declaration">
                        <?php foreach ($declarations as $k => $label): ?>
                            <option value="<?= e($k) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <input type="hidden" name="visibility" value="private">
            <input type="hidden" name="declaration" value="1">
            <label class="checkbox">
                <input type="checkbox" name="confirm_deceased" value="1" required>
                <span>本机构确认创建对象为已故人员，并已获得直系亲属授权委托</span>
            </label>
            <button class="button button--small" type="submit">创建代建纪念馆</button>
        </form>
    </section>

    <section class="card" style="margin-bottom:1.5rem;">
        <h2>机构名下纪念馆（<?= count($memorials) ?>）</h2>
        <?php if ($memorials === []): ?>
            <p class="muted">暂无机构代建纪念馆。</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>纪念馆</th><th>逝者</th><th>核验/状态</th><th>移交状态</th><th>操作</th></tr></thead>
                <tbody>
                <?php foreach ($memorials as $m): ?>
                    <tr>
                        <td><a class="text-link" href="<?= e(url('/manage/memorials/' . (int) $m['memorial_id'])) ?>"><?= e((string) $m['title']) ?></a></td>
                        <td><?= e((string) $m['full_name']) ?></td>
                        <td><?= e((string) $m['visibility']) ?> · <?= e((string) $m['verification_status']) ?></td>
                        <td><?= e((string) $m['handover_status']) ?></td>
                        <td>
                            <?php if ($canManage && $m['handover_status'] === 'managed'): ?>
                                <form method="post" action="<?= e(url('/institution/' . $instId . '/memorials/' . (int) $m['memorial_id'] . '/handover')) ?>" style="display:flex;gap:0.4rem;flex-wrap:wrap;">
                                    <?= csrf_field() ?>
                                    <input type="email" name="recipient_email" placeholder="受让家属邮箱" required style="padding:0.25rem 0.5rem;">
                                    <button class="button button--small button--ghost" type="submit">移交家属</button>
                                </form>
                            <?php else: ?>
                                <a class="text-link" href="<?= e(url('/m/' . (string) $m['slug'])) ?>">查看</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>关联家族空间（<?= count($families) ?>）</h2>
        <?php if ($families === []): ?>
            <p class="muted">尚未关联家族空间（由平台管理员在后台挂接）。</p>
        <?php else: ?>
            <ul>
                <?php foreach ($families as $f): ?>
                    <li><a class="text-link" href="<?= e(url('/families/' . (int) $f['id'])) ?>"><?= e((string) $f['name']) ?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>
