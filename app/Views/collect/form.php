<section class="auth-shell">
    <div class="auth-card" style="max-width:38rem;">
        <p class="eyebrow">亲友记忆征集</p>
        <?php if ($link === null): ?>
            <h1>征集链接已失效</h1>
            <p class="auth-card__lead">该链接无效、已过期、已被馆主撤销或已达到征集次数上限。如需补充回忆，请联系馆主获取新链接。</p>
            <p><a class="button button--ghost" href="<?= e(url('/')) ?>">返回首页</a></p>
        <?php else: ?>
            <h1><?= e((string) $link['title']) ?></h1>
            <p class="auth-card__lead">
                纪念对象：<strong><?= e((string) $link['deceased_name']) ?></strong>（<?= e((string) $link['memorial_title']) ?>）。
                无需注册账号；提交的文字与老照片将交由馆主审核后收录。
            </p>
            <?php if (!empty($link['prompt'])): ?>
                <div class="notice-card" style="margin-bottom:1.2rem;">
                    <p style="margin:0;"><?= nl2br(e((string) $link['prompt'])) ?></p>
                </div>
            <?php endif; ?>

            <?php if (!empty($errors['form'])): ?>
                <div class="form-error" role="alert" style="margin-bottom:1.2rem;"><p><?= e($errors['form']) ?></p></div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('/collect/' . (string) $token)) ?>" enctype="multipart/form-data" class="form" data-collect-form>
                <?= csrf_field() ?>
                <input type="hidden" name="question_prompt" value="<?= e((string) ($old['question_prompt'] ?? '')) ?>">
                <label class="field">
                    <span>你的称呼</span>
                    <input type="text" name="contributor_name" value="<?= e((string) ($old['contributor_name'] ?? '')) ?>" maxlength="80" required>
                </label>
                <label class="field">
                    <span>你与逝者的关系（选填）</span>
                    <input type="text" name="relation" value="<?= e((string) ($old['relation'] ?? '')) ?>" maxlength="80" placeholder="例如：外甥、老同事、中学同学">
                </label>
                <?php if (!empty($questions)): ?>
                    <div class="field">
                        <span>采访问题卡片（选填，点选一个最想回答的问题）</span>
                        <div style="display:flex;gap:0.45rem;flex-wrap:wrap;">
                            <?php foreach ($questions as $q): ?>
                                <button type="button" class="chip" style="cursor:pointer;border:1px solid var(--line);" data-question-card="<?= e((string) $q) ?>"><?= e((string) $q) ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <label class="field">
                    <span>回忆标题（选填）</span>
                    <input type="text" name="title" value="<?= e((string) ($old['title'] ?? '')) ?>" maxlength="180" placeholder="例如：1985 年夏天的合影">
                </label>
                <label class="field">
                    <span>想留下的回忆（文字、语音与照片至少填一项）</span>
                    <textarea name="content" rows="6" maxlength="5000" placeholder="可以写一段往事、一件小事，或照片背后的时间与人物……"><?= e((string) ($old['content'] ?? '')) ?></textarea>
                </label>
                <?php if (!isset($link['allow_voice']) || !empty($link['allow_voice'])): ?>
                    <div class="card" style="padding:0.9rem;" data-collect-voice>
                        <p class="small" style="margin:0 0 0.5rem;"><strong>口述语音回忆（选填，免打字直接讲故事）</strong></p>
                        <input type="hidden" name="audio_duration_sec" value="0">
                        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;margin-bottom:0.5rem;">
                            <button type="button" class="button button--small" data-voice-start>开始录音</button>
                            <button type="button" class="button button--small button--danger" data-voice-stop hidden>结束录音</button>
                            <button type="button" class="button button--small button--ghost" data-voice-clear hidden>清除重录</button>
                        </div>
                        <p class="small muted" data-voice-status style="margin:0 0 0.5rem;">点击“开始录音”，或直接上传一段本地录音文件（15 MB 以内）。</p>
                        <audio controls data-voice-preview hidden style="width:100%;margin-bottom:0.5rem;"></audio>
                        <input type="file" name="audio" accept="audio/webm,audio/ogg,audio/mpeg,audio/mp4,audio/wav,.mp3,.m4a,.ogg,.wav,.webm">
                    </div>
                <?php endif; ?>
                <?php if (!empty($link['allow_photo'])): ?>
                    <label class="field">
                        <span>附上一张老照片（选填，支持 JPG / PNG / WebP / GIF）</span>
                        <input type="file" name="photo" accept="image/jpeg,image/png,image/webp,image/gif">
                    </label>
                <?php endif; ?>
                <label class="field">
                    <span>验证：<?= (int) $captcha['a'] ?> + <?= (int) $captcha['b'] ?> = ?</span>
                    <input type="text" name="captcha" inputmode="numeric" autocomplete="off" required aria-label="验证码">
                    <?php if (!empty($errors['captcha'])): ?><small class="field__error"><?= e($errors['captcha']) ?></small><?php endif; ?>
                </label>
                <button class="button button--wide" type="submit">提交回忆</button>
                <p class="field__hint" style="text-align:center;margin:0;">提交即确认你有权提供上述文字、语音或照片，并同意由馆主审核后展示于本纪念馆。</p>
            </form>
            <script src="<?= e(asset('js/collect-voice.js')) ?>" defer></script>
        <?php endif; ?>
    </div>
</section>
