<?php
/** @var array<string,mixed> $archive */
/** @var array<string,mixed> $family */
/** @var list<array<string,mixed>> $files */
/** @var list<array<string,mixed>> $tags */
/** @var list<array<string,mixed>> $persons */
/** @var list<array<string,mixed>> $allPersons */
/** @var list<array<string,mixed>> $versions */
/** @var bool $canEdit */
/** @var bool $canUpload */
/** @var bool $canDelete */
/** @var bool $canApprove */
/** @var bool $canExport */
/** @var array<int,list<array<string,mixed>>> $photoTags */
?>
<div class="shell" style="padding:2.5rem 0;">
    <p class="eyebrow"><a class="text-link" href="<?= e(url('/families/' . (int) $family['id'] . '/archives')) ?>">数字档案馆</a></p>
    <div class="section-heading section-heading--row">
        <div>
            <h1><?= e($archive['title']) ?></h1>
            <?php if ($canExport): ?><p><a class="text-link" href="<?= e(url('/archives/' . (int) $archive['id'] . '/export')) ?>">导出档案数据包（JSON）</a></p><?php endif; ?>
            <p class="muted small"><?= e(format_date($archive['event_date'] ?? null)) ?> · <?= e($archive['location'] ?? '') ?> · 可见范围：<?= e($archive['privacy']) ?></p>
        </div>
    </div>
    <?php if ($archive['description']): ?><div class="notice-card"><p><?= nl2br(e($archive['description'])) ?></p></div><?php endif; ?>
    <?php if ($archive['status'] === 'delete_requested'): ?><div class="banner">该档案有待审核的删除申请。</div><?php endif; ?>

    <section class="card" style="margin-top:1rem;" aria-label="档案来源与状态">
        <h2>档案来源与当前状态</h2>
        <table class="table">
            <tr><th>资料来源</th><td><?= e((string) ($archive['source_type'] ?? '')) ?></td></tr>
            <?php if (!empty($archive['source_description'])): ?><tr><th>来源说明</th><td><?= e((string) $archive['source_description']) ?></td></tr><?php endif; ?>
            <tr><th>当前状态</th><td><?= e((string) $archive['status']) ?> · 可见范围 <?= e((string) $archive['privacy']) ?></td></tr>
            <tr><th>归档人</th><td><?= e((string) ($archiveCreator ?? '')) ?></td></tr>
            <tr><th>文件与版本</th><td><?= count($files) ?> 个文件 · <?= count($versions) ?> 个保留版本</td></tr>
        </table>
    </section>

    <section class="card" style="margin-top:1rem;">
        <h2>关联纪念馆与历史事件</h2>
        <p class="small muted"><strong>关联纪念馆：</strong>
            <?php if (($linkedMemorials ?? []) === []): ?><span class="muted">暂无</span><?php else: ?>
                <?php foreach ($linkedMemorials as $m): ?><a class="chip" href="<?= e(url('/m/' . $m['slug'])) ?>"><?= e((string) $m['title']) ?></a><?php endforeach; ?>
            <?php endif; ?>
        </p>
        <p class="small muted"><strong>关联历史事件：</strong>
            <?php if (($linkedEvents ?? []) === []): ?><span class="muted">暂无</span><?php else: ?>
                <?php foreach ($linkedEvents as $ev): ?><span class="chip"><?= e((string) $ev['title']) ?> · <?= e((string) $ev['event_date']) ?></span><?php endforeach; ?>
            <?php endif; ?>
        </p>
        <?php if (($canEdit ?? false)): ?>
            <div class="grid grid--2">
                <?php if (($allMemorials ?? []) !== []): ?>
                    <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/memorial-links')) ?>" class="form">
                        <?= csrf_field() ?>
                        <label class="field">关联纪念馆
                            <select name="memorial_id"><?php foreach ($allMemorials as $m): ?><option value="<?= (int) $m['id'] ?>"><?= e((string) $m['title']) ?></option><?php endforeach; ?></select>
                        </label>
                        <button class="button button--small" type="submit">关联纪念馆</button>
                    </form>
                <?php endif; ?>
                <?php if (($allEvents ?? []) !== []): ?>
                    <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/event-links')) ?>" class="form">
                        <?= csrf_field() ?>
                        <label class="field">关联历史事件
                            <select name="event_id"><?php foreach ($allEvents as $ev): ?><option value="<?= (int) $ev['id'] ?>"><?= e((string) $ev['title']) ?>（<?= e((string) $ev['event_date']) ?>）</option><?php endforeach; ?></select>
                        </label>
                        <button class="button button--small" type="submit">关联事件</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if (($linkedMemorials ?? []) !== []): ?>
                <?php foreach ($linkedMemorials as $m): ?>
                    <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/memorial-links/remove')) ?>" style="display:inline;">
                        <?= csrf_field() ?><input type="hidden" name="memorial_id" value="<?= (int) $m['id'] ?>">
                        <button class="button button--small button--ghost" type="submit">解除 <?= e((string) $m['title']) ?></button>
                    </form>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if (($linkedEvents ?? []) !== []): ?>
                <?php foreach ($linkedEvents as $ev): ?>
                    <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/event-links/remove')) ?>" style="display:inline;">
                        <?= csrf_field() ?><input type="hidden" name="event_id" value="<?= (int) $ev['id'] ?>">
                        <button class="button button--small button--ghost" type="submit">解除 <?= e((string) $ev['title']) ?></button>
                    </form>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="card" style="margin-top:1rem;">
        <h2>AI 处理记录与人工整理结果</h2>
        <p class="small muted">以下记录来自档案关联的记忆事实；待确认/争议结果不会自动成为已确认事实。</p>
        <?php if (($aiRecords ?? []) === []): ?>
            <p class="muted small">暂无该档案的 AI 处理或人工整理记录（仅家族成员可见）。</p>
        <?php else: ?>
            <table class="table"><thead><tr><th>结果</th><th>来源位置</th><th>状态</th><th>任务</th></tr></thead><tbody>
            <?php foreach ($aiRecords as $record): ?>
                <tr>
                    <td><?= e((string) $record['fact_content']) ?></td>
                    <td class="small muted"><?= e((string) ($record['source_location'] ?? $record['source_excerpt'] ?? '')) ?></td>
                    <td class="small"><?= e((string) $record['verification_status']) ?> / <?= e((string) $record['review_status']) ?></td>
                    <td class="small"><?php if (!empty($record['workflow_id'])): ?><a class="text-link" href="<?= e(url('/families/' . (int) $family['id'] . '/ai')) ?>">#<?= (int) $record['workflow_id'] ?></a><?php else: ?>—<?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
    </section>

    <section class="section section--tight">
        <h2>档案文件</h2>
        <?php if ($files === []): ?><div class="empty"><p>尚未上传文件。</p></div><?php endif; ?>
        <table class="table">
            <?php foreach ($files as $file): ?>
                <tr>
                    <td><?= e($file['original_filename']) ?></td>
                    <td class="muted small"><?= e($file['mime_type']) ?> · <?= (int) ceil((int) $file['file_size'] / 1024) ?> KB</td>
                    <td class="muted small"><?= e($file['file_role']) ?></td>
                    <td><a class="text-link" href="<?= e(url('/archives/files/' . (int) $file['id'] . '/download')) ?>">下载</a></td>
                </tr>
                <tr><td colspan="4" class="muted small" style="word-break:break-all;">入库文件 SHA-256 <?= e($file['sha256']) ?></td></tr>
                <?php if (str_starts_with((string) $file['mime_type'], 'image/')): ?>
                    <tr><td colspan="4">
                        <?php if (($photoTags[(int) $file['id']] ?? []) !== []): ?>
                            <div class="chip">已标注 <?= count($photoTags[(int) $file['id']]) ?> 处</div>
                            <?php foreach ($photoTags[(int) $file['id']] as $tag): ?>
                                <span class="chip"><?= e($tag['person_name']) ?> · <?= e($tag['review_status']) ?></span>
                                <?php if ($canEdit && $tag['review_status'] === 'pending'): ?>
                                    <form method="post" action="<?= e(url('/archives/tags/' . (int) $tag['id'] . '/review')) ?>" style="display:inline;">
                                        <?= csrf_field() ?><input type="hidden" name="archive_id" value="<?= (int) $archive['id'] ?>">
                                        <button class="button button--small" name="status" value="confirmed" type="submit">确认</button>
                                        <button class="button button--small button--ghost" name="status" value="rejected" type="submit">驳回</button>
                                    </form>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <img class="photo-tag-preview" src="<?= e(url('/archives/files/' . (int) $file['id'] . '/download')) ?>" alt="标注预览" style="max-width:100%;max-height:260px;display:block;margin:0.5rem 0;">
                        <?php if ($canEdit): ?>
                            <form method="post" class="form photo-tag-form" data-photo-tag action="<?= e(url('/archives/' . (int) $archive['id'] . '/files/' . (int) $file['id'] . '/tags')) ?>">
                                <?= csrf_field() ?>
                                <label class="field">标注人物
                                    <select name="person_id"><?php foreach ($allPersons as $person): ?><option value="<?= (int) $person['id'] ?>"><?= e($person['name']) ?></option><?php endforeach; ?></select>
                                </label>
                                <input type="hidden" name="x" value="10"><input type="hidden" name="y" value="10">
                                <input type="hidden" name="width" value="20"><input type="hidden" name="height" value="20">
                                <button class="button button--small button--ghost" type="submit">添加区域标注（默认左上 20% 区域）</button>
                            </form>
                        <?php endif; ?>
                    </td></tr>
                <?php endif; ?>
            <?php endforeach; ?>
        </table>
        <?php if ($canUpload): ?>
            <form method="post" enctype="multipart/form-data" action="<?= e(url('/archives/' . (int) $archive['id'] . '/files')) ?>" class="form" style="margin-top:1rem;">
                <?= csrf_field() ?>
                <div class="field"><label for="file">上传原始文件（不会覆盖已有文件）</label><input id="file" name="file" type="file" required></div>
                <button class="button button--small" type="submit">上传并归档</button>
            </form>
            <div class="batch-panel" data-batch-panel hidden>
                <h3>批量归档</h3>
                <p class="muted small">一次选择多个文件，按选择顺序逐个上传；失败的文件可单独重试。</p>
                <form method="post" enctype="multipart/form-data" action="<?= e(url('/archives/' . (int) $archive['id'] . '/files')) ?>" class="batch-form" data-batch-upload data-batch-results="#archive-batch-results">
                    <?= csrf_field() ?>
                    <label class="field batch-form__file">
                        <span>选择多个文件</span>
                        <input type="file" name="file[]" multiple required>
                    </label>
                    <div><button class="button button--small" type="submit">按顺序归档</button></div>
                </form>
                <p class="batch-summary" data-batch-summary role="status" aria-live="polite"></p>
                <ul class="batch-results" id="archive-batch-results" aria-live="polite"></ul>
                <p class="muted small">上传完成后刷新页面即可看到新文件；上方的单个上传表单始终可用。</p>
            </div>
            <div class="card" style="margin-top:1rem;" data-cos-multipart-uploader data-target-id="<?= (int) $archive['id'] ?>" data-csrf="<?= e(\App\Core\Csrf::token()) ?>" hidden>
                <h3 style="margin-top:0;">COS Multipart 大文件归档（服务端安全校验）</h3>
                <p class="small muted">分片经服务端转发至 COS；完成后执行 HEAD、SHA-256 与文件安全检查，未通过不会登记为正式档案。</p>
                <div style="display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;margin-bottom:0.5rem;">
                    <input type="file" data-cos-file>
                    <button type="button" class="button button--small" data-cos-start>开始分片归档</button>
                    <button type="button" class="button button--small button--ghost" data-cos-abort hidden>取消上传</button>
                </div>
                <p class="small muted" data-cos-status style="margin:0 0 0.4rem;"></p>
                <div style="height:8px;background:var(--paper-deep);border-radius:4px;overflow:hidden;">
                    <div data-cos-fill style="height:100%;width:0%;background:var(--accent);"></div>
                </div>
            </div>
            <div class="card" style="margin-top:1rem;" data-chunk-uploader data-target-type="archive_file" data-target-id="<?= (int) $archive['id'] ?>" data-csrf="<?= e(\App\Core\Csrf::token()) ?>" hidden>
                <h3 style="margin-top:0;">大文件分片断点续传（最高 200 MB）</h3>
                <p class="small muted">适合归档大型高清家族影像视频或扫描PDF，断网或刷新后选择同一文件可从断点续传。</p>
                <div style="display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;margin-bottom:0.5rem;">
                    <input type="file" data-chunk-file>
                    <button type="button" class="button button--small" data-chunk-start>开始分片归档</button>
                    <button type="button" class="button button--small button--ghost" data-chunk-pause hidden>暂停</button>
                </div>
                <p class="small muted" data-chunk-status style="margin:0 0 0.4rem;"></p>
                <div style="height:8px;background:var(--paper-deep);border-radius:4px;overflow:hidden;">
                    <div data-chunk-fill style="height:100%;width:0%;background:var(--accent);"></div>
                </div>
            </div>
            <script src="<?= e(url('assets/js/chunk-upload.js')) ?>" defer></script>
            <script src="<?= e(url('assets/js/cos-multipart-upload.js')) ?>" defer></script>
        <?php endif; ?>
    </section>

    <section class="section section--tight">
        <h2>关联人物与标签</h2>
        <p><?php foreach ($persons as $person): ?><a class="chip" href="<?= e(url('/families/' . (int) $archive['family_id'] . '/persons/' . (int) $person['id'])) ?>"><?= e($person['name']) ?></a><?php endforeach; ?>
        <?php foreach ($tags as $tag): ?><span class="chip"><?= e($tag['name']) ?></span><?php endforeach; ?>
        <?php if ($persons === [] && $tags === []): ?><span class="muted">暂无关联</span><?php endif; ?></p>
        <?php if ($canEdit): ?>
            <div class="grid grid--2">
                <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/tags')) ?>" class="form">
                    <?= csrf_field() ?>
                    <div class="field"><label for="tag">添加标签</label><input id="tag" name="name" maxlength="60" required></div>
                    <button class="button button--ghost button--small" type="submit">添加</button>
                </form>
                <?php if ($allPersons !== []): ?>
                    <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/persons')) ?>" class="form">
                        <?= csrf_field() ?>
                        <div class="field">
                            <label for="person">关联人物</label>
                            <select id="person" name="person_id">
                                <?php foreach ($allPersons as $person): ?><option value="<?= (int) $person['id'] ?>"><?= e($person['name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <button class="button button--ghost button--small" type="submit">关联</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($canEdit): ?>
        <section class="section section--tight">
            <h2>编辑与版本</h2>
            <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/edit')) ?>" class="form">
                <?= csrf_field() ?>
                <div class="field"><label for="title">标题</label><input id="title" name="title" value="<?= e($archive['title']) ?>" required></div>
                <div class="field"><label for="description">说明</label><textarea id="description" name="description" rows="4"><?= e($archive['description'] ?? '') ?></textarea></div>
                <div class="field">
                    <label for="archive_type">档案类型</label>
                    <select id="archive_type" name="archive_type">
                        <?php foreach (['photo' => '照片', 'document' => '文档', 'audio' => '录音', 'video' => '影像', 'letter' => '书信', 'certificate' => '证件', 'other' => '其他'] as $key => $label): ?>
                            <option value="<?= e($key) ?>" <?= $archive['archive_type'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field"><label for="event_date">事件日期</label><input id="event_date" name="event_date" type="date" value="<?= e($archive['event_date'] ?? '') ?>"></div>
                <div class="field"><label for="location">地点</label><input id="location" name="location" value="<?= e($archive['location'] ?? '') ?>"></div>
                <div class="field">
                    <label for="source_type">资料来源</label>
                    <select id="source_type" name="source_type">
                        <?php foreach (['user_input' => '家人录入', 'imported' => '导入资料', 'archive_ocr' => '档案 OCR', 'oral_history' => '口述历史', 'ai_extraction' => 'AI 提取'] as $key => $label): ?>
                            <option value="<?= e($key) ?>" <?= $archive['source_type'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field"><label for="source_description">来源说明</label><textarea id="source_description" name="source_description" rows="2"><?= e($archive['source_description'] ?? '') ?></textarea></div>
                <div class="field">
                    <label for="privacy">可见范围</label>
                    <select id="privacy" name="privacy">
                        <?php foreach (['private' => '仅家族管理者', 'family' => '家族成员', 'public' => '公开家族可见'] as $key => $label): ?>
                            <option value="<?= e($key) ?>" <?= $archive['privacy'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($canApprove): ?>
                    <div class="field">
                        <label for="status">档案状态</label>
                        <select id="status" name="status">
                            <?php foreach (['active' => '正常', 'archived' => '已归档'] as $key => $label): ?>
                                <option value="<?= e($key) ?>" <?= $archive['status'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <div class="field"><label for="change_note">本次修改说明</label><input id="change_note" name="change_note" maxlength="255"></div>
                <button class="button button--small" type="submit">保存为新版本</button>
            </form>
            <?php if ($versions !== []): ?>
                <table class="table" style="margin-top:1rem;">
                    <thead><tr><th>版本</th><th>标题</th><th>变更说明</th><th>时间</th><th></th></tr></thead>
                    <?php foreach ($versions as $version): ?>
                        <tr>
                            <td>v<?= (int) $version['version'] ?></td>
                            <td><?= e($version['title']) ?></td>
                            <td class="muted small"><?= e((string) ($version['change_note'] ?? '')) ?></td>
                            <td class="muted small"><?= e($version['created_at']) ?></td>
                            <td>
                                <?php if ($canEdit && $archive['status'] === 'active'): ?>
                                    <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/rollback')) ?>" onsubmit="return confirm('确认回滚到 v<?= (int) $version['version'] ?>？回滚会生成新版本记录。');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="version" value="<?= (int) $version['version'] ?>">
                                        <button class="button button--ghost button--small" type="submit">回滚至此</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="section section--tight" id="voice-notes">
        <h2>老照片 / 档案语音附注与口述录音（<?= count($voiceNotes ?? []) ?>）</h2>
        <p class="small muted">对着老照片录一段口述讲解，记录“照片里是谁、在哪一年拍的”，避免珍贵背景随岁月流失。</p>
        <?php if (($voiceNotes ?? []) !== []): ?>
            <?php foreach ($voiceNotes as $vn): ?>
                <article class="card" style="margin-bottom:0.8rem;">
                    <p class="eyebrow">
                        讲述人：<?= e((string) $vn['speaker_name']) ?> · <?= e(format_datetime((string) $vn['created_at'])) ?>
                        <?php if (!empty($vn['duration_sec'])): ?> · <?= (int) $vn['duration_sec'] ?> 秒<?php endif; ?>
                    </p>
                    <?php if (!empty($vn['audio_disk_path'])): ?>
                        <audio controls preload="none" src="<?= e(url('/archives/voice-notes/' . (int) $vn['id'] . '/play')) ?>" style="width:100%;max-width:28rem;margin:0.4rem 0;"></audio>
                    <?php endif; ?>
                    <?php if (!empty($vn['transcript'])): ?>
                        <p class="small" style="margin:0.4rem 0 0;"><?= nl2br(e((string) $vn['transcript'])) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($vn['workflow_id'])): ?>
                        <p class="small muted" style="margin:0.3rem 0 0;">
                            <a class="text-link" href="<?= e(url('/families/' . (int) $family['id'] . '/ai/workflows/' . (int) $vn['workflow_id'])) ?>">查看关联 AI 转写任务 #<?= (int) $vn['workflow_id'] ?></a>
                        </p>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($canEdit): ?>
            <div class="card" data-voice-recorder style="margin-top:0.8rem;">
                <h3 style="margin-top:0;">录制或上传新语音附注</h3>
                <div style="display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;margin-bottom:0.8rem;">
                    <button class="button button--small" type="button" data-rec-start>开始网页录音</button>
                    <button class="button button--small button--danger" type="button" data-rec-stop disabled>停止录音</button>
                    <span class="small muted" data-rec-status role="status" aria-live="polite">点击「开始网页录音」即可直录，或直接选择下方音频文件。</span>
                </div>
                <audio controls hidden data-rec-preview style="width:100%;max-width:28rem;margin-bottom:0.8rem;"></audio>
                <form class="form" method="post" enctype="multipart/form-data" action="<?= e(url('/archives/' . (int) $archive['id'] . '/voice-notes')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="duration_sec" value="">
                    <label class="field">
                        <span>讲述人称呼</span>
                        <input type="text" name="speaker_name" maxlength="80" value="<?= e((string) (auth_user()['display_name'] ?? '')) ?>" required>
                    </label>
                    <label class="field">
                        <span>音频文件（录音自动填入，也可手动选择 WebM/MP3/M4A/WAV）</span>
                        <input type="file" name="audio" accept="audio/*">
                    </label>
                    <label class="field">
                        <span>口述文字说明（选填，录音与文字至少填一项）</span>
                        <textarea name="transcript" rows="3" maxlength="4000" placeholder="例如：前排左二是二姑，摄于 1982 年老宅门口。"></textarea>
                    </label>
                    <label class="checkbox" style="margin-bottom:0.8rem;">
                        <input type="checkbox" name="trigger_transcribe" value="1">
                        <span>同步发起 AI 语音转写工作流（生成草稿，人工审核后生效）</span>
                    </label>
                    <button class="button button--small" type="submit">保存语音附注</button>
                </form>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($canEdit && in_array((string) $archive['status'], ['archived', 'delete_requested'], true)): ?>
        <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/restore')) ?>" class="form" onsubmit="return confirm('确认恢复为在用状态？');">
            <?= csrf_field() ?>
            <button class="button button--small" type="submit"><?= $archive['status'] === 'delete_requested' ? '撤回删除申请并恢复' : '恢复为在用状态' ?></button>
        </form>
    <?php endif; ?>
    <?php if ($canDelete && $archive['status'] === 'active'): ?>
        <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/delete-request')) ?>" class="form" onsubmit="return confirm('确认提交删除申请？');">
            <?= csrf_field() ?>
            <button class="button button--ghost button--small" type="submit">申请删除</button>
        </form>
    <?php endif; ?>
    <?php if ($canApprove && $archive['status'] === 'delete_requested'): ?>
        <form method="post" action="<?= e(url('/archives/' . (int) $archive['id'] . '/delete-decision')) ?>" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="family_id" value="<?= (int) $family['id'] ?>">
            <button class="button button--small" name="approve" value="1" type="submit">确认删除（软删除）</button>
            <button class="button button--ghost button--small" name="approve" value="0" type="submit">驳回申请</button>
        </form>
    <?php endif; ?>
</div>
<script src="<?= e(url('assets/js/photo-tags.js')) ?>" defer></script>
<script src="<?= e(url('assets/js/batch-upload.js')) ?>" defer></script>
<script src="<?= e(asset('js/voice-note.js')) ?>" defer></script>
