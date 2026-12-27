<?php
/**
 * 管理后台 · 支付交易与履约状态。
 *
 * 仅平台管理员可访问；展示交易与关联业务订单、履约状态、错误原因与最近审计。
 * 仅已支付且尚未完成履约的交易允许发起受控重试（POST + CSRF）。
 *
 * @var list<array<string,mixed>> $rows
 * @var string $status
 * @var string $fulfillmentStatus
 * @var string $q
 * @var App\Core\Paginator $paginator
 * @var int $total
 */

use App\Core\View;

$payStatusLabels = [
    'pending' => '待支付',
    'paid' => '已支付',
    'failed' => '支付失败',
    'refunded' => '已退款',
    'closed' => '已关闭',
];
$fulfillmentLabels = [
    'pending' => '待履约',
    'processing' => '履约处理中',
    'fulfilled' => '已履约',
    'failed' => '校验未通过',
    'recovery_required' => '待人工恢复',
    'not_required' => '无需履约',
];
$fulfillmentFilters = [
    '' => '全部履约状态',
    'recovery_required' => '待人工恢复',
    'failed' => '校验未通过',
    'pending' => '待履约',
    'fulfilled' => '已履约',
];
$payFilters = [
    '' => '全部支付状态',
    'pending' => '待支付',
    'paid' => '已支付',
    'failed' => '支付失败',
    'refunded' => '已退款',
    'closed' => '已关闭',
];
?>
<section class="section">
    <div class="shell admin-shell">
        <?php View::partial('admin/_nav', ['active' => 'payment-transactions']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">支付与商业化</p>
                    <h1>支付交易履约</h1>
                    <p class="muted small">用于核对每笔支付交易的业务履约结果。校验未通过或履约异常的交易会保留原始付款事实与失败原因；受控重试不会修改金额、币种、用户、渠道或支付状态。</p>
                </div>
                <a class="button button--small button--ghost" href="<?= e(url('/admin/payment-settings')) ?>">支付接口设置</a>
            </div>

            <div class="admin-filters">
                <?php foreach ($fulfillmentFilters as $key => $label): ?>
                    <?php $query = array_filter([
                        'fulfillment_status' => $key !== '' ? $key : null,
                        'status' => $status !== '' ? $status : null,
                        'q' => $q !== '' ? $q : null,
                    ], static fn ($v): bool => $v !== null); ?>
                    <a class="button button--small <?= $fulfillmentStatus === $key ? '' : 'button--ghost' ?>" href="<?= e(url('/admin/payment-transactions' . ($query !== [] ? '?' . http_build_query($query) : ''))) ?>"><?= e($label) ?></a>
                <?php endforeach; ?>
                <span class="muted small">累计 <?= (int) $total ?> 笔</span>
            </div>

            <div class="admin-panel" style="margin-bottom:1rem;">
                <form method="get" action="<?= e(url('/admin/payment-transactions')) ?>" class="admin-filters" style="align-items:center;">
                    <label class="field" style="margin:0;min-width:200px;">
                        <span class="field__label">交易号 / 渠道交易号</span>
                        <input type="text" name="q" value="<?= e($q) ?>" maxlength="80" placeholder="YXT... 或微信交易号">
                    </label>
                    <label class="field" style="margin:0;">
                        <span class="field__label">支付状态</span>
                        <select name="status">
                            <?php foreach ($payFilters as $key => $label): ?>
                                <option value="<?= e($key) ?>"<?= $status === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="field" style="margin:0;">
                        <span class="field__label">履约状态</span>
                        <select name="fulfillment_status">
                            <?php foreach ($fulfillmentFilters as $key => $label): ?>
                                <option value="<?= e($key) ?>"<?= $fulfillmentStatus === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="button button--small">筛选</button>
                </form>
            </div>

            <div class="admin-panel">
                <?php if ($rows === []): ?>
                    <p class="admin-empty">暂无符合条件的支付交易。</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead>
                                <tr>
                                    <th>交易号 / 用户</th>
                                    <th>业务订单</th>
                                    <th>金额 / 币种</th>
                                    <th>渠道 / 支付状态</th>
                                    <th>履约状态 / 错误</th>
                                    <th>时间 / 最近审计</th>
                                    <th>操作</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($rows as $row): ?>
                                <?php
                                $payStatus = (string) $row['status'];
                                $fulfillment = (string) ($row['fulfillment_status'] ?? 'pending');
                                $canRetry = $payStatus === 'paid' && !in_array($fulfillment, ['fulfilled', 'not_required'], true);
                                ?>
                                <tr>
                                    <td>
                                        <code><?= e((string) $row['trade_no']) ?></code>
                                        <?php if (!empty($row['provider_trade_no'])): ?>
                                            <br><span class="muted small">渠道单号：<?= e((string) $row['provider_trade_no']) ?></span>
                                        <?php endif; ?>
                                        <br><span class="muted small"><?= e((string) ($row['user_name'] ?? '')) ?> <?= e((string) ($row['user_email'] ?? '')) ?>（#<?= (int) $row['user_id'] ?>）</span>
                                    </td>
                                    <td>
                                        <?= e((string) ($row['biz_summary'] ?? '')) ?>
                                        <br><span class="muted small"><?= e((string) $row['biz_type']) ?> / biz_id=<?= (int) $row['biz_id'] ?></span>
                                    </td>
                                    <td><?= e(format_price((int) $row['amount_cents'])) ?><br><span class="muted small"><?= e((string) $row['currency']) ?></span></td>
                                    <td>
                                        <?= e((string) $row['provider']) ?>
                                        <br><span class="chip <?= $payStatus === 'paid' ? 'chip--accent' : ($payStatus === 'failed' ? 'chip--warn' : '') ?>"><?= e($payStatusLabels[$payStatus] ?? $payStatus) ?></span>
                                    </td>
                                    <td>
                                        <span class="chip <?= in_array($fulfillment, ['recovery_required', 'failed'], true) ? 'chip--warn' : ($fulfillment === 'fulfilled' ? 'chip--accent' : '') ?>">
                                            <?= e($fulfillmentLabels[$fulfillment] ?? $fulfillment) ?>
                                        </span>
                                        <?php if (!empty($row['fulfillment_error_code'])): ?>
                                            <br><span class="muted small"><?= e((string) $row['fulfillment_error_code']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($row['fulfillment_error'])): ?>
                                            <br><span class="muted small"><?= e((string) $row['fulfillment_error']) ?></span>
                                        <?php endif; ?>
                                        <br><span class="muted small">尝试 <?= (int) ($row['fulfillment_attempts'] ?? 0) ?> 次<?= !empty($row['fulfilled_at']) ? ' · ' . e((string) $row['fulfilled_at']) : '' ?></span>
                                    </td>
                                    <td class="muted small">
                                        <?= e((string) ($row['paid_at'] ?? $row['created_at'] ?? '')) ?>
                                        <?php if (!empty($row['recent_audits'])): ?>
                                            <br>
                                            <?php foreach ($row['recent_audits'] as $audit): ?>
                                                <?= e((string) $audit['action']) ?> · <?= e((string) $audit['created_at']) ?><br>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($canRetry): ?>
                                            <form method="post" action="<?= e(url('/admin/payment-transactions/' . rawurlencode((string) $row['trade_no']) . '/retry')) ?>" style="display:inline;">
                                                <?= csrf_field() ?>
                                                <button type="submit" class="button button--small">重试履约</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="muted small">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php View::partial('admin/_pagination', [
                        'paginator' => $paginator,
                        'path' => '/admin/payment-transactions',
                        'query' => array_filter([
                            'status' => $status !== '' ? $status : null,
                            'fulfillment_status' => $fulfillmentStatus !== '' ? $fulfillmentStatus : null,
                            'q' => $q !== '' ? $q : null,
                        ], static fn ($v): bool => $v !== null),
                    ]); ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
