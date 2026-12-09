<?php
/** @var array<string,mixed> $family */
/** @var string $question */
/** @var array<string,mixed>|null $result */
/** @var string|null $error */
$familyId = (int) $family['id'];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row" style="flex-wrap:wrap;gap:0.75rem;">
        <div>
            <p class="eyebrow">AI 家族记忆问答（严格溯源 RAG）</p>
            <h1><?= e((string) $family['name']) ?> · 问家族史</h1>
            <p class="small muted" style="margin:0;">仅基于当前家族已审核通过的人物、大事记、数字档案、口述史与传家宝作答，每条回答均附可核查出处，绝不虚构未证实细节。</p>
        </div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId . '/search')) ?>">统一关键词检索</a>
            <a class="button button--small button--ghost" href="<?= e(url('/families/' . $familyId)) ?>">返回家族空间</a>
        </div>
    </div>

    <?php if (!empty($error)): ?>
        <div class="form-error" role="alert" style="margin-bottom:1rem;"><p><?= e($error) ?></p></div>
    <?php endif; ?>

    <form class="card form" method="post" action="<?= e(url('/families/' . $familyId . '/qa')) ?>" style="margin-bottom:1.5rem;">
        <?= csrf_field() ?>
        <label class="field">
            <span>向家族已审核档案提问</span>
            <input type="text" name="question" value="<?= e($question) ?>" maxlength="500" placeholder="例如：祖父年轻时曾在哪里工作或生活？家里有什么传家物件？" required>
        </label>
        <div style="display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;">
            <button class="button" type="submit">溯源检索并回答</button>
            <span class="small muted">未通过审核的 AI 草稿不会被纳入检索范围</span>
        </div>
    </form>

    <?php if ($result !== null): ?>
        <section class="card" style="margin-bottom:1.25rem;">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:0.5rem;flex-wrap:wrap;">
                <h2 style="margin:0;">溯源答复</h2>
                <span class="chip"><?= $result['mode'] === 'llm_rag' ? 'AI 严格溯源归纳' : ($result['mode'] === 'local_rag' ? '本地证据直出' : '无匹配记录') ?></span>
            </div>
            <div class="prose" style="margin-top:0.85rem;white-space:pre-line;line-height:1.9;"><?= e((string) $result['answer']) ?></div>
        </section>

        <?php if (!empty($result['citations'])): ?>
            <section class="card">
                <h2>引用出处明细（<?= count($result['citations']) ?> 条已审核记录）</h2>
                <div style="display:flex;flex-direction:column;gap:0.75rem;margin-top:0.75rem;">
                    <?php foreach ($result['citations'] as $c): ?>
                        <article style="border-left:3px solid var(--accent);padding:0.4rem 0.9rem;background:var(--paper);">
                            <p class="small" style="margin:0 0 0.25rem;">
                                <strong>[来源<?= (int) $c['ref'] ?>]</strong>
                                <span class="chip"><?= e((string) $c['source_label']) ?></span>
                                <a class="text-link" href="<?= e(url((string) $c['url'])) ?>"><strong><?= e((string) $c['title']) ?></strong></a>
                                <?php if (!empty($c['date'])): ?><span class="muted"> · <?= e((string) $c['date']) ?></span><?php endif; ?>
                            </p>
                            <p class="small muted" style="margin:0;"><?= e((string) $c['excerpt']) ?></p>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
