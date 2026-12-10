<?php
$siteName = trim((string) config('app.name', '云叙台'));
$contactName = trim((string) config('site.contact_name', ''));
$contactEmail = trim((string) config('site.contact_email', config('app.support_email', '')));
$contactPhone = trim((string) config('site.contact_phone', ''));
$serviceWechat = trim((string) config('site.service_wechat', ''));
$serviceHours = trim((string) config('site.service_hours', ''));
$hasContact = $contactName !== '' || $contactEmail !== '' || $contactPhone !== '' || $serviceWechat !== '' || $serviceHours !== '';
$operatorName = trim((string) config('site.operator_name', ''));
$operatorAddress = trim((string) config('site.operator_address', ''));
$operationNote = trim((string) config('site.operation_note', ''));
$copyright = trim((string) config('site.copyright', ''));
$hasOperator = $operatorName !== '' || $operatorAddress !== '' || $operationNote !== '' || $copyright !== '';
?>
<article>
    <div class="shell page-head page-head--split">
        <div class="page-head__main">
            <p class="eyebrow">关于<?= e($siteName) ?></p>
            <h1>一个安放记忆的地方，不是橱窗</h1>
            <p class="page-head__meta">记取来时路，安放未尽言。</p>
        </div>
        <aside class="hero__aside" aria-hidden="true">
            <ul class="hero__aside-list">
                <li>长期保存</li>
                <li>安静克制</li>
                <li>家族协作</li>
            </ul>
            <span class="seal seal--plain">叙</span>
        </aside>
    </div>

    <div class="section--tight" style="padding-bottom:1rem;">
        <div class="shell">
            <div class="prose prose--page" style="font-size:0.98rem;">
                <p><?= e($siteName) ?>是一家面向普通家庭的网络纪念平台。我们为逝去的亲人提供长期保存的纪念馆：生平与影像、家族的故事、亲友的祭奠与留言，都放在同一处。</p>
                <p>我们相信纪念这件事有自己的分量——它应当安静、具体、经得起岁月。所以这里没有香火排行榜，没有积分与徽章，不推送广告，也不引诱你充值更多。祭奠是免费的，想写多长写多短都随你。</p>
            </div>
        </div>
    </div>

    <section class="section">
        <div class="shell">
            <div class="section-heading">
                <p class="eyebrow">我们坚持的几件事</p>
                <h2>克制的原则</h2>
            </div>
            <div class="grid grid--3">
                <article class="card">
                    <h3>隐私优先</h3>
                    <p>是否公开、是否被搜索引擎收录，由馆主决定。私密馆的每张照片都经过服务端鉴权，知道链接也拿不到内容。</p>
                </article>
                <article class="card">
                    <h3>不游戏化</h3>
                    <p>献花、点烛记录次数但不排名、不升级、不提醒。比较逝者的受祭次数，不是我们理解的纪念。</p>
                </article>
                <article class="card">
                    <h3>逝者身份严肃</h3>
                    <p>创建纪念馆需要作出声明，确认逝者已经离去、你有相应权利。新馆默认私密，提交死亡证明或亲属关系材料并经人工核验后，才允许公开。</p>
                </article>
            </div>
        </div>
    </section>

    <section class="section" id="verification">
        <div class="shell">
            <div class="section-heading">
                <p class="eyebrow">身份核验</p>
                <h2>公开之前，先确认这座纪念馆应当存在</h2>
                <p class="muted" style="max-width:42em;">网络祭奠最常见的伤害，是一座未经核实的纪念馆被长期传播。我们把核验放在公开之前，而不是等举报发生后再补救。</p>
            </div>
            <div class="split">
                <div class="prose prose--page">
                    <p><strong>1. 新馆从私密开始。</strong>创建时不能选择公开，只有馆主与受邀协作者能看到内容。</p>
                    <p><strong>2. 提交可核验的材料。</strong>死亡证明或官方死亡登记、亲属关系证明、已通过的申领记录，或其他能说明身份与授权的材料；同时写清你与逝者的关系。</p>
                    <p><strong>3. 平台人工审核。</strong>管理员会核对姓名、材料出具时间与关系是否成立；无法确认的会驳回并说明需要补充什么。通过后，纪念馆才会显示「身份材料已核验」，并允许公开或进入搜索。</p>
                    <p><strong>4. 材料单独保存。</strong>核验材料不在相册里，也没有公开链接；只有授权管理员在处理时能查看，下载会留下审计记录。你可以申请删除材料，删除后核验标记失效，纪念馆回到私密。</p>
                </div>
                <aside class="notice-card">
                    <h3>这意味着什么</h3>
                    <p>未核验的纪念馆即使被直接改成公开，访客仍然看不到，列表与搜索引擎也会排除它。</p>
                    <p>发现活人被祭奠、冒用身份或虚假信息，请使用举报入口；这类举报会被标记为紧急，平台可先行暂停再核查。</p>
                    <p class="muted" style="margin-bottom:0;">核验不收取费用，也不影响基础纪念功能。</p>
                </aside>
            </div>
        </div>
    </section>

    <section class="section section--tint">
        <div class="shell">
            <p class="eyebrow">收费与免费</p>
            <h2>免费的部分，不设门槛</h2>
            <div class="split split--start">
                <div>
                    <p class="muted small">创建纪念馆、上传照片、写文章、祭奠与留言，全部免费。收费的只有照片修复、纪念视频等需要人工完成的具体工作，明码标价，详见<a href="<?= e(url('/services')) ?>">纪念服务</a>。我们从不售卖虚拟祭品。</p>
                </div>
                <div class="notice-card">
                    <h3>每一座馆都有举报入口</h3>
                    <p>进入任一纪念馆，页面底部都有「投诉与举报」。发现不实、冒名或不当内容，随时可以提交举报，平台会在后台核查跟进。</p>
                </div>
            </div>
        </div>
    </section>

    <?php if ($hasOperator): ?>
        <section class="section section--tint" id="operator">
            <div class="shell">
                <p class="eyebrow">运营信息</p>
                <h2>谁在维护云叙台</h2>
                <div class="prose prose--page">
                    <?php if ($operatorName !== ''): ?><p><strong>运营主体：</strong><?= e($operatorName) ?></p><?php endif; ?>
                    <?php if ($operatorAddress !== ''): ?><p><strong>联系地址：</strong><?= e($operatorAddress) ?></p><?php endif; ?>
                    <?php if ($operationNote !== ''): ?><p><?= nl2br(e($operationNote)) ?></p><?php endif; ?>
                    <?php if ($copyright !== ''): ?><p class="muted small"><?= e($copyright) ?></p><?php endif; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <section class="section" id="reporting">
        <div class="shell report-shell" style="padding:1rem 0 0;">
            <div>
                <p class="eyebrow">投诉与举报</p>
                <h2>发现不当内容，这样告诉我们</h2>
                <div class="prose prose--page">
                    <p>举报入口就在每个纪念馆页面的底部。打开链接后，我们先核实你的举报对象，再补写具体情况：</p>
                </div>
                <ol class="report-steps">
                    <li>进入涉及问题的<b>纪念馆页面</b>（可从「纪念馆」栏目或家人分享的链接进入）；</li>
                    <li>页面底部找到「投诉与举报」按钮并点开；</li>
                    <li>按提示选择举报类型、写下情况，填写称呼与联系方式后提交（需要回答一个简单的验证问题）。</li>
                </ol>
                <p class="small muted">如果被举报的是某条具体留言或某篇文章，也可以直接在对应内容下点击「举报」。平台收到后会在后台核查，并可能在必要时暂停相关展示，处理结果会通过你留下的联系方式反馈。</p>
            </div>
            <aside class="report-aside">
                <h3>紧急情况</h3>
                <p>涉及人身安全或正在发生的违法行为，请先联系警方（110）并向平台提供参考信息。内容类问题，我们会按流程核查。</p>
                <h3>争议处理</h3>
                <p>如果举报影响到了你的亲属与照片，可以在申诉时写清缘由，平台会重新核查，不凭单方陈述直接处理。</p>
                <?php if ($hasContact): ?>
                    <h3>平台联系与客服</h3>
                    <p>
                        <?php if ($contactName !== ''): ?>联系人：<?= e($contactName) ?><br><?php endif; ?>
                        <?php if ($contactPhone !== ''): ?>电话：<a class="text-link" href="tel:<?= e((string) preg_replace('/[^0-9+]/', '', $contactPhone)) ?>"><?= e($contactPhone) ?></a><br><?php endif; ?>
                        <?php if ($contactEmail !== ''): ?>邮箱：<a class="text-link" href="mailto:<?= e($contactEmail) ?>"><?= e($contactEmail) ?></a><br><?php endif; ?>
                        <?php if ($serviceWechat !== ''): ?>客服微信：<?= e($serviceWechat) ?><br><?php endif; ?>
                        <?php if ($serviceHours !== ''): ?>服务时间：<?= e($serviceHours) ?><?php endif; ?>
                    </p>
                <?php endif; ?>
            </aside>
        </div>
    </section>
</article>
