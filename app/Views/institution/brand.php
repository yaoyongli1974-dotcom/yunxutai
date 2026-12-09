<?php
/** @var array<string,mixed> $institution */
$instId = (int) $institution['id'];
?>
<div class="shell" style="padding:2.5rem 0;max-width:44rem;">
    <div class="section-heading section-heading--row">
        <div>
            <p class="eyebrow">机构品牌设置</p>
            <h1><?= e((string) $institution['name']) ?></h1>
        </div>
        <a class="button button--small button--ghost" href="<?= e(url('/institution/' . $instId)) ?>">返回工作台</a>
    </div>
    <form class="card form" method="post" action="<?= e(url('/institution/' . $instId . '/brand')) ?>">
        <?= csrf_field() ?>
        <label class="field">
            <span>品牌展示标题</span>
            <input type="text" name="brand_title" maxlength="190" value="<?= e((string) ($institution['brand_title'] ?? $institution['name'])) ?>">
        </label>
        <label class="field">
            <span>机构简介与服务说明</span>
            <textarea name="brand_intro" rows="4" maxlength="4000"><?= e((string) ($institution['brand_intro'] ?? '')) ?></textarea>
        </label>
        <div class="grid grid--2">
            <label class="field">
                <span>服务电话</span>
                <input type="text" name="contact_phone" maxlength="40" value="<?= e((string) ($institution['contact_phone'] ?? '')) ?>">
            </label>
            <label class="field">
                <span>联系邮箱</span>
                <input type="email" name="contact_email" maxlength="190" value="<?= e((string) ($institution['contact_email'] ?? '')) ?>">
            </label>
        </div>
        <label class="checkbox">
            <input type="checkbox" name="public_enabled" value="1"<?= !empty($institution['public_enabled']) ? ' checked' : '' ?>>
            <span>开启机构公开品牌页（/org/<?= e((string) $institution['slug']) ?>）</span>
        </label>
        <button class="button" type="submit">保存品牌配置</button>
    </form>
</div>
