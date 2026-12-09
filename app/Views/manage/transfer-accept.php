<section class="auth-shell">
    <div class="auth-card">
        <p class="eyebrow">长期托付 · 馆主移交</p>
        <?php if ($transfer === null): ?>
            <h1>移交链接已失效</h1>
            <p class="auth-card__lead">该馆主移交链接无效、已过期、已被撤销或已完成确认。</p>
            <p><a class="button button--ghost" href="<?= e(url('/dashboard')) ?>">返回我的空间</a></p>
        <?php elseif (empty($isTarget)): ?>
            <h1>无法确认此移交</h1>
            <p class="auth-card__lead">此馆主移交仅限受让人本人账号确认。请确认您当前登录的账号是否正确。</p>
            <p><a class="button button--ghost" href="<?= e(url('/dashboard')) ?>">返回我的空间</a></p>
        <?php else: ?>
            <h1>确认接任馆主</h1>
            <p class="auth-card__lead">
                原馆主 <strong><?= e((string) $transfer['from_name']) ?></strong> 邀请您接任纪念馆
                <strong>「<?= e((string) $transfer['memorial_title']) ?>」</strong> 的馆主身份。
                确认后，您将拥有该纪念馆的完整管理权，原馆主将转为协作者。
            </p>
            <form method="post" action="<?= e(url('/stewardship/transfer/' . (string) $token)) ?>" class="form">
                <?= csrf_field() ?>
                <button class="button button--wide" type="submit">确认接任馆主</button>
            </form>
            <p class="auth-card__foot"><a href="<?= e(url('/dashboard')) ?>">暂不接任，返回我的空间</a></p>
        <?php endif; ?>
    </div>
</section>
