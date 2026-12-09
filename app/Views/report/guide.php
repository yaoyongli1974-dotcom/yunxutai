<article>
    <div class="shell page-head">
        <p class="eyebrow">投诉与举报</p>
        <h1>向我们报告不实或不当内容</h1>
        <p class="page-head__meta">为避免误伤与保护私密纪念馆隐私，请从对应纪念馆或内容页发起针对性举报；如无法找到对应页面，也可直接联系平台。</p>
    </div>

    <section class="section section--tight" style="padding-bottom:3rem;">
        <div class="shell report-shell">
            <div>
                <h2>通过纪念馆页面提交（推荐）</h2>
                <ol style="line-height:2;color:var(--ink-soft);font-size:0.95rem;">
                    <li>前往<a class="text-link" href="<?= e(url('/memorials')) ?>">公开纪念馆列表</a>，或打开家人分享的具体纪念馆链接；</li>
                    <li>在纪念馆底部点击「投诉与举报」，或直接在某条留言、文章下方点击「举报」；</li>
                    <li>选择举报类型（如“活人被祭拜”“冒用身份”“侵犯隐私”等）并填写具体情况提交。</li>
                </ol>
                <p class="small muted">涉及“活人被祭拜”或“虚构逝者”的举报会自动升级为紧急工单，平台会优先核查并在必要时先行暂停展示。</p>
                <p style="margin-top:1.4rem;">
                    <a class="button button--small" href="<?= e(url('/memorials')) ?>">查找公开纪念馆</a>
                    <a class="button button--small button--ghost" href="<?= e(url('/about#reporting')) ?>">阅读完整举报说明</a>
                </p>
            </div>
            <aside class="report-aside">
                <h3>无法定位页面或紧急求助</h3>
                <?php $supportEmail = trim((string) config('app.support_email', '')); ?>
                <?php if ($supportEmail !== ''): ?>
                    <p>如果涉及私密链接无法打开、冒名建馆或紧急侵权情况，请将相关链接、截图及联系方式发送至平台邮箱：<a class="text-link" href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>。</p>
                <?php endif; ?>
                <p class="muted small" style="margin-bottom:0;">涉及人身安全或正在发生的违法行为，请第一时间拨打 110 报警并保留相关证据。</p>
            </aside>
        </div>
    </section>
</article>
