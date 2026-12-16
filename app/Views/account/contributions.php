<?php
/** @var list<array<string,mixed>> $items */
?>
<div class="shell" style="padding:2.5rem 0;">
    <p class="eyebrow"><a class="text-link" href="<?= e(url('/dashboard')) ?>">个人数字记忆中心</a></p>
    <h1>我的贡献记录</h1>
    <p class="muted">这里只显示你本人参与建设、且当前仍有权限查看的资料贡献；不展示他人私密资源，也不形成公开排行榜。</p>
    <?php if (($items ?? []) === []): ?>
        <div class="empty"><p>还没有可查看的贡献记录。进入家族空间补充人物、档案、事件或审核 AI 结果后会记录在这里。</p></div>
    <?php else: ?>
        <table class="table">
            <thead><tr><th>时间</th><th>家族</th><th>贡献</th><th>资料</th><th>审核/结果</th></tr></thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td class="small"><?= e((string) $item['created_at']) ?></td>
                    <td><?= e((string) $item['family_name']) ?></td>
                    <td><?= e((string) $item['type_label']) ?></td>
                    <td><?php if ((string) ($item['resource_url'] ?? '') !== ''): ?><a class="text-link" href="<?= e(url((string) $item['resource_url'])) ?>"><?= e((string) $item['resource_title']) ?></a><?php else: ?><?= e((string) $item['resource_title']) ?><?php endif; ?></td>
                    <td class="small"><?= e((string) $item['review_status']) ?><?php if (!empty($item['result_note'])): ?> · <?= e((string) $item['result_note']) ?><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
