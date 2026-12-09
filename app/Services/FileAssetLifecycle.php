<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\Storage;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * v2.1.6 专项 E：文件资产状态机与审批令牌的唯一持久化入口。
 *
 * 设计约束：
 *   - 审批令牌只保存 SHA-256 摘要，明文仅在签发时返回一次。
 *   - 令牌消费在 GET_LOCK + 行锁事务内一次性完成，支持撤销与审计。
 *   - 不提供任何自动永久删除通道；DELETED 不是可转换状态。
 */
final class FileAssetLifecycle
{
    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_ARCHIVED = 'ARCHIVED';
    public const STATUS_DELETE_REQUESTED = 'DELETE_REQUESTED';
    public const STATUS_PENDING_APPROVAL = 'PENDING_APPROVAL';
    public const STATUS_QUARANTINED = 'QUARANTINED';
    public const STATUS_RESTORE_REQUESTED = 'RESTORE_REQUESTED';
    public const STATUS_RESTORED = 'RESTORED';
    public const STATUS_DELETED = 'DELETED';

    /** @var array<string,list<string>> */
    private const TRANSITIONS = [
        self::STATUS_ACTIVE => [self::STATUS_ARCHIVED, self::STATUS_DELETE_REQUESTED, self::STATUS_PENDING_APPROVAL],
        self::STATUS_ARCHIVED => [self::STATUS_ACTIVE, self::STATUS_DELETE_REQUESTED],
        self::STATUS_DELETE_REQUESTED => [self::STATUS_PENDING_APPROVAL, self::STATUS_ACTIVE],
        self::STATUS_PENDING_APPROVAL => [self::STATUS_QUARANTINED, self::STATUS_ACTIVE],
        self::STATUS_QUARANTINED => [self::STATUS_RESTORE_REQUESTED],
        self::STATUS_RESTORE_REQUESTED => [self::STATUS_RESTORED, self::STATUS_QUARANTINED],
        self::STATUS_RESTORED => [self::STATUS_ACTIVE],
    ];

    public static function normalizePath(string $relative): string
    {
        $relative = trim($relative, "/ \t\n\r\0\x0B");
        if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '\\')
            || str_contains($relative, '..') || str_starts_with($relative, '/')
            || preg_match('/^[A-Za-z]:/', $relative) === 1) {
            throw new RuntimeException('非法的文件相对路径');
        }
        return $relative;
    }

    public static function assetId(string $relative): string
    {
        return substr(hash('sha256', self::normalizePath($relative)), 0, 32);
    }

    /**
     * 签发一次性审批令牌。明文只通过返回值交给调用方，数据库中只保存摘要。
     *
     * @return array{token:string,token_hash:string,file_path:string,sha256:string,expires_at:string}
     */
    public static function issueApproval(
        string $relative,
        string $sha256,
        string $approver,
        string $reason,
        int $ttlSeconds = 3600,
        string $operation = 'quarantine',
        ?string $operator = null
    ): array {
        $relative = self::normalizePath($relative);
        if ($approver === '' || $reason === '' || $ttlSeconds < 60 || $ttlSeconds > 86400) {
            throw new RuntimeException('审批人、审批原因与有效期（60-86400 秒）必须合法');
        }
        if (!in_array($operation, ['quarantine', 'restore'], true)) {
            throw new RuntimeException('不支持的审批操作');
        }
        if (preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
            throw new RuntimeException('目标文件 SHA-256 格式非法');
        }
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        Db::insert('file_asset_approvals', [
            'token_hash' => $tokenHash,
            'file_path' => $relative,
            'sha256' => $sha256,
            'operation' => $operation,
            'approver' => $approver,
            'operator' => $operator,
            'reason' => $reason,
            'expires_at' => date('Y-m-d H:i:s', time() + $ttlSeconds),
            'status' => 'ACTIVE',
            'source' => 'db',
        ]);
        self::event(self::assetId($relative), 'approval_issued', null, 'PENDING_APPROVAL', $approver, $reason, $tokenHash);
        return [
            'token' => $token,
            'token_hash' => $tokenHash,
            'file_path' => $relative,
            'sha256' => $sha256,
            'expires_at' => date('Y-m-d H:i:s', time() + $ttlSeconds),
        ];
    }

    /**
     * @return array{token_hash:string,file_path:string,sha256:string,operation:string,approver:string,reason:string,expires_at:string,source:string}|null
     */
    public static function findApprovalByToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $tokenHash = hash('sha256', $token);
        $row = Db::fetch('SELECT * FROM file_asset_approvals WHERE token_hash = ? LIMIT 1', [$tokenHash]);
        if ($row !== null) {
            return [
                'token_hash' => $tokenHash,
                'file_path' => (string) $row['file_path'],
                'sha256' => (string) $row['sha256'],
                'operation' => (string) $row['operation'],
                'approver' => (string) $row['approver'],
                'reason' => (string) ($row['reason'] ?? ''),
                'expires_at' => (string) $row['expires_at'],
                'source' => 'db',
            ];
        }
        // v2.1.5 兼容：文件审批令牌也纳入数据库一次性消费记录，避免重复执行。
        $legacyFile = dirname(__DIR__, 2) . '/storage/governance/approvals.json';
        if (!is_file($legacyFile)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($legacyFile), true);
        if (!is_array($decoded) || !isset($decoded[$token]) || !is_array($decoded[$token])) {
            return null;
        }
        $approval = $decoded[$token];
        $expires = (int) ($approval['expires_at'] ?? 0);
        return [
            'token_hash' => $tokenHash,
            'file_path' => (string) ($approval['file'] ?? ''),
            'sha256' => (string) ($approval['sha256'] ?? ''),
            'operation' => 'quarantine',
            'approver' => (string) ($approval['approver'] ?? 'legacy-admin'),
            'reason' => (string) ($approval['reason'] ?? 'v2.1.5 兼容审批'),
            'expires_at' => date('Y-m-d H:i:s', $expires),
            'source' => 'legacy',
        ];
    }

    /** 一次性消费审批令牌；并发调用只有一个能成功。 */
    public static function consumeApproval(array $approval, string $relative, string $sha256, string $operator): void
    {
        $tokenHash = (string) $approval['token_hash'];
        $lock = 'v216.fa.token.' . substr($tokenHash, 0, 24);
        if ((int) Db::value('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) {
            throw new RuntimeException('审批令牌正被其他操作占用');
        }
        try {
            Db::transaction(static function () use ($approval, $relative, $sha256, $operator, $tokenHash): void {
                $row = Db::fetch('SELECT * FROM file_asset_approvals WHERE token_hash = ? FOR UPDATE', [$tokenHash]);
                if ($row === null && ($approval['source'] ?? '') === 'legacy') {
                    Db::query(
                        'INSERT IGNORE INTO file_asset_approvals
                        (token_hash, file_path, sha256, operation, approver, operator, reason, expires_at, status, source)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'ACTIVE\', \'legacy\')',
                        [
                            $tokenHash, (string) $approval['file_path'], (string) $approval['sha256'],
                            (string) $approval['operation'], (string) $approval['approver'], $operator,
                            (string) $approval['reason'], (string) $approval['expires_at'],
                        ]
                    );
                    $row = Db::fetch('SELECT * FROM file_asset_approvals WHERE token_hash = ? FOR UPDATE', [$tokenHash]);
                }
                if ($row === null) {
                    throw new RuntimeException('审批令牌不存在');
                }
                if ((string) $row['status'] !== 'ACTIVE') {
                    throw new RuntimeException('审批令牌已消费或已撤销');
                }
                if ((string) $row['expires_at'] < date('Y-m-d H:i:s')) {
                    throw new RuntimeException('审批令牌已过期');
                }
                if ((string) $row['file_path'] !== self::normalizePath($relative)
                    || (string) $row['sha256'] !== $sha256) {
                    throw new RuntimeException('审批与目标文件或哈希不匹配');
                }
                $updated = Db::update(
                    'file_asset_approvals',
                    [
                        'status' => 'CONSUMED', 'consumed_at' => date('Y-m-d H:i:s'),
                        'consumed_by' => $operator, 'operator' => $operator,
                        'version' => (int) $row['version'] + 1,
                    ],
                    'id = ? AND version = ?',
                    [(int) $row['id'], (int) $row['version']]
                );
                if ($updated !== 1) {
                    throw new RuntimeException('审批令牌并发变更，消费失败');
                }
                $assetId = self::assetId($relative);
                self::event($assetId, 'approval_consumed', null, self::STATUS_PENDING_APPROVAL, $operator,
                    (string) ($row['reason'] ?? ''), $tokenHash);
            });
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    public static function revokeApproval(string $token, string $actor, string $reason): void
    {
        self::revokeApprovalByHash(hash('sha256', $token), $actor, $reason);
    }

    /** 按 token_hash 撤销未消费的审批令牌（供治理后台直接撤销，无需保存明文令牌）。 */
    public static function revokeApprovalByHash(string $tokenHash, string $actor, string $reason): void
    {
        if ($actor === '' || $reason === '') {
            throw new RuntimeException('撤销必须提供操作人与原因');
        }
        if (preg_match('/^[a-f0-9]{64}$/', $tokenHash) !== 1) {
            throw new RuntimeException('审批令牌摘要格式非法');
        }
        $lock = 'v216.fa.token.' . substr($tokenHash, 0, 24);
        if ((int) Db::value('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) {
            throw new RuntimeException('审批令牌正被其他操作占用');
        }
        try {
            Db::transaction(static function () use ($tokenHash, $actor, $reason): void {
                $row = Db::fetch('SELECT * FROM file_asset_approvals WHERE token_hash = ? FOR UPDATE', [$tokenHash]);
                if ($row === null) {
                    throw new RuntimeException('审批令牌不存在');
                }
                if ((string) $row['status'] !== 'ACTIVE') {
                    throw new RuntimeException('仅未消费的审批令牌可以撤销');
                }
                $updated = Db::update(
                    'file_asset_approvals',
                    ['status' => 'REVOKED', 'version' => (int) $row['version'] + 1],
                    'id = ? AND version = ? AND status = \'ACTIVE\'',
                    [(int) $row['id'], (int) $row['version']]
                );
                if ($updated !== 1) {
                    throw new RuntimeException('审批令牌并发变更，撤销失败');
                }
                self::event(self::assetId((string) $row['file_path']), 'approval_revoked', null, null, $actor, $reason, $tokenHash);
            });
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** 登记或刷新资产元数据；返回稳定 asset_id。 */
    public static function upsertAsset(string $relative, string $sha256, int $size, ?string $mime): string
    {
        $relative = self::normalizePath($relative);
        $assetId = self::assetId($relative);
        Db::transaction(static function () use ($relative, $sha256, $size, $mime, $assetId): void {
            Db::query(
                'INSERT IGNORE INTO file_assets (asset_id, relative_path, sha256, size_bytes, mime_type, status, version)
                VALUES (?, ?, ?, ?, ?, ?, 1)',
                [$assetId, $relative, $sha256, $size, $mime, self::STATUS_ACTIVE]
            );
            $row = Db::fetch('SELECT * FROM file_assets WHERE asset_id = ? FOR UPDATE', [$assetId]);
            if ($row === null) {
                throw new RuntimeException('资产登记失败');
            }
            Db::update(
                'file_assets',
                [
                    'sha256' => $sha256, 'size_bytes' => $size, 'mime_type' => $mime,
                    'version' => (int) $row['version'] + 1,
                ],
                'id = ? AND version = ?',
                [(int) $row['id'], (int) $row['version']]
            );
        });
        return $assetId;
    }

    /** @return array<string,mixed>|null */
    public static function assetByPath(string $relative): ?array
    {
        return Db::fetch('SELECT * FROM file_assets WHERE relative_path = ? LIMIT 1', [self::normalizePath($relative)]);
    }

    /**
     * 原子状态转换；非法转换（含 DELETED）一律拒绝。
     *
     * @param array<string,mixed> $extra 允许更新 quarantine_path / sha256 / size_bytes / mime_type
     * @return array<string,mixed> 转换后的资产行
     */
    public static function transition(string $assetId, string $to, string $actor, string $reason, array $extra = []): array
    {
        if ($actor === '') {
            throw new RuntimeException('状态转换必须记录操作人');
        }
        if ($to === self::STATUS_DELETED) {
            throw new RuntimeException('v2.1.6 不提供永久删除通道');
        }
        return Db::transaction(static function () use ($assetId, $to, $actor, $reason, $extra): array {
            $row = Db::fetch('SELECT * FROM file_assets WHERE asset_id = ? FOR UPDATE', [$assetId]);
            if ($row === null) {
                throw new RuntimeException('资产不存在');
            }
            $from = (string) $row['status'];
            if ($from === $to) {
                return $row;
            }
            if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw new RuntimeException("不允许的状态转换：{$from} -> {$to}");
            }
            $data = ['status' => $to, 'version' => (int) $row['version'] + 1];
            foreach (['quarantine_path', 'sha256', 'size_bytes', 'mime_type'] as $column) {
                if (array_key_exists($column, $extra)) {
                    $data[$column] = $extra[$column];
                }
            }
            $updated = Db::update('file_assets', $data, 'id = ? AND version = ?', [(int) $row['id'], (int) $row['version']]);
            if ($updated !== 1) {
                throw new RuntimeException('资产状态并发变更，转换失败');
            }
            self::event($assetId, 'status_transition', $from, $to, $actor, $reason);
            $fresh = Db::fetch('SELECT * FROM file_assets WHERE asset_id = ?', [$assetId]);
            if ($fresh === null) {
                throw new RuntimeException('资产状态读取失败');
            }
            return $fresh;
        });
    }

    public static function failQuarantine(string $assetId, string $reason, string $actor): void
    {
        $asset = Db::fetch('SELECT status FROM file_assets WHERE asset_id = ?', [$assetId]);
        if ($asset !== null && (string) $asset['status'] === self::STATUS_PENDING_APPROVAL) {
            self::transition($assetId, self::STATUS_ACTIVE, $actor, $reason);
        }
        self::event($assetId, 'quarantine_failed', null, null, $actor, $reason);
    }

    /** 同一资产上的隔离/回滚串行化，避免两个进程同时移动文件。 */
    public static function withAssetLock(string $assetId, callable $callback): mixed
    {
        $lock = 'v216.fa.asset.' . substr($assetId, 0, 24);
        if ((int) Db::value('SELECT GET_LOCK(?, 15)', [$lock]) !== 1) {
            throw new RuntimeException('资产正被其他操作占用，请稍后重试');
        }
        try {
            return $callback();
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** @return list<array<string,mixed>> */
    public static function listAssets(?string $status = null): array
    {
        $sql = 'SELECT asset_id, relative_path, status, sha256, size_bytes, quarantine_path, version, updated_at FROM file_assets';
        $params = [];
        if ($status !== null && $status !== '') {
            $sql .= ' WHERE status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY id LIMIT 200';
        return Db::fetchAll($sql, $params);
    }

    /** @return list<array<string,mixed>> */
    public static function listEvents(string $relative): array
    {
        return Db::fetchAll(
            'SELECT action, from_status, to_status, actor, reason, token_hash, created_at
             FROM file_asset_events WHERE asset_id = ? ORDER BY id DESC LIMIT 100',
            [self::assetId($relative)]
        );
    }

    /**
     * 引用关系只读核对：绝不删除任何文件。
     * orphan_candidate_review_required 仅表示“待人工核查”，不是删除依据。
     *
     * @return array<string,mixed>
     */
    public static function referenceReport(): array
    {
        $referenced = [];
        foreach (Db::fetchAll('SELECT disk_path FROM media WHERE disk_path IS NOT NULL AND disk_path <> \'\'') as $row) {
            $referenced[(string) $row['disk_path']] = true;
        }
        foreach (Db::fetchAll('SELECT storage_key FROM archive_files WHERE storage_key IS NOT NULL AND storage_key <> \'\'') as $row) {
            $referenced[(string) $row['storage_key']] = true;
        }
        $root = rtrim(Storage::uploadsPath(''), '/');
        $counts = [
            'referenced' => 0, 'ai_generated_review' => 0, 'archive_original_review' => 0,
            'archive_history_review' => 0, 'orphan_candidate_review_required' => 0,
        ];
        $samples = [];
        if (is_dir($root)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                if (!$item->isFile() || $item->isLink()) {
                    continue;
                }
                $relative = substr((string) $item->getPathname(), strlen($root) + 1);
                if (str_starts_with($relative, '.gitkeep')) {
                    continue;
                }
                if (isset($referenced[$relative])) {
                    $class = 'referenced';
                } elseif (str_starts_with($relative, 'ai/')) {
                    $class = 'ai_generated_review';
                } elseif (str_starts_with($relative, 'archives/original/')) {
                    $class = 'archive_original_review';
                } elseif (str_starts_with($relative, 'archives/')) {
                    $class = 'archive_history_review';
                } else {
                    $class = 'orphan_candidate_review_required';
                }
                $counts[$class]++;
                if (count($samples) < 20) {
                    $samples[] = ['path' => $relative, 'class' => $class];
                }
            }
        }
        return [
            'generated_at' => date(DATE_ATOM),
            'root' => 'storage/uploads',
            'counts' => $counts,
            'samples' => $samples,
            'deletion_performed' => false,
            'note' => 'reference_count=0 不是删除依据；备份、原始资料、AI 生成、家族档案与历史版本必须人工核查。',
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function pendingApprovals(): array
    {
        return Db::fetchAll(
            'SELECT token_hash, file_path, sha256, operation, approver, reason, expires_at, status, created_at
             FROM file_asset_approvals WHERE status = \'ACTIVE\' ORDER BY expires_at ASC LIMIT 200'
        );
    }

    private static function event(
        string $assetId,
        string $action,
        ?string $from,
        ?string $to,
        string $actor,
        string $reason,
        ?string $tokenHash = null
    ): void {
        Db::insert('file_asset_events', [
            'asset_id' => $assetId,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'actor' => $actor,
            'reason' => $reason,
            'token_hash' => $tokenHash,
        ]);
    }
}
