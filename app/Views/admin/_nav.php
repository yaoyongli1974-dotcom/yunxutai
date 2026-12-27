<?php
$active = $active ?? '';
$navGroups = [
    '运营概览' => [
        'dashboard' => ['/admin', '运营概览'],
    ],
    '内容与合规' => [
        'memorials' => ['/admin/memorials', '纪念馆'],
        'families' => ['/admin/families', '家族空间'],
        'archives' => ['/admin/archives', '档案'],
        'exhibitions' => ['/admin/exhibitions', '展馆'],
        'verifications' => ['/admin/verifications', '身份核验'],
        'moderation' => ['/admin/moderation', '内容审核'],
        'reports' => ['/admin/reports', '举报处理'],
        'claims' => ['/admin/claims', '申领管理'],
    ],
    '用户与申请' => [
        'users' => ['/admin/users', '用户'],
        'data-requests' => ['/admin/data-requests', '数据申请'],
        'services' => ['/admin/services', '服务申请'],
    ],
    'AI 运营' => [
        'ai-services' => ['/admin/ai-services', 'AI 服务与价格'],
        'ai-settings' => ['/admin/ai-settings', 'AI 大模型设置'],
        'ai-orders' => ['/admin/ai-orders', 'AI 订单'],
        'ai-jobs' => ['/admin/ai-jobs', 'AI 任务'],
    ],
    '系统' => [
        'site-settings' => ['/admin/site-settings', '站点基础信息'],
        'space-settings' => ['/admin/space-settings', '空间容量设置'],
        'oss-settings' => ['/admin/oss-settings', '对象存储（OSS）'],
        'payment-settings' => ['/admin/payment-settings', '支付接口设置'],
        'payment-transactions' => ['/admin/payment-transactions', '支付交易履约'],
        'storage-backends' => ['/admin/storage-backends', '存储池（扩容）'],
        'auth-settings' => ['/admin/auth-settings', '注册与登录设置'],
        'wechat-settings' => ['/admin/wechat-settings', '小程序与公众号'],
        'governance' => ['/admin/governance', '运维治理'],
        'institutions' => ['/admin/institutions', '机构管理'],
        'quotas' => ['/admin/quotas', '存储配额'],
        'logs' => ['/admin/logs', '操作日志'],
    ],
];
?>
<aside class="admin-nav" aria-label="后台导航">
    <p class="eyebrow">平台运营</p>
    <?php foreach ($navGroups as $groupLabel => $items): ?>
        <?php $groupActive = array_key_exists($active, $items); ?>
        <details class="admin-nav__group"<?= $groupActive ? ' open' : '' ?>>
            <summary><?= e($groupLabel) ?></summary>
            <nav>
                <?php foreach ($items as $key => [$path, $label]): ?>
                    <a href="<?= e(url($path)) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
                <?php endforeach; ?>
            </nav>
        </details>
    <?php endforeach; ?>
    <p class="admin-nav__note muted">
        所有处置均记录操作日志。涉及身份、授权与数据权益的事项，须先核验材料再处理。
    </p>
</aside>
