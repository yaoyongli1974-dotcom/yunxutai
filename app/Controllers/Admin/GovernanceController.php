<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Ai\ProviderRequestRegistry;
use App\Services\Backup\S3SyncClient;
use App\Services\FileAssetLifecycle;
use App\Services\VerificationSecurityService;

/**
 * 运维治理控制台（Web 化）：
 * 汇总系统健康快照、AI Provider 待对账请求队列、文件资产状态机与一次性审批令牌签发/撤销。
 */
final class GovernanceController
{
    public function index(Request $request): Response
    {
        $this->guard();

        $dbVersion = (string) (Db::value('SELECT VERSION()') ?? 'unknown');
        $migrationsApplied = (int) Db::value("SELECT COUNT(*) FROM schema_migrations WHERE status = 'applied'");

        $storageRoot = dirname(__DIR__, 3) . '/storage';
        $diskFreeBytes = @disk_free_space($storageRoot);
        $diskFreeGb = is_float($diskFreeBytes) ? round($diskFreeBytes / (1024 * 1024 * 1024), 2) : null;

        $workflowCounts = [
            'queued' => 0,
            'processing' => 0,
            'completed' => 0,
            'failed' => 0,
        ];
        try {
            $rows = Db::fetchAll('SELECT status, COUNT(*) AS cnt FROM ai_workflows GROUP BY status');
            foreach ($rows as $row) {
                $st = (string) $row['status'];
                if (isset($workflowCounts[$st])) {
                    $workflowCounts[$st] = (int) $row['cnt'];
                }
            }
        } catch (\Throwable) {
            // 忽略
        }

        $alertOutboxPending = 0;
        try {
            $alertOutboxPending = (int) Db::value("SELECT COUNT(*) FROM alert_outbox WHERE status IN ('pending', 'retrying')");
        } catch (\Throwable) {
            $alertOutboxPending = 0;
        }

        $pendingProviders = [];
        try {
            $pendingProviders = ProviderRequestRegistry::pendingReconciliation(50);
        } catch (\Throwable) {
            $pendingProviders = [];
        }

        $fileAssets = [];
        $fileApprovals = [];
        try {
            $fileAssets = Db::fetchAll(
                'SELECT asset_id, relative_path, sha256, size_bytes, status, updated_at
                 FROM file_assets ORDER BY updated_at DESC LIMIT 30'
            );
            $fileApprovals = Db::fetchAll(
                'SELECT id, token_hash, file_path, sha256, operation, approver, reason, status, expires_at, created_at
                 FROM file_asset_approvals ORDER BY id DESC LIMIT 30'
            );
        } catch (\Throwable) {
            $fileAssets = [];
            $fileApprovals = [];
        }

        return View::render('admin/governance', [
            'title' => '运维治理',
            'noindex' => true,
            'active' => 'governance',
            'health' => [
                'app_version' => defined('APP_VERSION') ? (string) APP_VERSION : 'unknown',
                'php_version' => PHP_VERSION,
                'db_version' => $dbVersion,
                'migrations_applied' => $migrationsApplied,
                'disk_free_gb' => $diskFreeGb,
                'workflows' => $workflowCounts,
                'alert_outbox_pending' => $alertOutboxPending,
            ],
            'pendingProviders' => $pendingProviders,
            'fileAssets' => $fileAssets,
            'fileApprovals' => $fileApprovals,
            'backupSyncLogs' => S3SyncClient::recentLogs(20),
        ]);
    }

    /** 清理已结案且超过保留期的核验证件原件（保留 SHA-256 哈希与审核记录）。 */
    public function purgeVerificationProofs(Request $request): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();
        $days = max(1, min(3650, (int) $request->input('days', 30)));
        $res = VerificationSecurityService::purgeExpiredProofs($days, false);
        Audit::log('admin.governance.purge_verification_proofs', 'verification', 0, $res, (int) $admin['id']);
        Flash::success(sprintf('核验证件定时脱敏完成：检查 %d 条，清理原图 %d 份（仅保留哈希与审核结论）。', (int) $res['checked'], (int) $res['purged']));
        return Response::redirect('/admin/governance#backup-and-proofs');
    }

    public function reconcileProvider(Request $request, string $requestId): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();

        $to = trim((string) $request->input('to', ''));
        $reason = trim((string) $request->input('reason', ''));
        $remoteTaskId = trim((string) $request->input('remote_task_id', ''));

        try {
            ProviderRequestRegistry::reconcile(
                $requestId,
                $to,
                (string) ($admin['email'] ?? ('admin#' . (int) $admin['id'])),
                $reason,
                $remoteTaskId !== '' ? $remoteTaskId : null
            );
            Audit::log('admin.governance.provider_reconcile', 'ai_provider_request', 0, [
                'request_id' => $requestId,
                'to' => $to,
                'reason' => mb_substr($reason, 0, 200),
            ], (int) $admin['id']);
            Flash::success('已完成 Provider 请求 ' . $requestId . ' 的人工对账（结论：' . $to . '）。');
        } catch (\Throwable $e) {
            Flash::error($e->getMessage());
        }

        return Response::redirect('/admin/governance#provider-reconcile');
    }

    public function issueFileApproval(Request $request): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();

        $relative = trim((string) $request->input('file_path', ''));
        $sha256 = strtolower(trim((string) $request->input('sha256', '')));
        $operation = trim((string) $request->input('operation', 'quarantine'));
        $reason = trim((string) $request->input('reason', ''));
        $ttl = max(60, min(86400, (int) $request->input('ttl_seconds', 3600)));

        try {
            $issued = FileAssetLifecycle::issueApproval(
                $relative,
                $sha256,
                (string) ($admin['email'] ?? ('admin#' . (int) $admin['id'])),
                $reason,
                $ttl,
                $operation
            );
            Audit::log('admin.governance.file_approval_issue', 'file_asset', 0, [
                'file_path' => $issued['file_path'],
                'operation' => $operation,
                'token_hash' => substr($issued['token_hash'], 0, 16),
            ], (int) $admin['id']);
            Flash::success('一次性审批令牌已签发（仅展示这一次，请妥善复制）：' . $issued['token'] . '（有效期至 ' . $issued['expires_at'] . '）');
        } catch (\Throwable $e) {
            Flash::error($e->getMessage());
        }

        return Response::redirect('/admin/governance#file-approvals');
    }

    public function revokeFileApproval(Request $request): Response
    {
        Csrf::verify($request);
        $admin = $this->guard();

        $tokenHash = strtolower(trim((string) $request->input('token_hash', '')));
        $reason = trim((string) $request->input('reason', '管理员于治理后台主动撤销'));

        try {
            FileAssetLifecycle::revokeApprovalByHash(
                $tokenHash,
                (string) ($admin['email'] ?? ('admin#' . (int) $admin['id'])),
                $reason
            );
            Audit::log('admin.governance.file_approval_revoke', 'file_asset', 0, [
                'token_hash' => substr($tokenHash, 0, 16),
                'reason' => mb_substr($reason, 0, 200),
            ], (int) $admin['id']);
            Flash::success('审批令牌已撤销。');
        } catch (\Throwable $e) {
            Flash::error($e->getMessage());
        }

        return Response::redirect('/admin/governance#file-approvals');
    }

    /** @return array<string,mixed> */
    private function guard(): array
    {
        $admin = Auth::user();
        if ($admin === null || ($admin['role'] ?? '') !== 'admin') {
            throw new HttpException(403, '没有访问权限');
        }
        return $admin;
    }
}
