<?php
/**
 * 管理后台 · 注册与登录设置（账号 / 邮箱 / 手机短信 / 微信）。
 *
 * 安全规范：
 * - 密钥字段（SMTP 密码、短信 Webhook Token、微信 AppSecret）永不回传浏览器；
 * - 仅在已配置时显示掩码与来源，表单留空保持不变，勾选清空则回退 .env 默认值。
 */

use App\Core\Csrf;

/** @var array<string,mixed> $cfg */
/** @var array<string,mixed> $old */
/** @var array<string,string> $errors */
/** @var string $adminEmail */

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
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'auth-settings']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">系统设置</p>
                    <h1>注册与登录设置</h1>
                    <p class="muted small">统一配置账号注册策略、邮箱验证与发信通道、手机短信验证码登录、微信扫码及小程序登录。保存后即时生效。</p>
                </div>
                <a class="button button--small button--ghost" href="<?= e(url('/admin/users')) ?>">查看用户列表</a>
            </div>

            <div class="admin-panel" style="margin-bottom:1.2rem;">
                <p class="field__label" style="margin-bottom:0.6rem;">当前生效通道概览</p>
                <div style="display:flex;gap:0.6rem;flex-wrap:wrap;font-size:0.9rem;">
                    <span class="badge"><?= $cfg['allow_register'] ? '开放注册' : '暂停新用户注册' ?></span>
                    <span class="badge">邮箱登录：<?= $cfg['email_login_enabled'] ? '开启' : '仅管理员' ?></span>
                    <span class="badge">邮箱验证：<?= $cfg['require_email_verify'] ? '强制验证' : '可选' ?></span>
                    <span class="badge">手机登录：<?= $cfg['phone_login_enabled'] ? '开启' : '关闭' ?>（<?= e((string) $cfg['sms_driver']) ?>）</span>
                    <span class="badge">微信登录：<?= $cfg['wechat_login_enabled'] ? '开启' : '关闭' ?></span>
                    <span class="badge">邮件通道：<?= e((string) $cfg['mail_driver']) ?></span>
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
                <form method="post" action="<?= e(url('/admin/auth-settings')) ?>" novalidate>
                    <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">一、账号注册与安全策略</legend>
                        <p class="muted small">控制整站新账号注册总开关、密码复杂度基线与防暴力尝试次数限制。为防止误操作锁死后台，管理员账号始终保留邮箱登录权限。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">开放新用户注册（总开关）</span>
                                <select name="allow_register">
                                    <option value="1" <?= $boolVal('allow_register') ? 'selected' : '' ?>>允许新用户注册</option>
                                    <option value="0" <?= !$boolVal('allow_register') ? 'selected' : '' ?>>关闭（仅限已有账号登录）</option>
                                </select>
                                <?= $err('allow_register') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">自助找回密码</span>
                                <select name="password_reset_enabled">
                                    <option value="1" <?= $boolVal('password_reset_enabled') ? 'selected' : '' ?>>启用（通过注册邮箱重置密码）</option>
                                    <option value="0" <?= !$boolVal('password_reset_enabled') ? 'selected' : '' ?>>停用（仅管理员协助）</option>
                                </select>
                                <?= $err('password_reset_enabled') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">密码最小长度（8–32 位）</span>
                                <input type="number" name="password_min" min="8" max="32" value="<?= e($val('password_min', '10')) ?>" required>
                                <span class="field__hint muted small">作用于新注册、重置密码与账号修改密码；需同时包含字母和数字。</span>
                                <?= $err('password_min') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">连续失败锁定阈值（3–20 次）</span>
                                <input type="number" name="login_max_attempts" min="3" max="20" value="<?= e($val('login_max_attempts', '5')) ?>" required>
                                <span class="field__hint muted small">同一邮箱 + IP 在 15 分钟窗口内的最大连续密码尝试次数。</span>
                                <?= $err('login_max_attempts') ?>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">二、邮箱注册、登录与发信设置</legend>
                        <p class="muted small">控制普通用户的邮箱密码登录、邮箱注册入口与强制邮箱验证，并配置验证码/密码重置邮件的 SMTP 发送通道。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">邮箱密码登录（普通用户）</span>
                                <select name="email_login_enabled">
                                    <option value="1" <?= $boolVal('email_login_enabled') ? 'selected' : '' ?>>开启邮箱密码登录</option>
                                    <option value="0" <?= !$boolVal('email_login_enabled') ? 'selected' : '' ?>>关闭（仅保留管理员通道）</option>
                                </select>
                                <?= $err('email_login_enabled') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">邮箱注册入口</span>
                                <select name="email_register_enabled">
                                    <option value="1" <?= $boolVal('email_register_enabled') ? 'selected' : '' ?>>允许邮箱注册</option>
                                    <option value="0" <?= !$boolVal('email_register_enabled') ? 'selected' : '' ?>>暂停邮箱注册</option>
                                </select>
                                <?= $err('email_register_enabled') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">强制验证邮箱后才可登录</span>
                                <select name="require_email_verify">
                                    <option value="0" <?= !$boolVal('require_email_verify') ? 'selected' : '' ?>>否（注册后可先登录，提醒验证）</option>
                                    <option value="1" <?= $boolVal('require_email_verify') ? 'selected' : '' ?>>是（未验证邮箱拦截邮箱登录，微信/手机除外）</option>
                                </select>
                                <?= $err('require_email_verify') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">邮件发送驱动</span>
                                <select name="mail_driver">
                                    <option value="log" <?= $val('mail_driver', 'log') === 'log' ? 'selected' : '' ?>>log · 写入本地日志（开发/内测）</option>
                                    <option value="smtp" <?= $val('mail_driver', 'log') === 'smtp' ? 'selected' : '' ?>>smtp · 真实 SMTP 邮件服务器</option>
                                    <option value="none" <?= $val('mail_driver', 'log') === 'none' ? 'selected' : '' ?>>none · 停用发信</option>
                                </select>
                                <?= $err('mail_driver') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">发件人名称</span>
                                <input type="text" name="mail_from_name" value="<?= e($val('mail_from_name', '云叙台')) ?>" maxlength="80" placeholder="云叙台">
                                <?= $err('mail_from_name') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">发件邮箱地址</span>
                                <input type="email" name="mail_from_address" value="<?= e($val('mail_from_address', 'no-reply@example.com')) ?>" maxlength="190" placeholder="no-reply@example.com">
                                <?= $err('mail_from_address') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">SMTP 服务器地址</span>
                                <input type="text" name="mail_smtp_host" value="<?= e($val('mail_smtp_host')) ?>" maxlength="190" placeholder="例如 smtp.exmail.qq.com">
                                <?= $err('mail_smtp_host') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">SMTP 端口</span>
                                <input type="number" name="mail_smtp_port" min="1" max="65535" value="<?= e($val('mail_smtp_port', '587')) ?>">
                                <?= $err('mail_smtp_port') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">SMTP 加密方式</span>
                                <select name="mail_smtp_encryption">
                                    <option value="starttls" <?= $val('mail_smtp_encryption', 'starttls') === 'starttls' ? 'selected' : '' ?>>STARTTLS（常用 587 端口）</option>
                                    <option value="ssl" <?= $val('mail_smtp_encryption', 'starttls') === 'ssl' ? 'selected' : '' ?>>SSL / TLS（常用 465 端口）</option>
                                    <option value="none" <?= $val('mail_smtp_encryption', 'starttls') === 'none' ? 'selected' : '' ?>>不加密（仅限无认证内网）</option>
                                </select>
                                <?= $err('mail_smtp_encryption') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">SMTP 超时（秒）</span>
                                <input type="number" name="mail_smtp_timeout" min="3" max="60" value="<?= e($val('mail_smtp_timeout', '10')) ?>">
                                <?= $err('mail_smtp_timeout') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">SMTP 认证账号</span>
                                <input type="text" name="mail_smtp_username" value="<?= e($val('mail_smtp_username')) ?>" maxlength="190" autocomplete="off" placeholder="留空则不登录 AUTH">
                                <?= $err('mail_smtp_username') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">
                                    SMTP 授权码 / 密码
                                    <?php if ($cfg['mail_smtp_password_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['mail_smtp_password_from']) ?> · ****<?= e((string) $cfg['mail_smtp_password_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="mail_smtp_password" value="" autocomplete="new-password" placeholder="<?= $cfg['mail_smtp_password_set'] ? '留空保持不变' : '输入 SMTP 授权码' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_mail_smtp_password" value="1">
                                    <span class="muted small">清空已保存的 SMTP 密码（回退 .env 配置）</span>
                                </label>
                                <?= $err('mail_smtp_password') ?>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">三、手机短信验证码登录与网关设置</legend>
                        <p class="muted small">配置手机号免密登录入口、未注册手机号是否允许自动开通账号，以及短信网关驱动（支持本地日志模拟或 HTTP Webhook 网关）。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">启用手机号验证码登录</span>
                                <select name="phone_login_enabled">
                                    <option value="1" <?= $boolVal('phone_login_enabled') ? 'selected' : '' ?>>开启手机号登录</option>
                                    <option value="0" <?= !$boolVal('phone_login_enabled') ? 'selected' : '' ?>>关闭手机号登录</option>
                                </select>
                                <?= $err('phone_login_enabled') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">新手机号自动注册账号</span>
                                <select name="phone_auto_register">
                                    <option value="1" <?= $boolVal('phone_auto_register') ? 'selected' : '' ?>>允许（未绑定手机号验证后自动建号）</option>
                                    <option value="0" <?= !$boolVal('phone_auto_register') ? 'selected' : '' ?>>不允许（仅限已绑定手机号登录）</option>
                                </select>
                                <?= $err('phone_auto_register') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">短信发送驱动</span>
                                <select name="sms_driver">
                                    <option value="log" <?= $val('sms_driver', 'log') === 'log' ? 'selected' : '' ?>>log · 写入本地日志（开发/内测）</option>
                                    <option value="webhook" <?= $val('sms_driver', 'log') === 'webhook' ? 'selected' : '' ?>>webhook · HTTP Webhook 短信网关</option>
                                    <option value="none" <?= $val('sms_driver', 'log') === 'none' ? 'selected' : '' ?>>none · 停用短信发送</option>
                                </select>
                                <?= $err('sms_driver') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">短信签名</span>
                                <input type="text" name="sms_sign_name" value="<?= e($val('sms_sign_name', '云叙台')) ?>" maxlength="32" placeholder="云叙台">
                                <?= $err('sms_sign_name') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">短信 Webhook 接口地址</span>
                                <input type="url" name="sms_webhook_url" value="<?= e($val('sms_webhook_url')) ?>" placeholder="https://sms-gateway.example.com/send">
                                <span class="field__hint muted small">POST JSON：phone / scene / sign_name / message。</span>
                                <?= $err('sms_webhook_url') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">
                                    Webhook Bearer Token
                                    <?php if ($cfg['sms_webhook_token_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['sms_webhook_token_from']) ?> · ****<?= e((string) $cfg['sms_webhook_token_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="sms_webhook_token" value="" autocomplete="new-password" placeholder="<?= $cfg['sms_webhook_token_set'] ? '留空保持不变' : '可选鉴权令牌' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_sms_webhook_token" value="1">
                                    <span class="muted small">清空 Webhook Token（回退 .env 配置）</span>
                                </label>
                                <?= $err('sms_webhook_token') ?>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">四、微信登录与订阅消息设置</legend>
                        <p class="muted small">分别管理 PC 端微信扫码登录、微信小程序静默登录、微信首次自动建号以及微信小程序与开放平台网站应用凭据。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">启用微信登录（总开关）</span>
                                <select name="wechat_login_enabled">
                                    <option value="1" <?= $boolVal('wechat_login_enabled') ? 'selected' : '' ?>>开启微信登录</option>
                                    <option value="0" <?= !$boolVal('wechat_login_enabled') ? 'selected' : '' ?>>全部关闭微信登录</option>
                                </select>
                                <?= $err('wechat_login_enabled') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">首次微信登录自动注册</span>
                                <select name="wechat_auto_register">
                                    <option value="1" <?= $boolVal('wechat_auto_register') ? 'selected' : '' ?>>允许自动建号</option>
                                    <option value="0" <?= !$boolVal('wechat_auto_register') ? 'selected' : '' ?>>不允许（仅已绑定微信可用）</option>
                                </select>
                                <?= $err('wechat_auto_register') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">允许 Web 端微信扫码登录</span>
                                <select name="wechat_qr_enabled">
                                    <option value="1" <?= $boolVal('wechat_qr_enabled') ? 'selected' : '' ?>>开启扫码登录</option>
                                    <option value="0" <?= !$boolVal('wechat_qr_enabled') ? 'selected' : '' ?>>关闭 Web 扫码登录</option>
                                </select>
                                <?= $err('wechat_qr_enabled') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">允许微信小程序登录（API）</span>
                                <select name="wechat_miniapp_enabled">
                                    <option value="1" <?= $boolVal('wechat_miniapp_enabled') ? 'selected' : '' ?>>开启小程序登录</option>
                                    <option value="0" <?= !$boolVal('wechat_miniapp_enabled') ? 'selected' : '' ?>>关闭小程序登录</option>
                                </select>
                                <?= $err('wechat_miniapp_enabled') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">微信小程序 AppID</span>
                                <input type="text" name="wechat_appid" value="<?= e($val('wechat_appid')) ?>" maxlength="100" placeholder="wx...">
                                <?= $err('wechat_appid') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">
                                    微信小程序 AppSecret
                                    <?php if ($cfg['wechat_secret_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['wechat_secret_from']) ?> · ****<?= e((string) $cfg['wechat_secret_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="wechat_secret" value="" autocomplete="new-password" placeholder="<?= $cfg['wechat_secret_set'] ? '留空保持不变' : '输入小程序 AppSecret' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_wechat_secret" value="1">
                                    <span class="muted small">清空小程序 AppSecret（回退 .env 配置）</span>
                                </label>
                                <?= $err('wechat_secret') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">微信开放平台网站应用 AppID（可选，用于官方 qrconnect）</span>
                                <input type="text" name="wechat_web_appid" value="<?= e($val('wechat_web_appid')) ?>" maxlength="100" placeholder="wx...">
                                <?= $err('wechat_web_appid') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">
                                    开放平台网站应用 AppSecret
                                    <?php if ($cfg['wechat_web_secret_set']): ?>
                                        <em class="muted small">（已配置，来自<?= e((string) $cfg['wechat_web_secret_from']) ?> · ****<?= e((string) $cfg['wechat_web_secret_tail']) ?>）</em>
                                    <?php else: ?>
                                        <em class="muted small">（未配置）</em>
                                    <?php endif; ?>
                                </span>
                                <input type="password" name="wechat_web_secret" value="" autocomplete="new-password" placeholder="<?= $cfg['wechat_web_secret_set'] ? '留空保持不变' : '输入网站应用 AppSecret' ?>">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="clear_wechat_web_secret" value="1">
                                    <span class="muted small">清空网站应用 AppSecret（回退 .env 配置）</span>
                                </label>
                                <?= $err('wechat_web_secret') ?>
                            </label>
                        </div>

                        <label class="field">
                            <span class="field__label">开放平台网站应用回调地址（可选，留空自动使用站点域名 + /login/wechat/callback）</span>
                            <input type="url" name="wechat_web_redirect_uri" value="<?= e($val('wechat_web_redirect_uri')) ?>" placeholder="https://example.com/login/wechat/callback">
                            <?= $err('wechat_web_redirect_uri') ?>
                        </label>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">微信订阅消息推送方式</span>
                                <select name="wechat_subscribe_driver">
                                    <option value="log" <?= $val('wechat_subscribe_driver', 'log') === 'log' ? 'selected' : '' ?>>log · 本地模拟日志</option>
                                    <option value="api" <?= $val('wechat_subscribe_driver', 'log') === 'api' ? 'selected' : '' ?>>api · 调用微信官方接口</option>
                                    <option value="none" <?= $val('wechat_subscribe_driver', 'log') === 'none' ? 'selected' : '' ?>>none · 停用订阅通知</option>
                                </select>
                                <?= $err('wechat_subscribe_driver') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">订阅消息默认模板 ID</span>
                                <input type="text" name="wechat_subscribe_template_id" value="<?= e($val('wechat_subscribe_template_id', 'yxt_anniversary_remind')) ?>" maxlength="100" placeholder="yxt_anniversary_remind">
                                <?= $err('wechat_subscribe_template_id') ?>
                            </label>
                        </div>
                    </fieldset>

                    <div style="display:flex;gap:0.8rem;align-items:center;margin-top:1rem;">
                        <button type="submit" class="button">保存全部设置</button>
                        <span class="muted small">保存后立即作用于登录页、注册页与 API 接口。</span>
                    </div>
                </form>
            </div>

            <div class="grid-2" style="margin-top:1.4rem;">
                <div class="admin-panel">
                    <h2 style="font-size:1.1rem;margin-top:0;">发送测试邮件</h2>
                    <p class="muted small">使用当前已保存的邮箱驱动（<?= e((string) $cfg['mail_driver']) ?>）发送一封测试邮件。</p>
                    <form method="post" action="<?= e(url('/admin/auth-settings/test-mail')) ?>" class="form">
                        <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                        <label class="field">
                            <span>测试收件邮箱</span>
                            <input type="email" name="test_email" value="<?= e($adminEmail ?? '') ?>" placeholder="admin@example.com" required>
                        </label>
                        <button type="submit" class="button button--small button--ghost">发送测试邮件</button>
                    </form>
                </div>

                <div class="admin-panel">
                    <h2 style="font-size:1.1rem;margin-top:0;">发送测试短信</h2>
                    <p class="muted small">使用当前已保存的短信驱动（<?= e((string) $cfg['sms_driver']) ?>）发送一条测试短信。</p>
                    <form method="post" action="<?= e(url('/admin/auth-settings/test-sms')) ?>" class="form">
                        <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                        <label class="field">
                            <span>测试接收手机号（中国大陆 11 位）</span>
                            <input type="tel" name="test_phone" value="" placeholder="13800001234" required>
                        </label>
                        <button type="submit" class="button button--small button--ghost">发送测试短信</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>
