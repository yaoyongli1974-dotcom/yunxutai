<?php
/**
 * 管理后台 · 存储池。
 *
 * @var list<array<string,mixed>> $backends
 * @var array<string,mixed>|null $edit
 * @var array<string,array{label:string,verified:bool,note:string,code_supported:bool,unit_tested:bool,integration_tested:bool,real_provider_verified:bool,production_approved:bool}> $providers
 * @var bool $legacyReady
 * @var bool $poolActive
 * @var array<string,mixed> $migrationSummary
 * @var list<array<string,mixed>> $migrationTasks
 */

use App\Core\Csrf;

$e = static fn (mixed $v): string => e((string) $v);
$bytes = static function (?int $n): string {
    if ($n === null) {
        return '不限';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $v = (float) $n;
    while ($v >= 1024 && $i < count($units) - 1) {
        $v /= 1024;
        $i++;
    }
    return round($v, 2) . ' ' . $units[$i];
};
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'storage-backends']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">系统设置</p>
                    <h1>存储池</h1>
                    <p class="muted small">
                        可加入任意数量的 S3 兼容对象存储（腾讯云 COS、阿里云 OSS、AWS S3、Cloudflare R2、MinIO 等）。
                        按优先级从 1 开始依次写满，再自动切换到下一个；draining（排空中）会停止接收新文件、需手动执行迁移，disabled（停用）的后端不再接收新文件但仍可读取和删除。
                    </p>
                </div>
                <span class="badge">
                    <?= $poolActive ? '存储池已启用' : ($legacyReady ? '当前使用单存储配置' : '当前使用本地存储') ?>
                </span>
            </div>

            <?php if ($backends === []): ?>
                <div class="admin-alert">存储池为空。新增第一个后端后，新上传文件将开始写入存储池。</div>
            <?php else: ?>
                <div class="admin-panel">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>优先级</th>
                                <th>名称</th>
                                <th>厂商</th>
                                <th>Endpoint / Bucket</th>
                                <th>已用 / 容量</th>
                                <th>状态</th>
                                <th>健康</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($backends as $b): ?>
                            <tr>
                                <td><?= (int) $b['priority'] ?></td>
                                <td>
                                    <strong><?= $e($b['name']) ?></strong><br>
                                    <span class="muted small">前缀 <?= $e($b['object_prefix']) ?> · <?= $e($b['addressing_style']) ?></span>
                                </td>
                                <td><?= $e(strtoupper((string) $b['provider'])) ?></td>
                                <td class="small">
                                    <?= $e($b['endpoint']) ?><br><?= $e($b['bucket']) ?><?= $b['region'] !== '' ? ' · ' . $e($b['region']) : '' ?>
                                </td>
                                <td class="small"><?= $bytes((int) $b['used_bytes']) ?> / <?= $bytes($b['capacity_bytes'] !== null ? (int) $b['capacity_bytes'] : null) ?></td>
                                <td>
                                    <?php
                                    $statusLabel = ['active' => '启用', 'draining' => '排空中（停止写入，需手动迁移）', 'disabled' => '停用'][$b['status']] ?? (string) $b['status'];
                                    ?>
                                    <?= $e($statusLabel) ?>
                                    <?php if (array_key_exists('credentials_ok', $b) && !$b['credentials_ok']): ?>
                                        <br><span class="muted small">凭据解密失败</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small">
                                    <?= $e($b['last_health_status']) ?>
                                    <?php if (!empty($b['last_error'])): ?><br><span class="muted"><?= $e(mb_substr((string) $b['last_error'], 0, 60)) ?></span><?php endif; ?>
                                </td>
                                <td class="small">
                                    <a href="<?= e(url('/admin/storage-backends?edit=' . (int) $b['id'])) ?>">编辑</a>
                                    <form method="post" action="<?= e(url('/admin/storage-backends/test/' . (int) $b['id'])) ?>" style="display:inline">
                                        <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                                        <button type="submit" class="link-button">测试</button>
                                    </form>
                                    <form method="post" action="<?= e(url('/admin/storage-backends/status/' . (int) $b['id'])) ?>" style="display:inline">
                                        <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                                        <input type="hidden" name="status" value="<?= $b['status'] === 'disabled' ? 'active' : 'disabled' ?>">
                                        <button type="submit" class="link-button"><?= $b['status'] === 'disabled' ? '启用' : '停用' ?></button>
                                    </form>
                                    <form method="post" action="<?= e(url('/admin/storage-backends/delete/' . (int) $b['id'])) ?>" style="display:inline" onsubmit="return confirm('确认移除该存储？仍有文件引用时会被拒绝。')">
                                        <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                                        <button type="submit" class="link-button">移除</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if (($migrationSummary['total'] ?? 0) > 0): ?>
                <div class="admin-panel">
                    <h2>迁移任务</h2>
                    <p class="muted small">
                        任务状态来自 storage_object_migrations；只有目标内容校验通过且数据库归属提交成功才允许清理源对象。
                        已提交归属的任务不能被终止，只能继续清理或人工核验。
                    </p>
                    <p class="small">
                        <?php foreach (($migrationSummary['labels'] ?? []) as $key => $label): ?>
                            <?php if ((int) (($migrationSummary['by_status'][$key] ?? 0)) > 0): ?>
                                <span class="badge"><?= $e($label) ?>：<?= (int) $migrationSummary['by_status'][$key] ?></span>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php if ((int) ($migrationSummary['source_cleanup_pending'] ?? 0) > 0): ?>
                            <span class="badge">待清理：<?= (int) $migrationSummary['source_cleanup_pending'] ?></span>
                        <?php endif; ?>
                    </p>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>任务</th>
                                <th>资源</th>
                                <th>状态</th>
                                <th>错误 / 说明</th>
                                <th>尝试</th>
                                <th>更新时间</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($migrationTasks as $task): ?>
                            <?php
                            $taskStatus = (string) $task['status'];
                            $canCancel = in_array($taskStatus, ['pending', 'source_verified', 'target_uploaded', 'target_verified', 'retryable_failed'], true);
                            $canRetry = $taskStatus === 'retryable_failed';
                            $canResolve = $taskStatus === 'manual_review_required';
                            ?>
                            <tr>
                                <td>#<?= (int) $task['id'] ?><br><span class="muted small"><?= $e($task['task_key']) ?></span></td>
                                <td class="small"><?= $e($task['resource_type']) ?> #<?= (int) $task['resource_id'] ?><br><?= $e($task['component']) ?></td>
                                <td><?= $e($migrationSummary['labels'][$taskStatus] ?? $taskStatus) ?></td>
                                <td class="small">
                                    <?= $e($task['error_code'] ?? '') ?>
                                    <?php if (!empty($task['detail'])): ?><br><span class="muted"><?= $e(mb_substr((string) $task['detail'], 0, 100)) ?></span><?php endif; ?>
                                </td>
                                <td class="small"><?= (int) $task['attempts'] ?> / 清理 <?= (int) $task['cleanup_attempts'] ?></td>
                                <td class="small"><?= $e($task['updated_at']) ?></td>
                                <td class="small">
                                    <?php if ($canRetry): ?>
                                        <form method="post" action="<?= e(url('/admin/storage-backends/migrations/retry')) ?>" style="display:inline">
                                            <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                                            <input type="hidden" name="task_id" value="<?= (int) $task['id'] ?>">
                                            <button type="submit" class="link-button">重试</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($canResolve): ?>
                                        <form method="post" action="<?= e(url('/admin/storage-backends/migrations/resolve')) ?>" style="display:inline" onsubmit="return confirm('确认已人工核验源/目标对象与数据库归属，重新排队？')">
                                            <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                                            <input type="hidden" name="task_id" value="<?= (int) $task['id'] ?>">
                                            <input type="hidden" name="resolution" value="requeue">
                                            <button type="submit" class="link-button">重新排队</button>
                                        </form>
                                        <form method="post" action="<?= e(url('/admin/storage-backends/migrations/resolve')) ?>" style="display:inline" onsubmit="return confirm('确认跳过该任务？仅当资源仍在源后端时允许；源对象会保留，数据库归属不变。')">
                                            <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                                            <input type="hidden" name="task_id" value="<?= (int) $task['id'] ?>">
                                            <input type="hidden" name="resolution" value="skip">
                                            <button type="submit" class="link-button">标记跳过</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($canCancel): ?>
                                        <form method="post" action="<?= e(url('/admin/storage-backends/migrations/cancel')) ?>" style="display:inline" onsubmit="return confirm('确认安全终止该任务？源对象会保留，数据库归属不会改变。')">
                                            <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                                            <input type="hidden" name="task_id" value="<?= (int) $task['id'] ?>">
                                            <button type="submit" class="link-button">终止</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="muted small">查看全部/执行迁移请使用 CLI：<code>php bin/storage-migrate-backends.php --status</code></p>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('/admin/storage-backends')) ?>" class="admin-panel" novalidate>
                <input type="hidden" name="_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="id" value="<?= $edit !== null ? (int) $edit['id'] : 0 ?>">
                <h2><?= $edit !== null ? '编辑存储' : '新增存储' ?><?= $edit !== null ? ' · ' . $e($edit['name']) : '' ?></h2>

                <div class="field">
                    <label class="field__label" for="name">名称</label>
                    <input class="field__input" id="name" name="name" required maxlength="80" value="<?= $edit !== null ? $e($edit['name']) : '' ?>" placeholder="例如：COS 广州主存储">
                </div>

                <div class="field">
                    <label class="field__label" for="provider">厂商</label>
                    <select class="field__input" id="provider" name="provider">
                        <?php foreach ($providers as $id => $meta): ?>
                            <option value="<?= $e($id) ?>" <?= $edit !== null && $edit['provider'] === $id ? 'selected' : '' ?>>
                                <?= $e($meta['label']) ?><?= $meta['production_approved'] ? '' : '（未生产验证）' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="muted small">COS / S3 / MinIO 已完成代码与本地 S3 协议仿真验证，<b>尚未接入真实云账号验证，均未取得生产批准</b>；阿里云 OSS 使用 OSS4 签名，当前会拒绝写入；R2 与其他兼容存储仅协议兼容，未实测。</p>
                </div>

                <div class="field">
                    <label class="field__label" for="endpoint">Endpoint（服务域名，不是桶域名）</label>
                    <input class="field__input" id="endpoint" name="endpoint" required maxlength="255" value="<?= $edit !== null ? $e($edit['endpoint']) : '' ?>" placeholder="https://cos.ap-guangzhou.myqcloud.com">
                </div>

                <div class="field">
                    <label class="field__label" for="bucket">Bucket</label>
                    <input class="field__input" id="bucket" name="bucket" required maxlength="160" value="<?= $edit !== null ? $e($edit['bucket']) : '' ?>">
                </div>

                <div class="field">
                    <label class="field__label" for="region">Region</label>
                    <input class="field__input" id="region" name="region" maxlength="80" value="<?= $edit !== null ? $e($edit['region']) : '' ?>" placeholder="ap-guangzhou">
                </div>

                <div class="field">
                    <label class="field__label" for="object_prefix">对象前缀</label>
                    <input class="field__input" id="object_prefix" name="object_prefix" maxlength="120" value="<?= $edit !== null ? $e($edit['object_prefix']) : 'media' ?>">
                </div>

                <div class="field">
                    <label class="field__label" for="addressing_style">寻址方式</label>
                    <select class="field__input" id="addressing_style" name="addressing_style">
                        <?php foreach (['auto' => '自动（推荐）', 'virtual' => 'virtual-hosted', 'path' => 'path-style'] as $k => $label): ?>
                            <option value="<?= $e($k) ?>" <?= $edit !== null && $edit['addressing_style'] === $k ? 'selected' : '' ?>><?= $e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label class="field__label" for="public_cdn_base">CDN / 公共访问域名（可选）</label>
                    <input class="field__input" id="public_cdn_base" name="public_cdn_base" maxlength="255" value="<?= $edit !== null ? $e($edit['public_cdn_base'] ?? '') : '' ?>" placeholder="https://cdn.example.com">
                    <p class="muted small">当前版本仅保存该域名，尚未用于预签名链接；私有档案下载始终走源站，不经过 CDN。</p>
                </div>

                <div class="field">
                    <label class="field__label" for="access_key">AccessKey<?= $edit !== null ? '（留空保持不变）' : '' ?></label>
                    <input class="field__input" id="access_key" name="access_key" autocomplete="new-password" <?= $edit !== null ? '' : 'required' ?>>
                </div>

                <div class="field">
                    <label class="field__label" for="secret_key">SecretKey<?= $edit !== null ? '（留空保持不变）' : '' ?></label>
                    <input class="field__input" id="secret_key" name="secret_key" type="password" autocomplete="new-password" <?= $edit !== null ? '' : 'required' ?>>
                </div>

                <div class="field">
                    <label class="field__label" for="capacity_bytes">容量上限（字节；留空 = 兜底后端）</label>
                    <input class="field__input" id="capacity_bytes" name="capacity_bytes" type="number" min="0" value="<?= $edit !== null && $edit['capacity_bytes'] !== null ? (int) $edit['capacity_bytes'] : '' ?>">
                    <p class="muted small">填了容量才参与“写满再切下一个”；留空的后端只在所有已填容量后端都写满后使用，避免无限后端永久挡住扩容。</p>
                </div>

                <div class="field">
                    <label class="field__label" for="priority">优先级（数字越小越先写）</label>
                    <input class="field__input" id="priority" name="priority" type="number" value="<?= $edit !== null ? (int) $edit['priority'] : 100 ?>">
                </div>

                <div class="field">
                    <label class="field__label" for="status">状态</label>
                    <select class="field__input" id="status" name="status">
                        <?php foreach (['active' => '启用', 'draining' => '排空中（不进新文件，需手动迁移）', 'disabled' => '停用'] as $k => $label): ?>
                            <option value="<?= $e($k) ?>" <?= $edit !== null && $edit['status'] === $k ? 'selected' : '' ?>><?= $e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <button type="submit" class="button"><?= $edit !== null ? '保存修改' : '加入存储池' ?></button>
                <?php if ($edit !== null): ?>
                    <a class="button button--ghost" href="<?= e(url('/admin/storage-backends')) ?>">取消编辑</a>
                <?php endif; ?>
            </form>
        </div>
    </div>
</section>
