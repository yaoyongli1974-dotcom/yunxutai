<?php
/** @var array<int,array<string,mixed>> $memorials */
$homeLayout = (string) config('site.home_layout', 'classic');
$heroEyebrow = trim((string) config('site.hero_eyebrow', ''));
$heroLead = trim((string) config('site.hero_lead', ''));
$heroTitleRaw = trim((string) config('site.hero_title', ''));
if ($heroTitleRaw === '') {
    $heroTitleRaw = "记取来时路，\n安放未尽言。";
}
$heroTitleLines = array_values(array_filter(
    array_map(static fn (string $line): string => trim($line), preg_split('/\R/u', $heroTitleRaw) ?: []),
    static fn (string $line): bool => $line !== ''
));
$heroMemorial = null;
if ($homeLayout === 'gallery') {
    foreach (($memorials ?? []) as $candidate) {
        if (!empty($candidate['cover_media_id'])) {
            $heroMemorial = $candidate;
            break;
        }
    }
}
/** @var array{memorial:array<string,mixed>,events:list<array<string,mixed>>}|null $heroTimeline */
$heroTimeline = $heroTimeline ?? null;
$heroEvents = is_array($heroTimeline) ? ($heroTimeline['events'] ?? []) : [];
$heroTimelineMemorial = is_array($heroTimeline) && $heroEvents !== [] ? ($heroTimeline['memorial'] ?? null) : null;
?>
<section class="hero<?= $heroMemorial !== null ? ' hero--gallery' : '' ?><?= $heroTimelineMemorial !== null ? ' hero--timeline' : '' ?>">
    <div class="shell<?= $heroMemorial !== null ? ' hero__grid' : ($heroTimelineMemorial !== null ? ' hero__grid hero__grid--timeline' : ' hero__split') ?>">
        <div class="hero__inner">
            <?php if ($heroEyebrow !== ''): ?>
                <p class="eyebrow"><?= e($heroEyebrow) ?></p>
            <?php endif; ?>

            <h1 class="fade-rise"><?= implode('<br>', array_map(static fn (string $line): string => e($line), $heroTitleLines)) ?></h1>

            <?php if ($heroLead !== ''): ?>
                <p class="hero__lead fade-rise fade-rise--2"><?= e($heroLead) ?></p>
            <?php endif; ?>

            <div class="hero__actions fade-rise fade-rise--3">
                <?php if (auth_user() !== null): ?>
                    <a class="button" href="<?= e(url('/manage/memorials/new')) ?>">为亲人创建纪念馆</a>
                    <a class="button button--ghost" href="<?= e(url('/dashboard')) ?>">我的纪念馆</a>
                <?php else: ?>
                    <a class="button" href="<?= e(url('/register')) ?>">免费创建纪念馆</a>
                    <a class="button button--ghost button--quiet" href="<?= e(url('/memorials')) ?>">先看看别人的纪念馆</a>
                <?php endif; ?>
            </div>

            <p class="hero__note muted fade-rise fade-rise--4">免费建馆 · 自主选择公开范围 · 没有香火排行榜，也没有诱导消费</p>
        </div>
        <?php if ($heroMemorial === null && $heroTimelineMemorial === null): ?>
            <aside class="hero__aside fade-rise fade-rise--3" aria-hidden="true">
                <ul class="hero__aside-list">
                    <li>数字纪念馆</li>
                    <li>家族谱系</li>
                    <li>数字档案</li>
                </ul>
                <span class="seal seal--plain">叙</span>
            </aside>
        <?php endif; ?>
        <?php if ($heroMemorial !== null): ?>
            <?php $heroSlug = (string) ($heroMemorial['slug'] ?? ''); $heroName = (string) ($heroMemorial['full_name'] ?? ''); ?>
            <figure class="hero__portrait fade-rise fade-rise--3">
                <a href="<?= e(url('/m/' . $heroSlug)) ?>">
                    <img src="<?= e(url('/media/' . (int) $heroMemorial['cover_media_id'])) ?>" alt="<?= e($heroName) ?>的纪念馆照片">
                </a>
                <figcaption>
                    <a class="hero__portrait-name" href="<?= e(url('/m/' . $heroSlug)) ?>"><?= e($heroName) ?></a>
                    <span class="hero__portrait-dates"><?= e(life_dates($heroMemorial)) ?></span>
                    <?php $heroNote = trim((string) ($heroMemorial['summary'] ?? '')); ?>
                    <?php if ($heroNote !== ''): ?>
                        <span class="hero__portrait-note"><?= e(excerpt_text($heroNote, 48)) ?></span>
                    <?php endif; ?>
                </figcaption>
            </figure>
        <?php endif; ?>
        <?php if ($heroTimelineMemorial !== null): ?>
            <?php
            $heroSlug = (string) ($heroTimelineMemorial['slug'] ?? '');
            $heroName = (string) ($heroTimelineMemorial['full_name'] ?? '');
            ?>
            <div class="hero-timeline fade-rise fade-rise--3">
                <p class="hero-timeline__head">
                    <a href="<?= e(url('/m/' . $heroSlug . '/life')) ?>"><?= e($heroName) ?></a>
                    <span><?= e(life_dates($heroTimelineMemorial)) ?></span>
                </p>
                <ol class="hero-timeline__list">
                    <?php foreach ($heroEvents as $event): ?>
                        <?php
                        $eventYear = (string) ($event['year_label'] ?? '');
                        if ($eventYear === '') {
                            $eventYear = format_date((string) ($event['event_date'] ?? ''), 'Y 年') ?: '时间待补';
                        }
                        $eventPlace = trim((string) ($event['location'] ?? ''));
                        ?>
                        <li class="hero-timeline__item">
                            <span class="hero-timeline__year"><?= e($eventYear) ?></span>
                            <span class="hero-timeline__title"><?= e((string) ($event['title'] ?? '')) ?></span>
                            <?php if ($eventPlace !== ''): ?>
                                <span class="hero-timeline__place"><?= e($eventPlace) ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <p class="hero-timeline__foot">
                    <a class="text-link" href="<?= e(url('/m/' . $heroSlug . '/life')) ?>">看完这一生 →</a>
                </p>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="section">
    <div class="shell">
        <div class="section-heading">
            <p class="eyebrow">一种克制而长久的纪念</p>
            <h2>让记忆有处安放，让思念不用赶时间</h2>
            <p class="muted" style="max-width:40em;">忘记一个人的样子，往往是从遗漏一件小事开始的。我们提供的是存放这些小事的地方——不催促、不热闹、不比较。</p>
        </div>
        <div class="grid grid--3">
            <article class="card">
                <h3>生平与影像</h3>
                <p>把老人的生平、老照片、纪念文章整理成一份可以长期保存的数字档案，按时间记述，供后代查证与追想。</p>
            </article>
            <article class="card">
                <h3>亲友共同维护</h3>
                <p>馆主可以邀请亲属成为协作者，一起补充与校对资料。馆主、协作者、亲友各有各的权限，谁改了什么都有记录。</p>
            </article>
            <article class="card">
                <h3>庄重的祭奠</h3>
                <p>献花、点烛、敬香、鞠躬，附一句话或匿名，都是可以的。这里没有积分、没有排名，只保留一份安静的仪式。</p>
            </article>
        </div>

        <div class="notice-card" style="margin-top:2rem;">
            <p><strong>公开之前，先核验身份。</strong>新馆一律从私密开始；提交死亡证明或亲属关系材料、经平台人工核验后，才允许公开、被搜索引擎收录。未核验的纪念馆不会出现在列表里，也不能被随意传播。我们用这道门槛，避免“活人被祭拜”和恶意建馆。</p>
            <p class="muted" style="margin-bottom:0;"><a class="text-link" href="<?= e(url('/about#verification')) ?>">了解核验流程与材料保护</a></p>
        </div>
    </div>
</section>

<section class="section section--tint">
    <div class="shell">
        <div class="section-heading section-heading--row">
            <div>
                <p class="eyebrow">家族记忆 · 数字文化传承</p>
                <h2>不止于单座纪念馆，更是一部家族数字志</h2>
                <p class="muted" style="max-width:44em;">以家族空间为容器，把散落在不同亲人手里的老照片、口述录音、家谱脉络与人生大事收拢到一起。</p>
            </div>
            <?php if (auth_user() !== null): ?>
                <a class="button button--ghost" href="<?= e(url('/families')) ?>">进入家族空间</a>
            <?php else: ?>
                <a class="button button--ghost" href="<?= e(url('/register')) ?>">注册并创建家族</a>
            <?php endif; ?>
        </div>
        <div class="grid grid--4">
            <article class="card">
                <h3>家族空间与谱系</h3>
                <p>建立家族人物档案（可无平台账号），维护支系与亲属关系；关系变更须经审核，支持重复人物合并与按需谱系图。</p>
            </article>
            <article class="card">
                <h3>数字档案馆</h3>
                <p>归档照片、视频、音频与文献，支持标签、版本留痕、照片人物区域标注、授权下载导出与删除审批。</p>
            </article>
            <article class="card">
                <h3>AI 家族记忆工坊</h3>
                <p>辅助完成文档 OCR、口述历史转写、事实候选提取与传记/家族史草稿；所有 AI 产出均为草稿，必须人工审核后方可入库。</p>
            </article>
            <article class="card">
                <h3>时间轴与数字展馆</h3>
                <p>沿时间轴记录家族迁徙与纪念日，并按专题策划数字展馆；展品发布前逐项复核权限，守护在世亲友隐私。</p>
            </article>
        </div>
    </div>
</section>

<?php $summaryData = array_filter($summary ?? [], static fn ($value): bool => (int) $value > 0); ?>
<?php if ($summaryData !== []): ?>
<section class="section section--tight" style="border-top:1px solid var(--line);">
    <div class="shell">
        <div class="grid grid--3">
            <?php if (!empty($summaryData['memorials'])): ?>
                <div class="card card--num">
                    <div class="card__num"><?= (int) $summaryData['memorials'] ?></div>
                    <p class="muted small">已创建的纪念馆</p>
                </div>
            <?php endif; ?>
            <?php if (isset($summaryData['tributes'])): ?>
                <div class="card card--num">
                    <div class="card__num"><?= (int) $summaryData['tributes'] ?></div>
                    <p class="muted small">亲友留下的心意</p>
                </div>
            <?php endif; ?>
            <?php if (isset($summaryData['messages'])): ?>
                <div class="card card--num">
                    <div class="card__num"><?= (int) $summaryData['messages'] ?></div>
                    <p class="muted small">写给亲人的留言</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if (($memorials ?? []) !== []): ?>
<section class="section section--tint">
    <div class="shell">
        <div class="section-heading section-heading--row">
            <div>
                <p class="eyebrow">近期公开的纪念馆</p>
                <h2>被好好记住的人</h2>
            </div>
            <a class="text-link" href="<?= e(url('/memorials')) ?>">浏览全部</a>
        </div>
        <div class="grid grid--4 memorial-rail">
            <?php foreach ($memorials as $memorial): ?>
                <?php App\Core\View::partial('partials/memorial-card', ['memorial' => $memorial]); ?>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="section">
    <div class="shell split">
        <div>
            <p class="eyebrow">长期纪念服务</p>
            <h2>把整理与保存，交给认真的人</h2>
            <p class="muted">
                老照片修复、纪念视频制作、生平文字整理与家族数字档案。
                每一项都明码标价、按交付内容计费——我们不卖虚拟祭品，也不做任何消费排名。
            </p>
            <a class="button button--ghost" href="<?= e(url('/services')) ?>">了解这些服务</a>
        </div>
        <div class="notice-card">
            <h3>关于隐私与合规</h3>
            <p>私密纪念馆仅受邀成员可见，成员照片与附件同样经过服务端鉴权，别人拿不到链接也无济于事。</p>
            <p>要不要被搜索引擎收录，由馆主自己决定；未勾选允许的不会向搜索引擎开放，也不会出现在公开推荐中。</p>
            <p>如发现纪念馆信息不实、被祭奠者仍在世或内容侵犯权益，每个纪念馆页面都有举报入口，平台会认真核查。</p>
            <p style="margin-top:0.9rem;"><a class="text-link" href="<?= e(url('/privacy')) ?>">阅读完整的隐私说明</a></p>
        </div>
    </div>
</section>
