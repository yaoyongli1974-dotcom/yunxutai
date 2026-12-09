<?php
use App\Core\View;

$base = '/manage/memorials/' . (int) $memorial['id'];
?>
<div class="shell manage-shell">
    <?php View::partial('manage/_nav', ['memorial' => $memorial, 'active' => 'submissions']); ?>

    <div class="manage-main">
        <header class="manage-head">
            <div>
                <p class="eyebrow">亲友记忆征集</p>
                <h1>免注册征集老照片与回忆</h1>
                <p class="muted" style="margin:0;">把征集链接发给长辈或老友，对方无需注册即可投稿；所有投稿先经人工审核再入馆。</p>
            </div>
        </header>

        <?php if (!empty($canManage)): ?>
            <section class="manage-section">
                <h2>生成新的征集链接</h2>
                <form class="form manage-form manage-form--grid" method="post" action="<?= e(url($base . '/submissions/links')) ?>">
                    <?= csrf_field() ?>
                    <label class="field">
                        <span>征集主题</span>
                        <input type="text" name="title" maxlength="160" value="向亲友征集关于<?= e((string) $memorial['full_name']) ?>的回忆">
                    </label>
                    <label class="field">
                        <span>有效天数（1–30 天）</span>
                        <input type="number" name="expires_days" min="1" max="30" value="14">
                    </label>
                    <label class="field">
                        <span>最大投稿次数（1–100）</span>
                        <input type="number" name="max_submissions" min="1" max="100" value="30">
                    </label>
                    <label class="checkbox" style="align-self:end;margin-bottom:0.5rem;">
                        <input type="checkbox" name="allow_photo" value="1" checked>
                        <span>允许附带上传一张老照片</span>
                    </label>
                    <label class="checkbox" style="align-self:end;margin-bottom:0.5rem;">
                        <input type="checkbox" name="allow_voice" value="1" checked>
                        <span>允许直接录音或上传语音回忆</span>
                    </label>
                    <label class="field field--wide">
                        <span>采访问题卡片（每行一题，留空使用系统默认温情问题卡）</span>
                        <textarea name="interview_questions" rows="3" maxlength="1500" placeholder="每行输入一个引导问题，亲友打开链接即可点选回答"></textarea>
                    </label>
                    <label class="field field--wide">
                        <span>给亲友的征集说明（选填）</span>
                        <textarea name="prompt" rows="3" maxlength="500" placeholder="例如：欢迎上传爷爷年轻时的合影，或写下您记得的一件小事。"></textarea>
                    </label>
                    <div class="field--wide">
                        <button class="button" type="submit">生成征集链接</button>
                    </div>
                </form>
            </section>

            <?php if ($links !== []): ?>
                <section class="manage-section">
                    <h2>已创建的征集链接</h2>
                    <table class="manage-table">
                        <thead>
                        <tr><th>主题</th><th>进度</th><th>有效期</th><th>状态</th><th>操作</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($links as $l): ?>
                            <tr>
                                <td><?= e((string) $l['title']) ?></td>
                                <td><?= (int) $l['submission_count'] ?> / <?= (int) $l['max_submissions'] ?></td>
                                <td><?= e(format_datetime((string) $l['expires_at'])) ?></td>
                                <td><span class="manage-pill"><?= $l['status'] === 'active' ? '有效' : '已撤销' ?></span></td>
                                <td>
                                    <?php if ($l['status'] === 'active'): ?>
                                        <form method="post" action="<?= e(url($base . '/submissions/links/' . (int) $l['id'] . '/revoke')) ?>" data-confirm="撤销后该链接立即失效，确认撤销？">
                                            <?= csrf_field() ?>
                                            <button class="button button--small button--danger" type="submit">撤销</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="muted small">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </section>
            <?php endif; ?>
        <?php endif; ?>

        <section class="manage-section">
            <h2>亲友投稿列表（<?= count($submissions) ?>）</h2>
            <?php if ($submissions === []): ?>
                <p class="muted">暂时还没有亲友投稿。生成征集链接后发给家人即可开始收集。</p>
            <?php else: ?>
                <?php foreach ($submissions as $sub): ?>
                    <article class="card" style="margin-bottom:1rem;">
                        <p class="eyebrow">
                            <?= e((string) $sub['contributor_name']) ?>
                            <?php if (!empty($sub['relation'])): ?> · <?= e((string) $sub['relation']) ?><?php endif; ?>
                            · <?= e(format_datetime((string) $sub['created_at'])) ?>
                            · <strong><?= match ((string) $sub['status']) { 'pending' => '待审核', 'approved' => '已入馆', default => '已驳回' } ?></strong>
                        </p>
                        <?php if (!empty($sub['title'])): ?>
                            <h3 style="margin-top:0;"><?= e((string) $sub['title']) ?></h3>
                        <?php endif; ?>
                        <?php if (!empty($sub['question_prompt'])): ?>
                            <p class="small muted">回答问题：<?= e((string) $sub['question_prompt']) ?></p>
                        <?php endif; ?>
                        <?php if (!empty($sub['content'])): ?>
                            <p><?= nl2br(e((string) $sub['content'])) ?></p>
                        <?php endif; ?>
                        <?php if (!empty($sub['audio_disk_path'])): ?>
                            <div style="margin:0.5rem 0;">
                                <p class="small muted" style="margin:0 0 0.25rem;">语音回忆：<?= e((string) ($sub['audio_original_name'] ?? '语音')) ?><?php if (!empty($sub['audio_duration_sec'])): ?>（<?= (int) $sub['audio_duration_sec'] ?> 秒）<?php endif; ?></p>
                                <audio controls preload="none" src="<?= e(url($base . '/submissions/' . (int) $sub['id'] . '/audio')) ?>" style="width:100%;max-width:26rem;"></audio>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($sub['media_original_name'])): ?>
                            <p class="small muted">附带照片：<?= e((string) $sub['media_original_name']) ?>（<?= (int) round(((int) ($sub['media_size_bytes'] ?? 0)) / 1024) ?> KB）</p>
                        <?php endif; ?>

                        <?php if ($sub['status'] === 'pending'): ?>
                            <form class="form" method="post" action="<?= e(url($base . '/submissions/' . (int) $sub['id'] . '/review')) ?>" style="margin-top:0.8rem;display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;">
                                <?= csrf_field() ?>
                                <select name="publish_as" aria-label="文字入库方式">
                                    <option value="article">文字收录为纪念文章</option>
                                    <option value="message">文字收录为公开留言</option>
                                </select>
                                <input type="text" name="review_note" placeholder="审核备注（选填）" maxlength="255" style="max-width:14rem;">
                                <button class="button button--small" type="submit" name="decision" value="approve">通过并入馆</button>
                                <button class="button button--small button--danger" type="submit" name="decision" value="reject">驳回</button>
                            </form>
                        <?php elseif (!empty($sub['review_note'])): ?>
                            <p class="small muted">审核备注：<?= e((string) $sub['review_note']) ?></p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
    </div>
</div>
