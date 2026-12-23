<?php
/**
 * 管理后台 · 支付接口设置。
 *
 * 安全规范：APIv3 密钥只写不回显；商户私钥仅填服务器文件路径。
 *
 * @var array<string,mixed> $cfg
 * @var array<string,mixed> $old
 * @var array<string,string> $errors
 */

use App\Core\Csrf;

$val = static function (string $key, string $fallback = '') use ($old, $cfg): string {
    if (array_key_exists($key, $old)) {
        return (string) ($old[$key] ?? '');
    }
    return (string) ($cfg[$key] ?? $fallback);
};
$checked = static function (string $key) use ($old, $cfg): bool {
    if (array_key_exists($key, $old)) {
        return (string) $old[$key] === '1';
    }
    return (bool) ($cfg[$key] ?? false);
};
$err = static fn (string $key): string => isset($errors[$key]) ? '<p class="field__error">' . e((string) $errors[$key]) . '</p>' : '';
$wechatConfigured = !empty($cfg['wechat_configured']);
$commerceEnabled = $checked('commerce_enabled');
$driver = $val('payment_driver', (string) ($cfg['driver'] ?? 'demo'));
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'payment-settings']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">系统设置 / 商业化</p>
                    <h1>支付接口设置</h1>
                    <p class="muted small">管理在线商业化开关与微信支付 v3 Native 扫码商户参数。敏感密钥不会回传页面；保存后即时生效。</p>
                </div>
                <span class="badge"><?= $wechatConfigured ? '微信支付配置完整' : '微信支付未配置完整' ?></span>
            </div>

            <div class="admin-panel" style="margin-bottom:1.2rem;">
                <p class="field__label" style="margin-bottom:0.6rem;">当前生效状态概览</p>
                <div style="display:flex;gap:0.6rem;flex-wrap:wrap;font-size:0.9rem;">
                    <span class="badge">商业化入口：<?= $cfg['commerce_enabled'] ? '开启' : '关闭' ?></span>
                    <span class="badge">支付驱动：<?= e((string) $cfg['driver']) ?></span>
                    <span class="badge">微信支付：<?= $wechatConfigured ? '配置完整' : '缺少：' . e(implode('、', (array) $cfg['missing'])) ?></span>
                    <span class="badge">APIv3 密钥：<?= $cfg['api_v3_key_set'] ? '已配置（来自' . e((string) $cfg['api_v3_key_from']) . ' · ****' . e((string) $cfg['api_v3_key_tail']) . '）' : '未配置' ?></span>
                </div>
                <p class="muted small" style="margin:0.7rem 0 0;">生产环境已关闭商业化时可配置参数但不生效；开启商业化且选择 wechat 前必须保证配置完整。生产环境禁止 demo 支付。</p>
            </div>

            <?php if (($errors ?? []) !== []): ?>
                <div class="admin-alert admin-alert--error">
                    <ul>
                        <?php foreach (($errors ?? []) as $message): ?>
                            <li><?= e($message) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('/admin/payment-settings')) ?>" novalidate>
                <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">

                <div class="admin-panel">
                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">一、商业化与支付驱动</legend>
                        <label class="field" style="display:flex;align-items:flex-start;gap:0.6rem;">
                            <input type="checkbox" name="commerce_enabled" value="1" <?= $commerceEnabled ? 'checked' : '' ?> style="margin-top:0.35rem;">
                            <span>
                                <span class="field__label" style="display:block;">开启在线商业化入口</span>
                                <span class="field__hint muted small">关闭后用户无法进入收银台/下单，但基础纪念、家族记忆与现有存储配额不受影响。</span>
                            </span>
                        </label>
                        <label class="field" style="margin-top:0.8rem;">
                            <span class="field__label">支付驱动</span>
                            <select name="payment_driver">
                                <option value="demo" <?= $driver === 'demo' ? 'selected' : '' ?>>demo · 本地测试（生产禁止开启）</option>
                                <option value="wechat" <?= $driver === 'wechat' ? 'selected' : '' ?>>wechat · 微信支付 v3 Native 扫码</option>
                            </select>
                            <?= $err('payment_driver') ?>
                        </label>
                    </fieldset>

                    <fieldset class="field admin-subpanel" style="margin-top:1.2rem;">
                        <legend class="field__label">二、微信支付 v3 Native 商户参数</legend>
                        <p class="muted small">参数来自微信支付商户平台。回调地址需公网 HTTPS 可访问并指向本系统 <code>/payments/notify/wechat</code>。</p>
                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">AppID</span>
                                <input type="text" name="wechat_appid" value="<?= e($val('wechat_appid', (string) $cfg['appid'])) ?>" maxlength="64" autocomplete="off" placeholder="wx...">
                                <?= $err('wechat_appid') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">商户号 mchid</span>
                                <input type="text" name="wechat_mchid" value="<?= e($val('wechat_mchid', (string) $cfg['mchid'])) ?>" maxlength="20" autocomplete="off" placeholder="1230000109">
                                <?= $err('wechat_mchid') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">商户证书序列号</span>
                                <input type="text" name="wechat_merchant_serial" value="<?= e($val('wechat_merchant_serial', (string) $cfg['merchant_serial'])) ?>" maxlength="64" autocomplete="off">
                                <?= $err('wechat_merchant_serial') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">平台证书序列号 <em class="muted small">可选</em></span>
                                <input type="text" name="wechat_platform_serial" value="<?= e($val('wechat_platform_serial', (string) $cfg['platform_serial'])) ?>" maxlength="64" autocomplete="off">
                                <span class="field__hint muted small">配置后验签时会校验 <code>Wechatpay-Serial</code>。</span>
                                <?= $err('wechat_platform_serial') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">异步通知地址 Notify URL</span>
                                <input type="url" name="wechat_notify_url" value="<?= e($val('wechat_notify_url', (string) $cfg['notify_url'])) ?>" maxlength="255" placeholder="https://yunxutai.cn/payments/notify/wechat">
                                <?= $err('wechat_notify_url') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">API 基地址</span>
                                <input type="url" name="wechat_api_base" value="<?= e($val('wechat_api_base', (string) $cfg['api_base'])) ?>" maxlength="255">
                                <?= $err('wechat_api_base') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">请求超时（秒）</span>
                                <input type="number" name="wechat_timeout_seconds" min="3" max="60" step="1" value="<?= e($val('wechat_timeout_seconds', (string) $cfg['timeout_seconds'])) ?>">
                                <?= $err('wechat_timeout_seconds') ?>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset class="field admin-subpanel" style="margin-top:1.2rem;">
                        <legend class="field__label">三、密钥与证书文件路径</legend>
                        <p class="muted small">密钥仅保存在服务端，APIv3 密钥以加密方式落库，页面不回显。留空保持不变；勾选清除后回退环境变量。</p>
                        <div class="grid-2">
                            <div class="field">
                                <span class="field__label">APIv3 密钥 <em class="muted small"><?= $cfg['api_v3_key_set'] ? '已配置（' . e((string) $cfg['api_v3_key_from']) . ' · ****' . e((string) $cfg['api_v3_key_tail']) . '）' : '未配置' ?></em></span>
                                <input type="password" name="wechat_api_v3_key" value="" autocomplete="new-password" placeholder="<?= $cfg['api_v3_key_set'] ? '留空保持不变' : '输入 32 字节 APIv3 密钥' ?>" maxlength="32">
                                <?php if ($cfg['api_v3_key_set']): ?>
                                    <label class="muted small" style="display:flex;align-items:center;gap:0.4rem;margin-top:0.35rem;">
                                        <input type="checkbox" name="clear_wechat_api_v3_key" value="1"> 清除后台 APIv3 密钥（回退环境变量）
                                    </label>
                                <?php endif; ?>
                                <?= $err('wechat_api_v3_key') ?>
                            </div>
                            <label class="field">
                                <span class="field__label">商户私钥文件路径</span>
                                <input type="text" name="wechat_private_key_path" value="<?= e($val('wechat_private_key_path', (string) $cfg['private_key_path'])) ?>" maxlength="500" placeholder="/etc/yunxutai/wechat/apiclient_key.pem">
                                <span class="field__hint muted small">服务器本地 PEM 路径，建议权限 0600，仅运行用户可读。</span>
                                <?= $err('wechat_private_key_path') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">平台公钥文件路径</span>
                                <input type="text" name="wechat_platform_public_key_path" value="<?= e($val('wechat_platform_public_key_path', (string) $cfg['platform_public_key_path'])) ?>" maxlength="500" placeholder="/etc/yunxutai/wechat/platform_public_key.pem">
                                <?= $err('wechat_platform_public_key_path') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">或平台证书文件路径</span>
                                <input type="text" name="wechat_platform_cert_path" value="<?= e($val('wechat_platform_cert_path', (string) $cfg['platform_cert_path'])) ?>" maxlength="500" placeholder="/etc/yunxutai/wechat/wechatpay_cert.pem">
                                <span class="field__hint muted small">平台公钥与平台证书至少配置一项可读文件。</span>
                                <?= $err('wechat_platform_cert_path') ?>
                            </label>
                        </div>
                    </fieldset>

                    <div style="margin-top:1.2rem;display:flex;gap:0.6rem;align-items:center;flex-wrap:wrap;">
                        <button class="button" type="submit">保存支付接口设置</button>
                        <span class="muted small">保存会写入操作日志（不包含密钥）。</span>
                    </div>
                </div>
            </form>
        </div>
    </div>
</section>
