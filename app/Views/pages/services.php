<?php
$commerceEnabled = (bool) config('payment.commerce_enabled', true);
?>
<article>
    <div class="shell page-head">
        <p class="eyebrow">长期纪念服务</p>
        <h1>把家中的记忆，慢慢整理成形</h1>
        <p class="page-head__meta">每一项都是具体可交付的工作，明码标价；不卖虚拟祭品，不做任何排名。</p>
    </div>

    <section class="section">
        <div class="shell">
            <div class="grid grid--2">
                <article class="card service-card">
                    <span class="service-card__glyph" aria-hidden="true">修</span>
                    <h3>老照片修复</h3>
                    <p>破损、发黄、模糊的纸质照片，逐张修复或数码翻新。先出小样，确认后交付原图与成品文件，不满意不收尾款。</p>
                    <p class="service-card__price">参考价 80–300 元/张，按破损程度与张数计价；先出样稿，确认后再收尾款。</p>
                </article>
                <article class="card service-card">
                    <span class="service-card__glyph" aria-hidden="true">影</span>
                    <h3>纪念视频</h3>
                    <p>把照片、旧影像与家人的口述剪成一部安静的生活回顾短片，用于灵堂、追思会或家人间流传。</p>
                    <p class="service-card__price">参考价 600–3000 元/支，按成片时长、素材数量与配音方式计价；分镜确认后开工。</p>
                </article>
                <article class="card service-card">
                    <span class="service-card__glyph" aria-hidden="true">述</span>
                    <h3>生平文章整理</h3>
                    <p>以访谈和旧材料为底本，把零散记忆整理成生平文稿，可直接放入纪念馆，也适合作为家传文稿留存。</p>
                    <p class="service-card__price">参考价 300–1200 元/篇，按访谈次数与字数计价；包含一次修改。</p>
                </article>
                <article class="card service-card">
                    <span class="service-card__glyph" aria-hidden="true">谱</span>
                    <h3>家族数字档案</h3>
                    <p>家族成员名录与关系、迁徙与大事年表、老照片与口述史的数字化归档与保存。</p>
                    <p class="service-card__price">参考价 1500 元起/族卷，按人数、资料量与数字化工作量逐项列明。</p>
                </article>
            </div>
            <div class="grid grid--2" style="margin-top:1.3rem;">
                <article class="card service-card">
                    <span class="service-card__glyph" aria-hidden="true">园</span>
                    <h3>机构版平台</h3>
                    <p>面向殡葬服务机构与纪念园区：品牌化的纪念页面、机构管理后台与数字档案服务。合作开始前会书面确认双方资质与边界。</p>
                    <p class="service-card__price">按机构规模与功能范围书面报价，不按“香火”或祭奠次数分成。</p>
                </article>
                <article class="card service-card">
                    <span class="service-card__glyph" aria-hidden="true">库</span>
                    <h3>存储扩容与账单中心</h3>
                    <p>默认赠送个人 500 MB 与家族 2 GB 空间；需要存放海量高清老照片与纪念视频的家庭，可随时在线透明扩容并查看账单。</p>
                    <p><a class="button button--small button--ghost" href="<?= e(url('/billing')) ?>">查看存储套餐与在线支付</a></p>
                </article>
            </div>
        </div>
    </section>

    <section class="section" aria-label="交付样例参考">
        <div class="shell">
            <div class="page-head" style="padding:0 0 1.2rem;">
                <p class="eyebrow">交付样例</p>
                <h2>先看成品标准，再决定是否委托</h2>
                <p class="muted">每项手工整理服务均先提供书面报价与样稿预览，经家属确认满意后再交付完整原件。</p>
            </div>
            <div class="grid grid--3">
                <article class="card">
                    <h3>老照片修复 · 折痕与褪色还原</h3>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;margin:0.75rem 0;">
                        <div style="border:1px dashed #c8b89e;background:#efe6d5;padding:0.75rem;text-align:center;">
                            <svg viewBox="0 0 120 80" width="100%" height="68" role="img" aria-label="修复前泛黄折痕示意">
                                <rect width="120" height="80" fill="#e5d7be"/>
                                <circle cx="60" cy="30" r="14" fill="#b7a48a" opacity="0.7"/>
                                <path d="M36 74 C36 52,84 52,84 74" fill="#b7a48a" opacity="0.65"/>
                                <line x1="12" y1="0" x2="96" y2="80" stroke="#fbf8f1" stroke-width="2.5"/>
                                <line x1="88" y1="0" x2="64" y2="80" stroke="#d1c0a3" stroke-width="1.5"/>
                            </svg>
                            <span class="small muted">修复前：泛黄折痕</span>
                        </div>
                        <div style="border:1px solid #9c3d33;background:#fbf8f1;padding:0.75rem;text-align:center;">
                            <svg viewBox="0 0 120 80" width="100%" height="68" role="img" aria-label="修复后清晰还原示意">
                                <rect width="120" height="80" fill="#f7f1e6"/>
                                <circle cx="60" cy="30" r="14" fill="#5d6f55"/>
                                <path d="M36 74 C36 52,84 52,84 74" fill="#5d6f55"/>
                            </svg>
                            <span class="small" style="color:#9c3d33;">修复后：高清原图</span>
                        </div>
                    </div>
                    <p class="small muted">交付物：高清无损 PNG + 打印级 JPEG + 修复前后对比图；保留自然年代质感，不做失真磨皮。</p>
                </article>
                <article class="card">
                    <h3>生平文稿 · 叙事排版样例</h3>
                    <blockquote style="margin:0.75rem 0;padding:0.75rem 0.9rem;background:#fbf8f1;border-left:3px solid #9c3d33;font-size:0.9rem;line-height:1.7;">
                        “一九五八年秋，父亲带着一只藤箱从苏州北上，在机修车间一干便是三十六年。家里至今留着他手写的笔记……”
                    </blockquote>
                    <p class="small muted">交付物：约 1500–3500 字生平长文 + 可直接导入纪念馆的 Markdown/可打印排版本，含 1 次全家审校修改。</p>
                </article>
                <article class="card">
                    <h3>家族数字档案 · 整卷目录</h3>
                    <ul class="small" style="margin:0.75rem 0;padding-left:1.1rem;line-height:1.75;">
                        <li>01_世系谱图与称谓总表（PDF + SVG）</li>
                        <li>02_家族大事年表与迁徙路线</li>
                        <li>03_老照片高清扫描与语音旁白合集</li>
                        <li>04_整族离线备份 ZIP（脱网永久可阅读）</li>
                    </ul>
                    <p class="small muted">交付物：线上家族空间完整录入 + 离线归档包，数据完全归家族所有。</p>
                </article>
            </div>
        </div>
    </section>

    <?php if (!empty($myRequests)): ?>
    <section class="section" id="my-service-requests">
        <div class="shell">
            <div class="page-head" style="padding:0 0 1rem;">
                <p class="eyebrow">透明进度</p>
                <h2>我的服务预约与报价确认</h2>
                <p class="muted">工作人员更新书面报价或上传样稿说明后，你可以在此核对并一键确认。</p>
            </div>
            <?php
            $typeNames = [
                'photo_restore' => '老照片修复',
                'memorial_video' => '纪念视频',
                'life_archive' => '生平文章整理',
                'family_archive' => '家族数字档案',
                'institution' => '机构合作',
                'other' => '其他',
            ];
            ?>
            <div class="table-wrap" style="border:1px solid var(--line);border-radius:var(--radius);">
                <table class="table">
                    <thead>
                        <tr><th>预约编号</th><th>服务类型</th><th>当前阶段</th><th>书面报价</th><th>样稿与备注</th><th>操作</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($myRequests as $req): ?>
                        <?php $stage = (string) ($req['delivery_stage'] ?? 'submitted'); ?>
                        <tr>
                            <td>#<?= (int) $req['id'] ?><br><span class="small muted"><?= e(substr((string) $req['created_at'], 0, 10)) ?></span></td>
                            <td><?= e($typeNames[$req['service_type']] ?? (string) $req['service_type']) ?></td>
                            <td><strong><?= e($deliveryStages[$stage] ?? $stage) ?></strong></td>
                            <td>
                                <?php if (isset($req['quoted_price_cents']) && $req['quoted_price_cents'] !== null): ?>
                                    <?= e(format_price((int) $req['quoted_price_cents'])) ?>
                                    <?php if (!empty($req['quote_note'])): ?><div class="small muted"><?= e((string) $req['quote_note']) ?></div><?php endif; ?>
                                <?php else: ?>
                                    <span class="muted small">待评估书面报价</span>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <?php if (!empty($req['sample_note'])): ?>
                                    <?= e((string) $req['sample_note']) ?>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($commerceEnabled && (int) ($req['quoted_price_cents'] ?? 0) > 0 && (string) $req['status'] === 'new'): ?>
                                    <form method="post" action="<?= e(url('/billing/checkout')) ?>" style="margin-bottom:0.4rem;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="biz_type" value="service_request">
                                        <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                                        <button type="submit" class="button button--small">支付书面报价 <?= e(format_price((int) $req['quoted_price_cents'])) ?></button>
                                    </form>
                                <?php endif; ?>
                                <?php if (in_array($stage, ['quoted', 'sample_ready'], true)): ?>
                                    <form method="post" action="<?= e(url('/services/requests/' . (int) $req['id'] . '/confirm')) ?>">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="button button--small"><?= $stage === 'quoted' ? '确认书面报价' : '确认样稿验收' ?></button>
                                    </form>
                                <?php elseif (!empty($req['customer_confirmed_at'])): ?>
                                    <span class="small muted">已确认 · <?= e(substr((string) $req['customer_confirmed_at'], 0, 10)) ?></span>
                                <?php else: ?>
                                    <span class="small muted">跟进中</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <section class="section section--tint">
        <div class="shell">
            <div class="page-head" style="padding:0 0 1.4rem;">
                <p class="eyebrow">AI 自助工作室 · 内测</p>
                <h2>馆主可以自己动手整理</h2>
                <p class="muted">在纪念馆管理后台使用。AI 只做辅助：生成结果先给家人核对，默认仅成员可见；各项参考价与说明见下方卡片，所有服务均不自动扣费。</p>
            </div>
            <div class="grid grid--4">
                <?php foreach (($aiServices ?? []) as $service): ?>
                    <article class="card service-card">
                        <span class="service-card__glyph" aria-hidden="true">
                            <?= e(['photo_restore' => '修', 'memorial_video' => '影', 'life_article' => '述', 'family_archive' => '谱'][$service['slug']] ?? 'AI') ?>
                        </span>
                        <h3><?= e($service['name']) ?></h3>
                        <p><?= e($service['description']) ?></p>
                        <p class="service-card__price">
                            <?= e(format_price((int) $service['price_cents'])) ?> / <?= e($service['unit']) ?>
                            <span class="muted small">（<?= e((string) ($service['price_note'] ?? '占位价')) ?>）</span>
                        </p>
                    </article>
                <?php endforeach; ?>
            </div>
            <p style="margin-top:1.4rem;">
                <a class="button button--ghost" href="<?= e(url('/dashboard')) ?>">进入我的纪念馆使用</a>
                <span class="muted small">只有馆主可以发起生成；协作者可查看成员可见的成果。</span>
            </p>
        </div>
    </section>

    <section class="section section--tint">
        <div class="shell report-shell">
            <div>
                <p class="eyebrow">咨询预约</p>
                <h2>说说你想做的事</h2>
                <p class="small muted" style="margin-bottom:1.4rem;">
                    填写后会由工作人员在工作日与你联系。我们不会自动扣费，更不会给你推销任何增值香火。
                    如果暂时不确定想要什么，选「其他」写清楚即可，可请我们出主意。
                </p>

                <?php if (!empty($errors['form'])): ?>
                    <div class="form-error" role="alert" style="margin-bottom:1.2rem;">
                        <p><?= e($errors['form']) ?></p>
                    </div>
                <?php endif; ?>

                <form class="form" method="post" action="<?= e(url('/services')) ?>" style="max-width:34rem;">
                    <?= csrf_field() ?>
                    <div class="hp" aria-hidden="true">
                        <!-- 人类不应填写，仅作蜜罐 -->
                        <label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
                    </div>
                    <label class="field">
                        <span>称呼</span>
                        <input type="text" name="name" value="<?= e($old['name'] ?? '') ?>" maxlength="80" required>
                        <?php if (!empty($errors['name'])): ?><small class="field__error"><?= e($errors['name']) ?></small><?php endif; ?>
                    </label>
                    <label class="field">
                        <span>联系方式（手机号或邮箱）</span>
                        <input type="text" name="contact" value="<?= e($old['contact'] ?? '') ?>" maxlength="190" required>
                        <?php if (!empty($errors['contact'])): ?><small class="field__error"><?= e($errors['contact']) ?></small><?php endif; ?>
                    </label>
                    <label class="field">
                        <span>想咨询的服务</span>
                        <select name="service_type" required>
                            <option value="">请选择…</option>
                            <option value="photo_restore" <?= ($old['service_type'] ?? '') === 'photo_restore' ? 'selected' : '' ?>>老照片修复</option>
                            <option value="memorial_video" <?= ($old['service_type'] ?? '') === 'memorial_video' ? 'selected' : '' ?>>纪念视频</option>
                            <option value="life_archive" <?= ($old['service_type'] ?? '') === 'life_archive' ? 'selected' : '' ?>>生平文章整理</option>
                            <option value="family_archive" <?= ($old['service_type'] ?? '') === 'family_archive' ? 'selected' : '' ?>>家族数字档案</option>
                            <option value="institution" <?= ($old['service_type'] ?? '') === 'institution' ? 'selected' : '' ?>>机构版平台与机构常态合作</option>
                            <option value="other" <?= ($old['service_type'] ?? '') === 'other' ? 'selected' : '' ?>>其他</option>
                        </select>
                        <?php if (!empty($errors['service_type'])): ?><small class="field__error"><?= e($errors['service_type']) ?></small><?php endif; ?>
                    </label>
                    <label class="field">
                        <span>想做的事（选填，2000 字以内）</span>
                        <textarea name="message" rows="5" maxlength="2000" placeholder="比如：想把太爷爷的老照片翻拍修复，并且补充一段生平。"><?= e($old['message'] ?? '') ?></textarea>
                        <?php if (!empty($errors['message'])): ?><small class="field__error"><?= e($errors['message']) ?></small><?php endif; ?>
                    </label>
                    <div class="form__actions">
                        <button class="button" type="submit">提交咨询</button>
                        <span class="form__foot">提交即表示同意仅以联系为目的处理你的信息。</span>
                    </div>
                </form>
            </div>

            <aside class="report-aside">
                <h3>关于收费的原则</h3>
                <ul>
                    <li>建馆、祭奠、留言永久免费，不以次数、年限或“会员等级”限制基础纪念；</li>
                    <li>付费服务在开工前给出书面报价，列明交付物、周期与修改次数；确认后才付款；</li>
                    <li>未开工可全额退款；已开工按已完成进度结算，不收取未事先说明的费用；</li>
                    <li>不自动续费、不默认勾选；不卖虚拟祭品，不设香火值、不排贡献榜；</li>
                    <li>如果你认为某项收费不清楚，请先别付款，随时联系平台。</li>
                </ul>
                <h3 style="margin-top:1.4rem;">数据保障</h3>
                <p class="muted small">服务交付物仅用于你与家人；如涉及照片修复，成品之外的底片与生成过程材料在交付后 60 天删除。详见<a href="<?= e(url('/privacy')) ?>">隐私与数据保护</a>。</p>
            </aside>
        </div>
    </section>
</article>
