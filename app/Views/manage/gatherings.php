<?php
use App\Core\View;

$base = '/manage/memorials/' . (int) $memorial['id'];
?>
<div class="shell manage-shell">
    <?php View::partial('manage/_nav', ['memorial' => $memorial, 'active' => 'gatherings']); ?>
    <div class="manage-main">
        <header class="manage-head">
            <div>
                <p class="eyebrow">线上追思会</p>
                <h1>异地亲友同步追思与纪念录</h1>
                <p class="muted" style="margin:0;">创建限时追思会邀请链接，方便无法到场的亲友同步签到致哀，结束后一键汇聚为《追思会纪念录》。</p>
            </div>
        </header>

        <section class="manage-section">
            <h2>发起新的线上追思会</h2>
            <form class="form manage-form manage-form--grid" method="post" action="<?= e(url($base . '/gatherings')) ?>">
                <?= csrf_field() ?>
                <label class="field">
                    <span>追思会主题</span>
                    <input type="text" name="title" maxlength="180" value="<?= e((string) $memorial['full_name']) ?>追思会" required>
                </label>
                <label class="field">
                    <span>开始时间（选填）</span>
                    <input type="datetime-local" name="starts_at">
                </label>
                <label class="field">
                    <span>结束时间（选填）</span>
                    <input type="datetime-local" name="ends_at">
                </label>
                <label class="field">
                    <span>大屏照片轮播间隔（秒）</span>
                    <input type="number" name="slideshow_interval_sec" min="3" max="60" value="8">
                </label>
                <label class="checkbox field--wide">
                    <input type="checkbox" name="bgm_enabled" value="1">
                    <span>追思大屏显示舒缓轻音乐播放开关</span>
                </label>
                <label class="field field--wide">
                    <span>追思会说明（选填）</span>
                    <textarea name="description" rows="3" maxlength="2000" placeholder="例如：欢迎身在远方的亲友于今日上午十时一同献花留言。"></textarea>
                </label>
                <div class="field--wide">
                    <button class="button" type="submit">创建并生成签到链接</button>
                </div>
            </form>
        </section>

        <section class="manage-section">
            <h2>追思会记录（<?= count($gatherings) ?>）</h2>
            <?php if ($gatherings === []): ?>
                <p class="muted">尚未发起过线上追思会。</p>
            <?php else: ?>
                <table class="manage-table">
                    <thead><tr><th>主题</th><th>签到数</th><th>状态</th><th>操作</th></tr></thead>
                    <tbody>
                    <?php foreach ($gatherings as $g): ?>
                        <tr>
                            <td><?= e((string) $g['title']) ?></td>
                            <td><?= (int) $g['entry_count'] ?> 人</td>
                            <td><span class="manage-pill"><?= $g['status'] === 'active' ? '进行中' : '已归档' ?></span></td>
                            <td>
                                <?php if ($g['status'] === 'active'): ?>
                                    <form method="post" action="<?= e(url($base . '/gatherings/' . (int) $g['id'] . '/archive')) ?>" data-confirm="确认结束追思会并生成《追思会纪念录》文章？">
                                        <?= csrf_field() ?>
                                        <button class="button button--small" type="submit">结束并生成纪念录</button>
                                    </form>
                                <?php elseif (!empty($g['archived_article_id'])): ?>
                                    <a class="text-link" href="<?= e(url('/m/' . $memorial['slug'] . '/articles/' . (int) $g['archived_article_id'])) ?>">查看纪念录</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    </div>
</div>
