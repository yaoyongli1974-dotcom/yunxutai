<?php
/** @var array<string,mixed> $health */
/** @var list<array<string,mixed>> $pendingProviders */
/** @var list<array<string,mixed>> $fileAssets */
/** @var list<array<string,mixed>> $fileApprovals */
?>
<section class="section">
    <div class="shell admin-shell">
        <?php App\Core\View::partial('admin/_nav', ['active' => 'governance']); ?>
        <div class="admin-main">
            <div class="admin-page-head">
                <div>
                    <p class="eyebrow">系统治理</p>
                    <h1>运维治理台</h1>
                    <p class="muted">查看系统健康状态、处理 AI Provider 待对账请求，以及签发/撤销文件资产一次性审批令牌。</p>
                </div>
            </div>

            <div class="grid grid--4" style="margin-bottom:1.25rem;">
                <div class="card card--num">
                    <div class="card__num"><?= e((string) $health['app_version']) ?></div>
                    <p class="small muted">应用版本 · PHP <?= e((string) $health['php_version']) ?></p>
                </div>
                <div class="card card--num">
                    <div class="card__num"><?= (int) $health['migrations_applied'] ?></div>
                    <p class="small muted">已应用迁移 · DB <?= e(mb_substr((string) $health['db_version'], 0, 18)) ?></p>
                </div>
                <div class="card card--num">
                    <div class="card__num"><?= $health['disk_free_gb'] !== null ? e((string) $health['disk_free_gb']) . ' GB' : '—' ?></div>
                    <p class="small muted">存储卷可用空间</p>
                </div>
                <div class="card card--num">
                    <div class="card__num"><?= (int) $health['alert_outbox_pending'] ?></div>
                    <p class="small muted">待派发告警 · 待对账 <?= count($pendingProviders) ?></p>
                </div>
            </div>

            <div class="admin-note" style="margin-bottom:1.25rem;">
                AI 工作流统计：排队中 <strong><?= (int) $health['workflows']['queued'] ?></strong> ·
                执行中 <strong><?= (int) $health['workflows']['processing'] ?></strong> ·
                已完成 <strong><?= (int) $health['workflows']['completed'] ?></strong> ·
                失败 <strong><?= (int) $health['workflows']['failed'] ?></strong>。
                涉及用户档案与图片的文件资产禁止自动永久删除，仅支持经一次性审批令牌后隔离（QUARANTINED）或恢复。
            </div>

            <section class="card" id="provider-reconcile" style="margin-bottom:1.25rem;">
                <h2>AI Provider 待人工对账队列</h2>
                <?php if ($pendingProviders === []): ?>
                    <p class="small muted">当前没有处于 <code>SENT_UNKNOWN</code> 或 <code>RECONCILIATION_REQUIRED</code> 状态的外部调用。</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead>
                                <tr><th>Request ID</th><th>Provider / 类型</th><th>状态 / 错误类</th><th>发起时间</th><th>人工对账</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($pendingProviders as $pr): ?>
                                <tr>
                                    <td><code><?= e((string) $pr['request_id']) ?></code><br><span class="small muted">WF #<?= (int) ($pr['workflow_id'] ?? 0) ?></span></td>
                                    <td><?= e((string) $pr['provider']) ?> / <?= e((string) $pr['kind']) ?></td>
                                    <td><strong><?= e((string) $pr['status']) ?></strong><br><span class="small muted"><?= e((string) ($pr['error_class'] ?? '—')) ?></span></td>
                                    <td class="small muted"><?= e((string) ($pr['request_at'] ?? $pr['created_at'])) ?></td>
                                    <td>
                                        <form method="post" action="<?= e(url('/admin/governance/provider-requests/' . urlencode((string) $pr['request_id']) . '/reconcile')) ?>" style="display:grid;gap:0.35rem;">
                                            <?= csrf_field() ?>
                                            <select name="to" required>
                                                <option value="SUCCEEDED">确认成功 (SUCCEEDED)</option>
                                                <option value="FAILED_FINAL">确认终态失败 (FAILED_FINAL)</option>
                                                <option value="RETRYABLE">确认未扣费可重试 (RETRYABLE)</option>
                                            </select>
                                            <input type="text" name="reason" maxlength="200" required placeholder="核对凭据或人工结论（必填）">
                                            <input type="text" name="remote_task_id" maxlength="120" placeholder="远端任务 ID（选填）">
                                            <button class="button button--small" type="submit">提交对账</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="card" id="file-approvals" style="margin-bottom:1.25rem;">
                <h2>文件资产一次性审批令牌</h2>
                <form class="form" method="post" action="<?= e(url('/admin/governance/file-approvals')) ?>" style="max-width:38rem;margin-bottom:1.25rem;">
                    <?= csrf_field() ?>
                    <div class="grid grid--2">
                        <label class="field">
                            <span>文件相对路径（storage 下）</span>
                            <input type="text" name="file_path" required placeholder="如 uploads/2026/sample.jpg">
                        </label>
                        <label class="field">
                            <span>目标文件 SHA-256（64 位十六进制）</span>
                            <input type="text" name="sha256" required pattern="[a-fA-F0-9]{64}" placeholder="64 位 SHA-256">
                        </label>
                    </div>
                    <div class="grid grid--2">
                        <label class="field">
                            <span>操作类型</span>
                            <select name="operation">
                                <option value="quarantine">隔离移入保护区 (quarantine)</option>
                                <option value="restore">从保护区恢复 (restore)</option>
                            </select>
                        </label>
                        <label class="field">
                            <span>有效期（秒，60-86400）</span>
                            <input type="number" name="ttl_seconds" min="60" max="86400" value="3600">
                        </label>
                    </div>
                    <label class="field">
                        <span>审批原因</span>
                        <input type="text" name="reason" required maxlength="240" placeholder="如：用户权利撤回申请 #12 核验通过">
                    </label>
                    <button class="button button--small" type="submit">签发一次性审批令牌</button>
                </form>

                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead>
                            <tr><th>令牌摘要</th><th>文件路径</th><th>操作</th><th>状态</th><th>有效期</th><th>处置</th></tr>
                        </thead>
                        <tbody>
                        <?php if ($fileApprovals === []): ?>
                            <tr><td colspan="6" class="muted">暂无审批令牌记录。</td></tr>
                        <?php endif; ?>
                        <?php foreach ($fileApprovals as $ap): ?>
                            <tr>
                                <td><code><?= e(substr((string) $ap['token_hash'], 0, 12)) ?>…</code></td>
                                <td class="small"><?= e((string) $ap['file_path']) ?><br><span class="muted"><?= e((string) ($ap['reason'] ?? '')) ?></span></td>
                                <td><?= e((string) $ap['operation']) ?></td>
                                <td><strong><?= e((string) $ap['status']) ?></strong></td>
                                <td class="small muted"><?= e((string) $ap['expires_at']) ?></td>
                                <td>
                                    <?php if ((string) $ap['status'] === 'ACTIVE'): ?>
                                        <form method="post" action="<?= e(url('/admin/governance/file-approvals/revoke')) ?>" style="display:inline-flex;gap:0.35rem;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="token_hash" value="<?= e((string) $ap['token_hash']) ?>">
                                            <input type="hidden" name="reason" value="管理员于运维治理台撤销">
                                            <button class="button button--small button--ghost" type="submit">撤销</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="small muted">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="card" id="backup-and-proofs" style="margin-bottom:1.25rem;">
                <h2>核验证件脱敏清理与异地加密备份同步状态</h2>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;margin-bottom:1rem;">
                    <p class="small muted" style="margin:0;">已结案的逝者身份核验证件原件在满留存期后应及时清理原图（仅保留 SHA-256 摘要与结论），不触碰任何用户纪念馆影像。</p>
                    <form method="post" action="<?= e(url('/admin/governance/verification-proofs/purge')) ?>" style="display:inline-flex;gap:0.4rem;align-items:center;">
                        <?= csrf_field() ?>
                        <input type="number" name="days" value="30" min="1" max="3650" style="width:72px;">
                        <span class="small muted">天前结案</span>
                        <button class="button button--small button--ghost" type="submit">执行证件原图脱敏</button>
                    </form>
                </div>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead><tr><th>备份文件名</th><th>异地目标</th><th>加密</th><th>状态</th><th>SHA-256 前缀</th><th>同步时间</th></tr></thead>
                        <tbody>
                        <?php $syncLogs = $backupSyncLogs ?? []; ?>
                        <?php if ($syncLogs === []): ?>
                            <tr><td colspan="6" class="muted">暂无异地备份同步记录，可在服务器定时运行 <code>php bin/backup-sync.php</code>。</td></tr>
                        <?php endif; ?>
                        <?php foreach ($syncLogs as $lg): ?>
                            <tr>
                                <td class="small"><?= e((string) $lg['backup_file']) ?></td>
                                <td class="small muted"><?= e((string) $lg['remote_target']) ?></td>
                                <td><?= !empty($lg['encrypted']) ? 'AES-256-GCM' : '未加密' ?></td>
                                <td><strong><?= e((string) $lg['status']) ?></strong><br><span class="small muted"><?= e((string) ($lg['message'] ?? '')) ?></span></td>
                                <td><code><?= e(substr((string) $lg['sha256'], 0, 14)) ?>…</code></td>
                                <td class="small muted"><?= e((string) $lg['created_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="card">
                <h2>最近登记的文件资产（最多 30 条）</h2>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead><tr><th>路径</th><th>状态</th><th>大小</th><th>SHA-256 前缀</th><th>更新时间</th></tr></thead>
                        <tbody>
                        <?php if ($fileAssets === []): ?>
                            <tr><td colspan="5" class="muted">暂未登记文件资产记录。</td></tr>
                        <?php endif; ?>
                        <?php foreach ($fileAssets as $fa): ?>
                            <tr>
                                <td class="small"><?= e((string) $fa['relative_path']) ?></td>
                                <td><?= e((string) $fa['status']) ?></td>
                                <td class="small muted"><?= number_format((int) $fa['size_bytes']) ?> B</td>
                                <td><code><?= e(substr((string) $fa['sha256'], 0, 14)) ?>…</code></td>
                                <td class="small muted"><?= e((string) $fa['updated_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</section>
