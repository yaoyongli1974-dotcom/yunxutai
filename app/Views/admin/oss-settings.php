<?php
/**
 * 管理后台 · 对象存储（OSS / S3 兼容）配置。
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
    return !empty($cfg[$key]);
};
$err = static fn (string $key): string => isset($errors[$key]) ? '<p class="field__error">' . e((string) $errors[$key]) . '</p>' : '';
$secretMeta = static function (string $prefix) use ($cfg): string {
    if (empty($cfg[$prefix . '_set'])) {
        return '未配置';
    }
    return '已配置（来自' . (string) $cfg[$prefix . '_from'] . ' · ****' . (string) ($cfg[$prefix . '_tail'] ?? '') . '）';
};
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'oss-settings']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">系统设置</p>
                    <h1>对象存储（OSS）</h1>
                    <p class="muted small">将纪念馆与家族档案的图片、音视频和文档挂载到阿里云 OSS、AWS S3、腾讯云 COS、Cloudflare R2 或 MinIO。保存后新上传文件即时写入对象存储。</p>
                </div>
                <span class="badge"><?= !empty($cfg['ready']) ? '对象存储已就绪' : (!empty($cfg['enabled']) ? '已启用但配置不完整' : '当前使用本地存储') ?></span>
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

            <form method="post" action="<?= e(url('/admin/oss-settings')) ?>" novalidate>
                <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">

                <div class="admin-panel">
                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">一、启用对象存储</legend>
                        <label class="field" style="display:flex;align-items:flex-start;gap:0.6rem;">
                            <input type="checkbox" name="enabled" value="1" <?= $checked('enabled') ? 'checked' : '' ?> style="margin-top:0.35rem;">
                            <span>
                                <span class="field__label" style="display:block;">启用 OSS / S3 兼容对象存储</span>
                                <span class="field__hint muted small">启用后，新的媒体上传写入对象存储；关闭后回到本地存储。已有本地文件不会自动迁移；关闭后已存放在 OSS 的历史文件也将无法通过本站读取，请确认存量文件后再切换。</span>
                            </span>
                        </label>
                    </fieldset>

                    <fieldset class="field admin-subpanel" style="margin-top:1.2rem;">
                        <legend class="field__label">二、连接参数</legend>
                        <p class="muted small">阿里云 OSS 的 Endpoint 示例：<code>https://oss-cn-hangzhou.aliyuncs.com</code>；Bucket 填存储空间名称；Region 填签名区域（如 <code>cn-hangzhou</code> 或 <code>us-east-1</code>）。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">Endpoint</span>
                                <input type="url" name="endpoint" value="<?= e($val('endpoint')) ?>" placeholder="https://oss-cn-hangzhou.aliyuncs.com" maxlength="255">
                                <?= $err('endpoint') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">Bucket</span>
                                <input type="text" name="bucket" value="<?= e($val('bucket')) ?>" placeholder="yunxutai-media" maxlength="63">
                                <?= $err('bucket') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">Region</span>
                                <input type="text" name="region" value="<?= e($val('region', 'us-east-1')) ?>" placeholder="us-east-1" maxlength="64">
                                <?= $err('region') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">对象前缀（Prefix）</span>
                                <input type="text" name="prefix" value="<?= e($val('prefix', 'media')) ?>" placeholder="media" maxlength="128">
                                <span class="field__hint muted small">文件会写入 <code>Prefix/档案路径</code>，留空默认 <code>media</code>。</span>
                                <?= $err('prefix') ?>
                            </label>
                            <label class="field">
                                <span class="field__label">预签名有效期（秒）</span>
                                <input type="number" name="presign_ttl" min="30" max="3600" step="1" inputmode="numeric" value="<?= e($val('presign_ttl', '300')) ?>">
                                <span class="field__hint muted small">私有读 Bucket 生成临时访问链接的有效期，范围 30–3600 秒。</span>
                                <?= $err('presign_ttl') ?>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset class="field admin-subpanel" style="margin-top:1.2rem;">
                        <legend class="field__label">三、访问凭据</legend>
                        <p class="muted small">密钥仅保存在服务端，不会回传页面。留空保持不变；勾选清除后回退到 <code>.env</code> 中的 <code>S3_ACCESS_KEY</code> / <code>S3_SECRET_KEY</code>。</p>

                        <div class="grid-2">
                            <div class="field">
                                <span class="field__label">Access Key <em class="muted small"><?= e($secretMeta('access_key')) ?></em></span>
                                <input type="password" name="access_key" value="" autocomplete="new-password" placeholder="<?= !empty($cfg['access_key_set']) ? '留空保持不变' : '输入 Access Key' ?>" maxlength="256">
                                <?php if (!empty($cfg['access_key_set'])): ?>
                                    <label class="muted small" style="display:flex;align-items:center;gap:0.4rem;margin-top:0.35rem;">
                                        <input type="checkbox" name="clear_access_key" value="1"> 清除后台 Access Key（回退环境变量）
                                    </label>
                                <?php endif; ?>
                                <?= $err('access_key') ?>
                            </div>

                            <div class="field">
                                <span class="field__label">Secret Key <em class="muted small"><?= e($secretMeta('secret_key')) ?></em></span>
                                <input type="password" name="secret_key" value="" autocomplete="new-password" placeholder="<?= !empty($cfg['secret_key_set']) ? '留空保持不变' : '输入 Secret Key' ?>" maxlength="256">
                                <?php if (!empty($cfg['secret_key_set'])): ?>
                                    <label class="muted small" style="display:flex;align-items:center;gap:0.4rem;margin-top:0.35rem;">
                                        <input type="checkbox" name="clear_secret_key" value="1"> 清除后台 Secret Key（回退环境变量）
                                    </label>
                                <?php endif; ?>
                                <?= $err('secret_key') ?>
                            </div>
                        </div>
                    </fieldset>

                    <div class="admin-actions" style="margin-top:1.2rem;display:flex;gap:0.6rem;align-items:center;">
                        <button type="submit" class="button">保存 OSS 配置</button>
                        <a class="button button--ghost" href="<?= e(url('/admin')) ?>">返回后台首页</a>
                    </div>
                </div>
            </form>

            <div class="admin-panel" style="margin-top:1.2rem;">
                <div class="admin-subpanel">
                    <h2 class="field__label">连接测试</h2>
                    <p class="muted small">使用已保存的配置上传一个临时探测对象并立即删除，不会影响现有档案文件。修改配置后请先保存，再测试连接。</p>
                    <form method="post" action="<?= e(url('/admin/oss-settings/test')) ?>">
                        <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                        <button type="submit" class="button button--ghost" <?= empty($cfg['ready']) ? 'disabled' : '' ?>>测试 OSS 连接</button>
                        <?php if (empty($cfg['ready'])): ?>
                            <span class="muted small">完成并保存配置后可测试。</span>
                        <?php endif; ?>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>
