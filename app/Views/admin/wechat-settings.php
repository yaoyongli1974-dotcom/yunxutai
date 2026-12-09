<?php
/**
 * 管理后台 · 微信小程序与微信公众号设置。
 *
 * 安全规范：
 * - AppSecret、服务器 Token 与 EncodingAESKey 等敏感凭据永不回传页面；
 * - 留空保持不变，勾选清空回退 .env 默认配置；
 * - 微信登录总开关与自动建号开关可在「注册与登录设置」统一调整。
 */

use App\Core\Csrf;

/** @var array<string,mixed> $cfg */
/** @var array<string,mixed> $old */
/** @var array<string,string> $errors */
/** @var array<string,string> $urls */
/** @var array<string,bool> $authFlags */

$val = static function (string $key, string $fallback = '') use ($old, $cfg): string {
    if (array_key_exists($key, $old)) {
        return (string) ($old[$key] ?? '');
    }
    return (string) ($cfg[$key] ?? $fallback);
};
$boolVal = static function (string $key) use ($old, $cfg): bool {
    if (array_key_exists($key, $old)) {
        return filter_var($old[$key], FILTER_VALIDATE_BOOL);
    }
    return (bool) ($cfg[$key] ?? false);
};
$err = static fn (string $key): string => isset($errors[$key]) ? '<p class="field__error">' . e((string) $errors[$key]) . '</p>' : '';
$miniappConfigured = trim((string) $cfg['appid']) !== '' && !empty($cfg['secret_set']);
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'wechat-settings']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">微信生态配置</p>
                    <h1>微信小程序与公众号设置</h1>
                    <p class="muted small">集中管理微信小程序基础参数、订阅消息与消息推送密钥，以及微信公众号服务器对接、网页授权登录和模板消息配置。</p>
                </div>
                <a class="button button--small button--ghost" href="<?= e(url('/admin/auth-settings')) ?>">注册与登录设置</a>
            </div>

            <div class="admin-panel" style="margin-bottom:1.2rem;">
                <p class="field__label" style="margin-bottom:0.6rem;">当前生效状态概览</p>
                <div style="display:flex;gap:0.6rem;flex-wrap:wrap;font-size:0.9rem;">
                    <span class="badge">小程序：<?= $miniappConfigured ? '已配置 AppID/Secret' : '未完整配置' ?></span>
                    <span class="badge">小程序订阅驱动：<?= e((string) $cfg['subscribe_driver']) ?></span>
                    <span class="badge">公众号：<?= $cfg['oa_enabled'] ? '已启用（' . e($cfg['oa_type'] === 'subscription' ? '订阅号' : '服务号') . '）' : '未启用' ?></span>
                    <span class="badge">公众号网页授权：<?= ($cfg['oa_enabled'] && $cfg['oa_oauth_enabled']) ? '开启' : '关闭' ?></span>
                    <span class="badge">公众号模板消息：<?= e((string) $cfg['oa_template_driver']) ?></span>
                    <span class="badge">微信登录总开关：<?= $authFlags['wechat_login_enabled'] ? '开启' : '关闭' ?></span>
                </div>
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

            <div class="admin-panel">
                <form method="post" action="<?= e(url('/admin/wechat-settings')) ?>" novalidate>
                    <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">一、微信小程序设置</legend>
                        <p class="muted small">用于小程序端静默登录（jscode2session）、扫码确认登录与纪念日/提醒订阅消息发送。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">小程序显示名称</span>
                                <input type="text" name="miniapp_name" value="<?= e($val('miniapp_name', '云叙台')) ?>" maxlength="60" placeholder="云叙台">
                                <?= $err('miniapp_name') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">小程序原始 ID（可选）</span>
                                <input type="text" name="miniapp_original_id" value="<?= e($val('miniapp_original_id')) ?>" maxlength="64" placeholder="gh_xxxxxxxxxxxx">
                                <?= $err('miniapp_original_id') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">微信小程序 AppID</span>
                                <input type="text" name="appid" value="<?= e($val('appid')) ?>" maxlength="100" placeholder="wx...">
                                <?= $err('appid') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">
                                    微信小程序 AppSecret
                                    <?php if ($cfg['secret_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['secret_from']) ?> · ****<?= e((string) $cfg['secret_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="secret" value="" autocomplete="new-password" placeholder="<?= $cfg['secret_set'] ? '留空保持不变' : '输入小程序 AppSecret' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_secret" value="1">
                                    <span class="muted small">清空小程序 AppSecret（回退 .env）</span>
                                </label>
                                <?= $err('secret') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">默认跳转版本环境</span>
                                <select name="miniapp_env_version">
                                    <option value="release" <?= $val('miniapp_env_version', 'release') === 'release' ? 'selected' : '' ?>>release · 正式版</option>
                                    <option value="trial" <?= $val('miniapp_env_version', 'release') === 'trial' ? 'selected' : '' ?>>trial · 体验版</option>
                                    <option value="develop" <?= $val('miniapp_env_version', 'release') === 'develop' ? 'selected' : '' ?>>develop · 开发版</option>
                                </select>
                                <?= $err('miniapp_env_version') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">小程序码图片 URL（可选，用于公开引流展示）</span>
                                <input type="text" name="miniapp_qrcode_url" value="<?= e($val('miniapp_qrcode_url')) ?>" maxlength="255" placeholder="https://example.com/miniapp-qr.png 或 /assets/...">
                                <?= $err('miniapp_qrcode_url') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">小程序订阅消息发送驱动</span>
                                <select name="subscribe_driver">
                                    <option value="log" <?= $val('subscribe_driver', 'log') === 'log' ? 'selected' : '' ?>>log · 本地模拟日志</option>
                                    <option value="api" <?= $val('subscribe_driver', 'log') === 'api' ? 'selected' : '' ?>>api · 微信官方 subscribe/send 接口</option>
                                    <option value="none" <?= $val('subscribe_driver', 'log') === 'none' ? 'selected' : '' ?>>none · 停用订阅消息</option>
                                </select>
                                <?= $err('subscribe_driver') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">订阅消息默认模板 ID</span>
                                <input type="text" name="subscribe_template_id" value="<?= e($val('subscribe_template_id', 'yxt_anniversary_remind')) ?>" maxlength="100" placeholder="yxt_anniversary_remind">
                                <?= $err('subscribe_template_id') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">
                                    消息推送 Token（可选）
                                    <?php if ($cfg['miniapp_msg_token_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['miniapp_msg_token_from']) ?> · ****<?= e((string) $cfg['miniapp_msg_token_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="miniapp_msg_token" value="" autocomplete="new-password" placeholder="<?= $cfg['miniapp_msg_token_set'] ? '留空保持不变' : '小程序后台消息推送 Token' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_miniapp_msg_token" value="1">
                                    <span class="muted small">清空 Token</span>
                                </label>
                                <?= $err('miniapp_msg_token') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">
                                    消息推送 EncodingAESKey（可选，43 位）
                                    <?php if ($cfg['miniapp_msg_aes_key_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['miniapp_msg_aes_key_from']) ?> · ****<?= e((string) $cfg['miniapp_msg_aes_key_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="miniapp_msg_aes_key" value="" autocomplete="new-password" placeholder="<?= $cfg['miniapp_msg_aes_key_set'] ? '留空保持不变' : '43 位字母数字' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_miniapp_msg_aes_key" value="1">
                                    <span class="muted small">清空 EncodingAESKey</span>
                                </label>
                                <?= $err('miniapp_msg_aes_key') ?>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">二、微信公众号设置</legend>
                        <p class="muted small">支持微信公众平台服务器签名验证与自动回复、微信内 H5 网页授权登录以及公众号模板消息推送。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">启用微信公众号对接</span>
                                <select name="oa_enabled">
                                    <option value="1" <?= $boolVal('oa_enabled') ? 'selected' : '' ?>>启用</option>
                                    <option value="0" <?= !$boolVal('oa_enabled') ? 'selected' : '' ?>>停用</option>
                                </select>
                                <?= $err('oa_enabled') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">公众号类型</span>
                                <select name="oa_type">
                                    <option value="service" <?= $val('oa_type', 'service') === 'service' ? 'selected' : '' ?>>服务号（支持网页授权与模板消息）</option>
                                    <option value="subscription" <?= $val('oa_type', 'service') === 'subscription' ? 'selected' : '' ?>>订阅号（支持关注/消息自动回复）</option>
                                </select>
                                <?= $err('oa_type') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">公众号名称</span>
                                <input type="text" name="oa_name" value="<?= e($val('oa_name', '云叙台')) ?>" maxlength="60" placeholder="云叙台">
                                <?= $err('oa_name') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">公众号原始 ID（可选）</span>
                                <input type="text" name="oa_original_id" value="<?= e($val('oa_original_id')) ?>" maxlength="64" placeholder="gh_xxxxxxxxxxxx">
                                <?= $err('oa_original_id') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">公众号 AppID</span>
                                <input type="text" name="oa_appid" value="<?= e($val('oa_appid')) ?>" maxlength="100" placeholder="wx...">
                                <?= $err('oa_appid') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">
                                    公众号 AppSecret
                                    <?php if ($cfg['oa_secret_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['oa_secret_from']) ?> · ****<?= e((string) $cfg['oa_secret_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="oa_secret" value="" autocomplete="new-password" placeholder="<?= $cfg['oa_secret_set'] ? '留空保持不变' : '输入公众号 AppSecret' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_oa_secret" value="1">
                                    <span class="muted small">清空公众号 AppSecret（回退 .env）</span>
                                </label>
                                <?= $err('oa_secret') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">
                                    服务器配置 Token（用于 /wechat/oa/serve 验签）
                                    <?php if ($cfg['oa_token_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['oa_token_from']) ?> · ****<?= e((string) $cfg['oa_token_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="oa_token" value="" autocomplete="new-password" placeholder="<?= $cfg['oa_token_set'] ? '留空保持不变' : '3–32 位英文或数字' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_oa_token" value="1">
                                    <span class="muted small">清空服务器 Token</span>
                                </label>
                                <?= $err('oa_token') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">
                                    服务器 EncodingAESKey（可选，43 位）
                                    <?php if ($cfg['oa_aes_key_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['oa_aes_key_from']) ?> · ****<?= e((string) $cfg['oa_aes_key_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="oa_aes_key" value="" autocomplete="new-password" placeholder="<?= $cfg['oa_aes_key_set'] ? '留空保持不变' : '43 位字母数字' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_oa_aes_key" value="1">
                                    <span class="muted small">清空 EncodingAESKey</span>
                                </label>
                                <?= $err('oa_aes_key') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">启用微信公众号网页授权登录（微信内 H5）</span>
                                <select name="oa_oauth_enabled">
                                    <option value="1" <?= $boolVal('oa_oauth_enabled') ? 'selected' : '' ?>>启用（在微信扫码页暴露授权入口）</option>
                                    <option value="0" <?= !$boolVal('oa_oauth_enabled') ? 'selected' : '' ?>>关闭</option>
                                </select>
                                <?= $err('oa_oauth_enabled') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">网页授权 Scope</span>
                                <select name="oa_oauth_scope">
                                    <option value="snsapi_userinfo" <?= $val('oa_oauth_scope', 'snsapi_userinfo') === 'snsapi_userinfo' ? 'selected' : '' ?>>snsapi_userinfo · 弹出授权页并获取昵称</option>
                                    <option value="snsapi_base" <?= $val('oa_oauth_scope', 'snsapi_userinfo') === 'snsapi_base' ? 'selected' : '' ?>>snsapi_base · 静默获取 OpenID</option>
                                </select>
                                <?= $err('oa_oauth_scope') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">启用 JS-SDK 分享签名配置</span>
                                <select name="oa_jsapi_enabled">
                                    <option value="1" <?= $boolVal('oa_jsapi_enabled') ? 'selected' : '' ?>>启用</option>
                                    <option value="0" <?= !$boolVal('oa_jsapi_enabled') ? 'selected' : '' ?>>关闭</option>
                                </select>
                                <?= $err('oa_jsapi_enabled') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">公众号二维码图片 URL（可选）</span>
                                <input type="text" name="oa_qrcode_url" value="<?= e($val('oa_qrcode_url')) ?>" maxlength="255" placeholder="https://example.com/oa-qr.png 或 /assets/...">
                                <?= $err('oa_qrcode_url') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">公众号模板消息驱动</span>
                                <select name="oa_template_driver">
                                    <option value="log" <?= $val('oa_template_driver', 'log') === 'log' ? 'selected' : '' ?>>log · 本地模拟日志</option>
                                    <option value="api" <?= $val('oa_template_driver', 'log') === 'api' ? 'selected' : '' ?>>api · 微信模板消息接口</option>
                                    <option value="none" <?= $val('oa_template_driver', 'log') === 'none' ? 'selected' : '' ?>>none · 停用模板消息</option>
                                </select>
                                <?= $err('oa_template_driver') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">公众号模板消息默认 ID</span>
                                <input type="text" name="oa_template_id" value="<?= e($val('oa_template_id')) ?>" maxlength="100" placeholder="微信公众平台模板 ID">
                                <?= $err('oa_template_id') ?>
                            </label>
                        </div>

                        <label class="field">
                            <span class="field__label">新用户关注公众号欢迎语（收到 subscribe 事件时自动回复）</span>
                            <textarea name="oa_subscribe_reply" rows="3" maxlength="1000" placeholder="留空则不自动回复（返回 success）"><?= e($val('oa_subscribe_reply')) ?></textarea>
                            <?= $err('oa_subscribe_reply') ?>
                        </label>

                        <label class="field">
                            <span class="field__label">默认消息自动回复语（收到文本消息时自动回复，可选）</span>
                            <textarea name="oa_default_reply" rows="2" maxlength="1000" placeholder="留空则仅返回 success，不发送自动回复"><?= e($val('oa_default_reply')) ?></textarea>
                            <?= $err('oa_default_reply') ?>
                        </label>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">三、微信平台对接地址参考</legend>
                        <p class="muted small">请将下列只读地址复制到微信公众平台后台对应的「服务器配置」「网页授权域名/回调」或小程序前端配置中：</p>
                        <ul class="small" style="margin:0;padding-left:1.2rem;line-height:1.9;word-break:break-all;">
                            <li><strong>公众号服务器 URL：</strong><code><?= e((string) ($urls['oa_serve'] ?? '')) ?></code></li>
                            <li><strong>公众号网页授权入口：</strong><code><?= e((string) ($urls['oa_oauth'] ?? '')) ?></code></li>
                            <li><strong>公众号网页授权回调 URL：</strong><code><?= e((string) ($urls['oa_callback'] ?? '')) ?></code></li>
                            <li><strong>开放平台网站应用扫码回调 URL：</strong><code><?= e((string) ($urls['web_callback'] ?? '')) ?></code></li>
                            <li><strong>小程序/前端非敏感公共配置 API：</strong><code><?= e((string) ($urls['public_config'] ?? '')) ?></code></li>
                        </ul>
                    </fieldset>

                    <div style="display:flex;gap:0.8rem;align-items:center;margin-top:1rem;">
                        <button type="submit" class="button">保存微信设置</button>
                        <span class="muted small">保存后立即生效；登录开关可在 <a class="text-link" href="<?= e(url('/admin/auth-settings')) ?>">注册与登录设置</a> 调整。</span>
                    </div>
                </form>
            </div>

            <div class="grid-2" style="margin-top:1.4rem;">
                <div class="admin-panel">
                    <h2 style="font-size:1.1rem;margin-top:0;">测试小程序订阅消息</h2>
                    <p class="muted small">验证当前小程序驱动（<?= e((string) $cfg['subscribe_driver']) ?>）与 AppID/Secret 配置是否可用。</p>
                    <form method="post" action="<?= e(url('/admin/wechat-settings/test-miniapp')) ?>" class="form">
                        <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                        <button type="submit" class="button button--small button--ghost">执行小程序消息测试</button>
                    </form>
                </div>

                <div class="admin-panel">
                    <h2 style="font-size:1.1rem;margin-top:0;">测试公众号模板消息</h2>
                    <p class="muted small">验证当前公众号模板驱动（<?= e((string) $cfg['oa_template_driver']) ?>）投递链路。</p>
                    <form method="post" action="<?= e(url('/admin/wechat-settings/test-oa')) ?>" class="form">
                        <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                        <label class="field">
                            <span>接收 OpenID（log 模式可留空）</span>
                            <input type="text" name="test_openid" value="" placeholder="oXXXX...">
                        </label>
                        <button type="submit" class="button button--small button--ghost">发送公众号测试模板消息</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>
