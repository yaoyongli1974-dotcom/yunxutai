<article>
    <div class="shell">
        <header class="dash-head">
            <div>
                <p class="eyebrow">个人数字记忆中心</p>
                <h1><?= e($user['display_name']) ?>，你在这里保管着 <?= count($memorials) ?> 座纪念馆、<?= count($families ?? []) ?> 个家族空间</h1>
                <p class="dash-head__greet">从个人工作台进入我的记忆、家族、纪念馆、档案、待办与 AI 工作；所有统计与列表都只包含你有权查看的资料。</p>
            </div>
            <a class="button" href="<?= e(url('/manage/memorials/new')) ?>">为亲人创建纪念馆</a>
        </header>

        <section class="section--tight" aria-label="个人概览">
            <div class="grid grid--3">
                <article class="card">
                    <p class="eyebrow">我的记忆</p>
                    <h2 style="margin-top:0;"><?= (int) ($stats['memories'] ?? 0) ?></h2>
                    <p class="small muted" style="margin-bottom:0;">人物 <?= (int) ($stats['persons'] ?? 0) ?> · 档案 <?= (int) ($stats['archives'] ?? 0) ?> · 事件 <?= (int) ($stats['events'] ?? 0) ?> · 器物 <?= (int) ($stats['heirlooms'] ?? 0) ?></p>
                </article>
                <article class="card">
                    <p class="eyebrow">我的家族 / 纪念馆</p>
                    <h2 style="margin-top:0;"><?= (int) ($stats['families'] ?? 0) ?> / <?= (int) ($stats['memorials'] ?? 0) ?></h2>
                    <p class="small muted" style="margin-bottom:0;"><a class="text-link" href="<?= e(url('/families')) ?>">进入家族空间</a></p>
                </article>
                <article class="card">
                    <p class="eyebrow">我的待办 / AI 工作</p>
                    <h2 style="margin-top:0;"><?= (int) ($stats['todos'] ?? 0) ?> / <?= (int) ($stats['ai_tasks'] ?? 0) ?></h2>
                    <p class="small muted" style="margin-bottom:0;"><a class="text-link" href="<?= e(url('/notifications')) ?>">未读通知 <?= (int) ($stats['unread_notifications'] ?? 0) ?> 条</a> · <a class="text-link" href="<?= e(url('/contributions')) ?>">我的贡献记录</a></p>
                </article>
            </div>
        </section>

        <hr class="divider">
        <section style="margin-bottom:2rem;" aria-label="我的记忆">
            <div class="section-heading section-heading--row" style="margin-bottom:1rem;">
                <div>
                    <p class="eyebrow">我的记忆</p>
                    <h2 style="font-size:1.3rem;margin-bottom:0.2rem;">我创建或参与整理的资料</h2>
                </div>
                <a class="text-link" href="<?= e(url('/families')) ?>">从家族继续整理</a>
            </div>
            <?php if (($memoryItems ?? []) === []): ?>
                <div class="notice-card"><p style="margin:0;">还没有由你创建的记忆条目。可进入家族空间补充人物、上传档案或记录口述历史。</p></div>
            <?php else: ?>
                <div class="grid grid--3">
                    <?php foreach ($memoryItems as $item): ?>
                        <article class="card">
                            <p class="eyebrow" style="margin-bottom:0.25rem;"><?= e(match ((string) $item['type']) {
                                'person' => '人物', 'archive' => '档案', 'event' => '历史事件',
                                'heirloom' => '传家宝', 'exhibition' => '数字展馆', 'oral' => '口述历史', default => '记忆',
                            }) ?> · <?= e((string) ($item['family_name'] ?? '')) ?></p>
                            <h3 style="margin-top:0;font-size:1.05rem;"><a href="<?= e(url((string) $item['url'])) ?>" style="text-decoration:none;color:inherit;"><?= e((string) $item['title']) ?></a></h3>
                            <?php if ((string) ($item['excerpt'] ?? '') !== ''): ?><p class="small muted"><?= e((string) $item['excerpt']) ?></p><?php endif; ?>
                            <p class="small muted" style="margin-bottom:0;"><?= e((string) ($item['date'] ?? '')) ?></p>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <hr class="divider">
        <section style="margin-bottom:2rem;" aria-label="我的待办">
            <div class="section-heading section-heading--row" style="margin-bottom:1rem;">
                <div>
                    <p class="eyebrow">我的待办</p>
                    <h2 style="font-size:1.3rem;margin-bottom:0.2rem;">需要我处理的事项</h2>
                </div>
                <span class="chip">共 <?= (int) (($todos['counts']['total'] ?? 0)) ?> 项</span>
            </div>
            <?php if ((int) ($todos['counts']['total'] ?? 0) === 0): ?>
                <div class="notice-card"><p style="margin:0;">当前没有待处理事项。可以继续整理家族资料或查看 AI 工作。</p></div>
            <?php else: ?>
                <div class="grid grid--3">
                    <?php
                    $todoCards = [];
                    foreach (($todos['merge_candidates'] ?? []) as $row) {
                        $todoCards[] = ['重复人物候选', $row['person_name'] . ' / ' . $row['candidate_name'], $row['family_name'], '/families/' . (int) $row['family_id'] . '/persons/merge'];
                    }
                    foreach (($todos['pending_relationships'] ?? []) as $row) {
                        $todoCards[] = ['待审人物关系', $row['person_a_name'] . ' ↔ ' . $row['person_b_name'], $row['family_name'], '/families/' . (int) $row['family_id'] . '/genealogy'];
                    }
                    foreach (($todos['pending_facts'] ?? []) as $row) {
                        $todoCards[] = ['AI 事实待确认', $row['fact_content'], $row['family_name'], '/families/' . (int) $row['family_id'] . '/ai'];
                    }
                    foreach (($todos['pending_archive_deletions'] ?? []) as $row) {
                        $todoCards[] = ['档案删除待审批', $row['title'], $row['family_name'], '/families/' . (int) $row['family_id'] . '/archives'];
                    }
                    foreach (($todos['pending_submissions'] ?? []) as $row) {
                        $todoCards[] = ['记忆投稿待审核', $row['title'], $row['family_name'] ?: $row['memorial_title'], '/manage/memorials/' . (int) $row['memorial_id'] . '/submissions'];
                    }
                    foreach (($todos['pending_invitations'] ?? []) as $row) {
                        $todoCards[] = ['家族邀请待接受', $row['family_name'] . '（' . $row['role'] . '）', '家族邀请', '/families'];
                    }
                    foreach (($todos['draft_memorials'] ?? []) as $row) {
                        $todoCards[] = ['草稿纪念馆', $row['title'], '纪念馆', '/manage/memorials/' . (int) $row['id']];
                    }
                    ?>
                    <?php foreach (array_slice($todoCards, 0, 9) as $card): ?>
                        <article class="card">
                            <p class="eyebrow" style="margin-bottom:0.25rem;"><?= e($card[0]) ?> · <?= e($card[2]) ?></p>
                            <h3 style="margin-top:0;font-size:1.05rem;"><a href="<?= e(url($card[3])) ?>" style="text-decoration:none;color:inherit;"><?= e(mb_substr((string) $card[1], 0, 60)) ?></a></h3>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <hr class="divider">
        <section style="margin-bottom:2rem;" aria-label="我的档案与 AI 工作">
            <div class="section-heading section-heading--row" style="margin-bottom:1rem;">
                <div>
                    <p class="eyebrow">我的档案</p>
                    <h2 style="font-size:1.3rem;margin-bottom:0.2rem;">最近可访问的数字档案</h2>
                </div>
            </div>
            <?php if (($workbenchArchives ?? []) === []): ?>
                <div class="notice-card"><p style="margin:0;">还没有可访问的档案。进入家族档案馆即可上传照片、文献与音视频。</p></div>
            <?php else: ?>
                <table class="table"><thead><tr><th>档案</th><th>家族</th><th>隐私</th><th>状态</th></tr></thead><tbody>
                <?php foreach ($workbenchArchives as $archive): ?>
                    <tr>
                        <td><a class="text-link" href="<?= e(url('/archives/' . (int) $archive['id'])) ?>"><?= e((string) $archive['title']) ?></a></td>
                        <td><?= e((string) ($archive['family_name'] ?? '')) ?></td>
                        <td><?= e((string) ($archive['privacy'] ?? '')) ?></td>
                        <td><?= e((string) ($archive['status'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>

            <div class="section-heading section-heading--row" style="margin:2rem 0 1rem;">
                <div>
                    <p class="eyebrow">我的 AI 工作</p>
                    <h2 style="font-size:1.3rem;margin-bottom:0.2rem;">AI 记忆工坊任务</h2>
                </div>
            </div>
            <?php if (($aiTasks ?? []) === []): ?>
                <div class="notice-card"><p style="margin:0;">还没有 AI 任务。可在家族 AI 工坊中从档案或文字创建整理任务。</p></div>
            <?php else: ?>
                <table class="table"><thead><tr><th>任务</th><th>家族</th><th>状态</th><th>创建时间</th></tr></thead><tbody>
                <?php foreach ($aiTasks as $task): ?>
                    <tr>
                        <td><a class="text-link" href="<?= e(url('/families/' . (int) $task['family_id'] . '/ai')) ?>"><?= e((string) ($task['workflow_type'] ?? '')) ?> #<?= (int) ($task['id'] ?? 0) ?></a></td>
                        <td><?= e((string) ($task['family_name'] ?? '')) ?></td>
                        <td><?= e((string) ($task['status'] ?? '')) ?></td>
                        <td><?= e((string) ($task['created_at'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
        </section>

        <?php if ($memorials === []): ?>
            <?php $onboardingKey = 'yxt-onboarding-dismissed-' . (int) ($user['id'] ?? 0); ?>
            <aside class="notice-card onboarding" data-onboarding data-onboarding-key="<?= e($onboardingKey) ?>" aria-label="新手引导">
                <div class="onboarding__head">
                    <div>
                        <p class="eyebrow">从零开始</p>
                        <h2 class="onboarding__title">五步，把回忆安放好</h2>
                    </div>
                    <button class="button button--small button--ghost onboarding__skip" type="button" data-onboarding-dismiss>跳过引导</button>
                </div>
                <ol class="onboarding__list">
                    <li class="onboarding__step">
                        <span class="onboarding__num" aria-hidden="true">1</span>
                        <span><a class="text-link" href="<?= e(url('/manage/memorials/new')) ?>">创建纪念馆</a><span class="onboarding__hint">免费，默认私密</span></span>
                    </li>
                    <li class="onboarding__step">
                        <span class="onboarding__num" aria-hidden="true">2</span>
                        <span><span class="onboarding__label">添加纪念人物</span><span class="onboarding__hint">填写逝者信息与生平</span></span>
                    </li>
                    <li class="onboarding__step">
                        <span class="onboarding__num" aria-hidden="true">3</span>
                        <span><span class="onboarding__label">上传第一批资料</span><span class="onboarding__hint">照片、声音、文字与文件</span></span>
                    </li>
                    <li class="onboarding__step">
                        <span class="onboarding__num" aria-hidden="true">4</span>
                        <span><span class="onboarding__label">AI 整理（可跳过）</span><span class="onboarding__hint">生成生平草稿，随时可跳过</span></span>
                    </li>
                    <li class="onboarding__step">
                        <span class="onboarding__num" aria-hidden="true">5</span>
                        <span><span class="onboarding__label">邀请家人</span><span class="onboarding__hint">由馆主发出链接，家人主动接受</span></span>
                    </li>
                </ol>
            </aside>
        <?php endif; ?>

        <div class="section--tight" style="padding-bottom:3.5rem;">
            <?php if ($memorials !== []): ?>
                <div class="mem-admin-list">
                    <?php foreach ($memorials as $memorial): ?>
                        <?php $memberRole = (string) $memorial['member_role']; ?>
                        <div class="mem-admin-card">
                            <span class="mem-admin-card__glyph" aria-hidden="true"><?= e(mb_substr((string) $memorial['full_name'], 0, 1)) ?></span>
                            <div class="mem-admin-card__body">
                                <h3>
                                    <a href="<?= e(url('/m/' . $memorial['slug'])) ?>" style="text-decoration:none;color:inherit;"><?= e($memorial['title']) ?></a>
                                </h3>
                                <p class="mem-admin-card__meta">
                                    逝者：<?= e((string) $memorial['full_name']) ?>
                                    <?php if (life_dates($memorial) !== ''): ?> · <?= e(life_dates($memorial)) ?><?php endif; ?>
                                </p>
                            </div>
                            <div class="mem-admin-card__actions">
                                <span class="chip chip--accent"><?= e(role_label($memberRole)) ?></span>
                                <?php if (in_array($memberRole, ['owner', 'editor'], true)): ?>
                                    <a class="button button--small" href="<?= e(url('/manage/memorials/' . (int) $memorial['id'])) ?>">管理</a>
                                <?php endif; ?>
                                <a class="button button--small button--ghost" href="<?= e(url('/m/' . $memorial['slug'])) ?>">查看公开页</a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <?php App\Core\View::partial('partials/empty-state', [
                    'title' => '还没有你参与的纪念馆',
                    'text' => '免费的。创建后可邀请家人一起编辑。',
                    'glyph' => '园',
                    'action' => ['href' => url('/manage/memorials/new'), 'label' => '为亲人创建纪念馆'],
                ]); ?>
            <?php endif; ?>

            <?php if (($upcomingAnniversaries ?? []) !== []): ?>
                <hr class="divider">
                <section style="margin-bottom:2rem;" aria-label="近期纪念日与传统祭扫日">
                    <div class="section-heading section-heading--row" style="margin-bottom:1rem;">
                        <div>
                            <p class="eyebrow">时节与纪念日</p>
                            <h2 style="font-size:1.3rem;margin-bottom:0.2rem;">未来 45 天纪念日与传统祭扫日</h2>
                        </div>
                        <div style="display:flex;gap:0.75rem;flex-wrap:wrap;">
                            <a class="text-link" href="<?= e(url('/account?tab=profile#calendar-subscriptions')) ?>">订阅到手机日历 (.ics)</a>
                            <a class="text-link" href="<?= e(url('/notifications')) ?>">通知偏好设置</a>
                        </div>
                    </div>
                    <div class="grid grid--3">
                        <?php foreach ($upcomingAnniversaries as $item): ?>
                            <article class="card">
                                <p class="eyebrow" style="margin-bottom:0.25rem;">
                                    <?= $item['days_left'] === 0 ? '今日' : ('还有 ' . (int) $item['days_left'] . ' 天') ?> · <?= e((string) $item['calendar']) ?>
                                </p>
                                <h3 style="margin-top:0;font-size:1.05rem;">
                                    <a href="<?= e(url((string) $item['link'])) ?>" style="text-decoration:none;color:inherit;"><?= e((string) $item['title']) ?></a>
                                </h3>
                                <p class="small muted" style="margin-bottom:0;"><?= e((string) $item['date']) ?> · <?= e((string) $item['subtitle']) ?></p>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>

            <hr class="divider">
            <section style="margin-bottom:2rem;" aria-label="我的家族空间">
                <div class="section-heading section-heading--row" style="margin-bottom:1.1rem;">
                    <div>
                        <p class="eyebrow">家族空间 · 2.0</p>
                        <h2 style="font-size:1.35rem;margin-bottom:0.2rem;">家族谱系、数字档案馆与 AI 记忆工坊</h2>
                        <p class="small muted" style="margin:0;">与家人协作整理人物档案、亲属关系、老照片文献、时间轴与数字展馆。</p>
                    </div>
                    <div style="display:flex;gap:0.6rem;flex-wrap:wrap;">
                        <a class="button button--small button--ghost" href="<?= e(url('/notifications')) ?>">通知中心<?= ((int) ($unreadNotifications ?? 0)) > 0 ? '（' . (int) $unreadNotifications . '）' : '' ?></a>
                        <a class="button button--small" href="<?= e(url('/families/new')) ?>">创建家族</a>
                    </div>
                </div>
                <?php if (($families ?? []) !== []): ?>
                    <div class="grid grid--3">
                        <?php foreach ($families as $family): ?>
                            <?php $fid = (int) $family['id']; ?>
                            <article class="card">
                                <h3 style="margin-top:0;">
                                    <a href="<?= e(url('/families/' . $fid)) ?>" style="text-decoration:none;color:inherit;"><?= e((string) $family['name']) ?></a>
                                </h3>
                                <p class="muted small">角色：<?= e((string) ($family['member_role'] ?? 'member')) ?> · <?= e((string) ($family['privacy'] ?? 'private')) ?></p>
                                <?php if (!empty($family['description'])): ?>
                                    <p class="small"><?= e(mb_substr((string) $family['description'], 0, 72)) ?></p>
                                <?php endif; ?>
                                <p class="small" style="margin-bottom:0;display:flex;gap:0.75rem;flex-wrap:wrap;">
                                    <a class="text-link" href="<?= e(url('/families/' . $fid)) ?>">进入空间</a>
                                    <a class="text-link" href="<?= e(url('/families/' . $fid . '/genealogy')) ?>">谱系</a>
                                    <a class="text-link" href="<?= e(url('/families/' . $fid . '/archives')) ?>">档案馆</a>
                                    <a class="text-link" href="<?= e(url('/families/' . $fid . '/ai')) ?>">AI 工坊</a>
                                </p>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="notice-card">
                        <p style="margin-top:0;">你还没有加入任何家族空间。创建后可以建立人物档案、整理数字档案、使用 AI 辅助整理口述史，并邀请亲属共同维护。</p>
                        <p style="margin-bottom:0;">
                            <a class="button button--small" href="<?= e(url('/families/new')) ?>">创建第一个家族</a>
                            <a class="button button--small button--ghost" href="<?= e(url('/families')) ?>">查看家族列表</a>
                        </p>
                    </div>
                <?php endif; ?>
            </section>

            <hr class="divider">
            <div class="split" style="align-items:flex-start;">
                <div>
                    <p class="eyebrow">家人邀请</p>
                    <h3 style="font-size:1.05rem;">收到了来自馆主的邀请链接？</h3>
                    <p class="small muted">打开那条邀请链接即可加入。这里的合作都必须由已登录的账号主动接受，平台不会替你加入任何馆。</p>
                </div>
                <div>
                    <p class="eyebrow">账号与数据</p>
                    <h3 style="font-size:1.05rem;">改名、改密码与数据权利</h3>
                    <p class="small muted">资料导出、删除或撤回授权等申请，在<a href="<?= e(url('/account')) ?>">账号设置</a>里提交，平台会人工核验后处理。</p>
                    <p class="small muted" style="margin:0;"><a class="button button--small button--ghost" href="<?= e(url('/account')) ?>">进入账号设置</a></p>
                </div>
            </div>
        </div>
    </div>
</article>
