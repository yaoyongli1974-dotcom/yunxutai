<?php
/**
 * 管理后台 · 站点基础信息。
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
$err = static fn (string $key): string => isset($errors[$key]) ? '<p class="field__error">' . e((string) $errors[$key]) . '</p>' : '';
$logoUrl = trim((string) ($cfg['logo_url'] ?? ''));
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'site-settings']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">系统设置</p>
                    <h1>站点基础信息</h1>
                    <p class="muted small">统一维护网站名称、Logo、备案、联系客服与运营主体。保存后首页、页脚、关于页与分享信息即时更新。</p>
                </div>
                <a class="button button--small button--ghost" href="<?= e(url('/')) ?>" target="_blank" rel="noopener">查看首页</a>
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

            <form method="post" action="<?= e(url('/admin/site-settings')) ?>" enctype="multipart/form-data" novalidate>
                <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">

                <div class="admin-panel">
                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">一、品牌信息</legend>
                        <p class="muted small">网站名称会出现在浏览器标题、页头、页脚与分享卡片中；副标题用于页头品牌说明。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">网站名称</span>
                                <input type="text" name="name" maxlength="80" value="<?= e($val('name')) ?>" required>
                                <span class="field__hint muted small">建议 2–20 个汉字，最多 80 个字符。</span>
                                <?= $err('name') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">网站副标题 / 标语</span>
                                <input type="text" name="tagline" maxlength="120" value="<?= e($val('tagline')) ?>">
                                <span class="field__hint muted small">显示在页头品牌名称下方；留空则不显示。</span>
                                <?= $err('tagline') ?>
                            </label>
                        </div>

                        <div class="field">
                            <span class="field__label">站点 Logo</span>
                            <?php if ($logoUrl !== ''): ?>
                                <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;margin:0.5rem 0 0.8rem;">
                                    <img src="<?= e($logoUrl) ?>" alt="当前站点 Logo" style="max-width:180px;max-height:80px;object-fit:contain;border:1px solid var(--line);border-radius:10px;background:#fff;padding:0.4rem;">
                                    <label class="small" style="display:flex;align-items:center;gap:0.4rem;">
                                        <input type="checkbox" name="clear_logo" value="1">
                                        移除当前 Logo，恢复文字标识
                                    </label>
                                </div>
                            <?php else: ?>
                                <p class="muted small" style="margin:0.35rem 0 0.7rem;">当前未设置 Logo，页头与页脚使用文字印章标识。</p>
                            <?php endif; ?>
                            <input type="file" name="logo" accept="image/jpeg,image/png,image/webp,image/gif">
                            <span class="field__hint muted small">支持 JPG、PNG、WebP、GIF，建议透明背景 PNG，宽度不超过 600px。上传新图会替换当前 Logo。</span>
                            <?= $err('logo') ?>
                        </div>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">二、备案信息</legend>
                        <p class="muted small">填写后将显示在页脚；ICP 备案号链接工信部备案系统，公安备案编号链接全国互联网安全管理服务平台。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">ICP 备案号</span>
                                <input type="text" name="icp_number" maxlength="60" value="<?= e($val('icp_number')) ?>" placeholder="例如：京ICP备2026000000号-1">
                                <?= $err('icp_number') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">公安备案号</span>
                                <input type="text" name="psb_number" maxlength="60" value="<?= e($val('psb_number')) ?>" placeholder="例如：京公网安备 11010502000000号">
                                <?= $err('psb_number') ?>
                            </label>
                        </div>

                        <label class="field">
                            <span class="field__label">公安备案编号</span>
                            <input type="text" name="psb_code" maxlength="40" value="<?= e($val('psb_code')) ?>" placeholder="例如：11010502000000">
                            <span class="field__hint muted small">用于生成公安备案查询链接，仅填写编号部分。</span>
                            <?= $err('psb_code') ?>
                        </label>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">三、联系与客服</legend>
                        <p class="muted small">这些信息会显示在关于页与页脚，便于用户联系平台。请确保填写真实有效的联系方式。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">联系人</span>
                                <input type="text" name="contact_name" maxlength="60" value="<?= e($val('contact_name')) ?>" placeholder="例如：云叙台客服">
                                <?= $err('contact_name') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">联系邮箱</span>
                                <input type="email" name="contact_email" maxlength="190" value="<?= e($val('contact_email')) ?>" placeholder="support@example.com">
                                <?= $err('contact_email') ?>
                            </label>
                        </div>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">联系电话</span>
                                <input type="text" name="contact_phone" maxlength="40" value="<?= e($val('contact_phone')) ?>" placeholder="例如：400-000-0000">
                                <?= $err('contact_phone') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">客服微信</span>
                                <input type="text" name="service_wechat" maxlength="80" value="<?= e($val('service_wechat')) ?>" placeholder="例如：yunxutai-service">
                                <?= $err('service_wechat') ?>
                            </label>
                        </div>

                        <label class="field">
                            <span class="field__label">服务时间</span>
                            <input type="text" name="service_hours" maxlength="120" value="<?= e($val('service_hours')) ?>" placeholder="例如：周一至周五 09:00–18:00">
                            <?= $err('service_hours') ?>
                        </label>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">四、运营信息</legend>
                        <p class="muted small">用于关于页与页脚展示平台运营主体、地址和版权信息。未填写时页面不展示对应内容。</p>

                        <div class="grid-2">
                            <label class="field">
                                <span class="field__label">运营主体</span>
                                <input type="text" name="operator_name" maxlength="120" value="<?= e($val('operator_name')) ?>" placeholder="例如：某某科技有限公司">
                                <?= $err('operator_name') ?>
                            </label>

                            <label class="field">
                                <span class="field__label">联系地址</span>
                                <input type="text" name="operator_address" maxlength="200" value="<?= e($val('operator_address')) ?>" placeholder="例如：北京市朝阳区某某路 1 号">
                                <?= $err('operator_address') ?>
                            </label>
                        </div>

                        <label class="field">
                            <span class="field__label">运营说明</span>
                            <textarea name="operation_note" rows="4" maxlength="2000" placeholder="例如：云叙台由某某团队运营，致力于为普通家庭提供长期、克制的数字记忆服务。"><?= e($val('operation_note')) ?></textarea>
                            <span class="field__hint muted small">最多 2000 个字符，显示在关于页运营信息区块。</span>
                            <?= $err('operation_note') ?>
                        </label>

                        <label class="field">
                            <span class="field__label">版权信息</span>
                            <input type="text" name="copyright" maxlength="120" value="<?= e($val('copyright')) ?>" placeholder="例如：© 2026 云叙台 YunXuTai">
                            <span class="field__hint muted small">显示在页脚底部；留空则使用网站名称与当前年份自动生成。</span>
                            <?= $err('copyright') ?>
                        </label>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">五、外观模板</legend>
                        <p class="muted small">模板只改变配色与质感，不影响内容与功能；保存后全站立即生效。</p>

                        <div class="theme-options">
                            <?php foreach (($themeOptions ?? []) as $themeId => $option): ?>
                                <label class="theme-option">
                                    <input type="radio" name="theme" value="<?= e((string) $themeId) ?>" <?= $val('theme', 'paper') === (string) $themeId ? 'checked' : '' ?>>
                                    <span class="theme-option__swatch" aria-hidden="true">
                                        <?php foreach ((array) ($option['swatch'] ?? []) as $color): ?>
                                            <i style="background:<?= e((string) $color) ?>"></i>
                                        <?php endforeach; ?>
                                    </span>
                                    <span class="theme-option__label"><?= e((string) ($option['label'] ?? $themeId)) ?></span>
                                    <span class="theme-option__desc muted small"><?= e((string) ($option['desc'] ?? '')) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <?= $err('theme') ?>

                        <p class="field__label" style="margin:1.4rem 0 0.6rem;">首页版式</p>
                        <div class="theme-options theme-options--layout">
                            <?php foreach (($layoutOptions ?? []) as $layoutId => $option): ?>
                                <label class="theme-option">
                                    <input type="radio" name="home_layout" value="<?= e((string) $layoutId) ?>" <?= $val('home_layout', 'classic') === (string) $layoutId ? 'checked' : '' ?>>
                                    <span class="theme-option__label"><?= e((string) ($option['label'] ?? $layoutId)) ?></span>
                                    <span class="theme-option__desc muted small"><?= e((string) ($option['desc'] ?? '')) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <?= $err('home_layout') ?>
                    </fieldset>

                    <fieldset class="field admin-subpanel">
                        <legend class="field__label">六、首屏文案</legend>
                        <p class="muted small">首页最上方那几句话。浏览器标题与分享卡片仍使用「网站名称」，这里只改首屏。</p>

                        <label class="field">
                            <span class="field__label">小标题</span>
                            <input type="text" name="hero_eyebrow" maxlength="40" value="<?= e($val('hero_eyebrow')) ?>" placeholder="网络纪念 · 家族记忆">
                            <span class="field__hint muted small">主标题上方的小字，起到分类或场景提示作用；留空则不显示。</span>
                            <?= $err('hero_eyebrow') ?>
                        </label>

                        <label class="field">
                            <span class="field__label">主标题</span>
                            <textarea name="hero_title" rows="2" maxlength="80" placeholder="记取来时路，&#10;安放未尽言。"><?= e($val('hero_title')) ?></textarea>
                            <span class="field__hint muted small">可以换行：每一行单独成行，窄屏时再自动折行。不能为空。</span>
                            <?= $err('hero_title') ?>
                        </label>

                        <label class="field">
                            <span class="field__label">首屏引言</span>
                            <textarea name="hero_lead" rows="4" maxlength="400" placeholder="为逝去的亲人留一座安静的纪念馆。把生平片段、老照片和亲友的回忆，小心地整理在一起。"><?= e($val('hero_lead')) ?></textarea>
                            <span class="field__hint muted small">最多 400 个字符；留空则不显示，首屏只保留标题与按钮。</span>
                            <?= $err('hero_lead') ?>
                        </label>
                    </fieldset>

                    <div style="display:flex;gap:0.8rem;align-items:center;flex-wrap:wrap;">
                        <button class="button" type="submit">保存基础信息</button>
                        <span class="muted small">保存后立即生效，并记录操作日志。</span>
                    </div>
                </div>
            </form>
        </div>
    </div>
</section>
