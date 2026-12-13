<?php
/** @var array<string,mixed> $family */
/** @var list<array<string,mixed>> $archives */
/** @var int $total */
/** @var int $page */
/** @var int $pages */
/** @var int $perPage */
/** @var string $search */
/** @var array<string,mixed> $filters */
/** @var list<string> $types */
/** @var bool $canUpload */
/** @var bool $canBulk */
/** @var bool $canApprove */

$familyId = (int) $family['id'];
$basePath = '/families/' . $familyId . '/archives';
$query = array_filter([
    'q' => (string) ($filters['q'] ?? ''),
    'type' => (string) ($filters['archive_type'] ?? ''),
    'privacy' => (string) ($filters['privacy'] ?? ''),
    'status' => (string) ($filters['status'] ?? ''),
    'tag' => (int) ($filters['tag'] ?? 0) > 0 ? (string) (int) $filters['tag'] : '',
    'per_page' => (int) $perPage !== 20 ? (string) (int) $perPage : '',
], static fn (string $v): bool => $v !== '');
$pageUrl = static function (int $p) use ($basePath, $query): string {
    $params = $query;
    if ($p > 1) {
        $params['page'] = (string) $p;
    }
    return url($basePath . ($params === [] ? '' : '?' . http_build_query($params)));
};
$typeLabels = ['photo' => '照片', 'document' => '文档', 'audio' => '音频', 'video' => '视频', 'letter' => '书信', 'certificate' => '证书', 'other' => '其他'];
$privacyLabels = ['private' => '私密', 'family' => '家族可见', 'public' => '公开'];
$statusLabels = ['active' => '在用', 'archived' => '已归档', 'delete_requested' => '待删除审核'];
?>
<div class="shell" style="padding:2.5rem 0;">
    <div class="section-heading section-heading--row">
        <div><p class="eyebrow">数字档案馆</p><h1><?= e($family['name']) ?> · 档案</h1></div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <a class="button button--ghost button--small" href="<?= e(url('/families/' . $familyId)) ?>">返回家族</a>
            <?php if ($canUpload): ?><a class="button button--small" href="<?= e(url($basePath . '/new')) ?>">新建档案</a><?php endif; ?>
        </div>
    </div>

    <form class="form" method="get" action="<?= e(url($basePath)) ?>" style="margin-bottom:1.5rem;display:flex;gap:0.75rem;flex-wrap:wrap;align-items:flex-end;">
        <div class="field" style="flex:1;min-width:12rem;">
            <label for="q">搜索档案</label>
            <input id="q" name="q" value="<?= e($search) ?>" placeholder="标题或描述关键词">
        </div>
        <div class="field">
            <label for="type">类型</label>
            <select id="type" name="type">
                <option value="">全部</option>
                <?php foreach ($types as $type): ?>
                    <option value="<?= e($type) ?>"<?= ($filters['archive_type'] ?? '') === $type ? ' selected' : '' ?>><?= e($typeLabels[$type] ?? $type) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="privacy">隐私</label>
            <select id="privacy" name="privacy">
                <option value="">全部</option>
                <?php foreach ($privacyLabels as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= ($filters['privacy'] ?? '') === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="status">状态</label>
            <select id="status" name="status">
                <option value="">全部</option>
                <?php foreach ($statusLabels as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= ($filters['status'] ?? '') === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="button button--ghost button--small" type="submit">筛选</button>
        <?php if ($query !== []): ?><a class="button button--ghost button--small" href="<?= e(url($basePath)) ?>">清除</a><?php endif; ?>
    </form>

    <p class="muted small">共 <?= (int) $total ?> 条档案<?= $pages > 1 ? '，第 ' . (int) $page . ' / ' . (int) $pages . ' 页' : '' ?></p>

    <?php if ($archives === []): ?><div class="empty"><p>没有符合条件的档案。档案由家族成员整理，私密资料仅对授权成员可见。</p></div><?php endif; ?>

    <?php if ($canBulk && $archives !== []): ?>
        <form method="post" action="<?= e(url($basePath . '/bulk')) ?>" style="margin-bottom:1rem;">
            <?= csrf_field() ?>
            <div style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:flex-end;margin-bottom:0.75rem;">
                <div class="field">
                    <label for="bulk-action">批量操作</label>
                    <select id="bulk-action" name="action">
                        <option value="archive">归档</option>
                        <option value="restore">恢复为在用</option>
                        <option value="tag">打标签</option>
                        <option value="request_delete">申请删除</option>
                    </select>
                </div>
                <div class="field">
                    <label for="bulk-tag">标签名（打标签时填写）</label>
                    <input id="bulk-tag" name="tag" placeholder="如：待考证">
                </div>
                <button class="button button--small" type="submit">应用到选中档案</button>
            </div>
            <div class="grid grid--3">
                <?php foreach ($archives as $archive): ?>
                    <label class="card" style="display:block;cursor:pointer;">
                        <span style="display:flex;align-items:center;gap:0.5rem;">
                            <input type="checkbox" name="ids[]" value="<?= (int) $archive['id'] ?>">
                            <strong><?= e($archive['title']) ?></strong>
                        </span>
                        <span class="muted small" style="display:block;margin-top:0.35rem;"><?= e(format_date($archive['event_date'] ?? null)) ?> · <?= e($typeLabels[$archive['archive_type']] ?? $archive['archive_type']) ?></span>
                        <span class="small" style="display:block;"><?= e(mb_substr((string) ($archive['description'] ?? ''), 0, 80)) ?></span>
                        <?php if ($archive['status'] !== 'active'): ?><span class="chip"><?= e($statusLabels[$archive['status']] ?? $archive['status']) ?></span><?php endif; ?>
                        <span class="chip"><?= e($privacyLabels[$archive['privacy']] ?? $archive['privacy']) ?></span>
                        <a class="small" href="<?= e(url('/archives/' . (int) $archive['id'])) ?>">查看详情</a>
                    </label>
                <?php endforeach; ?>
            </div>
        </form>
    <?php else: ?>
        <div class="grid grid--3">
            <?php foreach ($archives as $archive): ?>
                <a class="card" href="<?= e(url('/archives/' . (int) $archive['id'])) ?>" style="display:block;">
                    <h2 style="margin-top:0;"><?= e($archive['title']) ?></h2>
                    <p class="muted small"><?= e(format_date($archive['event_date'] ?? null)) ?> · <?= e($typeLabels[$archive['archive_type']] ?? $archive['archive_type']) ?></p>
                    <p class="small"><?= e(mb_substr((string) ($archive['description'] ?? ''), 0, 80)) ?></p>
                    <?php if ($archive['status'] !== 'active'): ?><span class="chip"><?= e($statusLabels[$archive['status']] ?? $archive['status']) ?></span><?php endif; ?>
                    <span class="chip"><?= e($privacyLabels[$archive['privacy']] ?? $archive['privacy']) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($pages > 1): ?>
        <nav class="pagination" style="display:flex;gap:0.5rem;flex-wrap:wrap;margin-top:1.5rem;">
            <?php if ($page > 1): ?><a class="button button--ghost button--small" href="<?= e($pageUrl($page - 1)) ?>">上一页</a><?php endif; ?>
            <?php
            $start = max(1, $page - 2);
            $end = min($pages, $page + 2);
            for ($p = $start; $p <= $end; $p++):
            ?>
                <?php if ($p === $page): ?>
                    <span class="button button--small" aria-current="page"><?= (int) $p ?></span>
                <?php else: ?>
                    <a class="button button--ghost button--small" href="<?= e($pageUrl($p)) ?>"><?= (int) $p ?></a>
                <?php endif; ?>
            <?php endfor; ?>
            <?php if ($page < $pages): ?><a class="button button--ghost button--small" href="<?= e($pageUrl($page + 1)) ?>">下一页</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</div>
