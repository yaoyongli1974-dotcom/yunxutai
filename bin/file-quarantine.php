#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.5 文件资产隔离/回滚工具（默认关闭，绝不永久删除）。
 *
 * --plan     --file=<相对路径>                         只生成隔离计划，不做任何改动
 * --execute  --file=<相对路径> --approval=<令牌> --operator=<姓名>
 * --rollback --file=<相对路径> --operator=<姓名> [--reason=<原因>]
 *
 * v2.1.6：审批令牌改为数据库一次性消费（GET_LOCK + 行锁事务），旧的
 * approvals.json 仍兼容但同样纳入数据库消费记录；全程只做隔离/回滚，绝不永久删除。
 * 旧格式说明：
 * 审批令牌须预先登记在 storage/governance/approvals.json：
 *   {"<token>": {"file":"archives/...","sha256":"...","expires_at":<unix>}}
 * 由管理员人工审批写入；本工具不生成审批。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Storage;
use App\Services\FileAssetLifecycle;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(2);
}

$args = $argv ?? [];
$option = static function (string $name) use ($args): string {
    foreach ($args as $arg) {
        if (str_starts_with($arg, '--' . $name . '=')) {
            return substr($arg, strlen('--' . $name) + 1);
        }
    }
    return '';
};
$mode = in_array('--plan', $args, true) ? 'plan'
    : (in_array('--execute', $args, true) ? 'execute'
    : (in_array('--rollback', $args, true) ? 'rollback' : ''));
$relative = $option('file');
$approvalToken = $option('approval');
$operator = $option('operator');
$reason = $option('reason') ?: '人工回滚';

if ($mode === '' || $relative === '' || str_starts_with($relative, '/') || str_contains($relative, '..')) {
    fwrite(STDERR, "必须显式指定 --plan / --execute / --rollback 与合法的 --file 相对路径\n");
    exit(2);
}

$governanceDir = BASE_PATH . '/storage/governance';
$approvalsFile = $governanceDir . '/approvals.json';
$auditFile = $governanceDir . '/quarantine-audit.jsonl';
$quarantineRoot = realpath(BASE_PATH . '/storage/quarantine') ?: (BASE_PATH . '/storage/quarantine');
if (!is_dir($quarantineRoot)) {
    @mkdir($quarantineRoot, 0770, true);
}
$quarantineRoot = (string) realpath($quarantineRoot);

/** 路径必须位于受控根目录内，拒绝绝对路径、.. 与符号链接。 */
$contained = static function (string $root, string $path): bool {
    $realRoot = (string) realpath($root);
    $realPath = @realpath($path);
    return $realRoot !== '' && $realPath !== false && str_starts_with($realPath, $realRoot . '/');
};

$uploadsRoot = rtrim(Storage::uploadsPath(''), '/');
$source = $uploadsRoot . '/' . ltrim($relative, '/');
if (!str_starts_with($source, $uploadsRoot . '/')) {
    fwrite(STDERR, "源文件路径不在受控存储根目录内\n");
    exit(2);
}
$auditRecord = null;
if ($mode === 'rollback') {
    if (is_file($auditFile)) {
        foreach (array_reverse(file($auditFile) ?: []) as $line) {
            $decoded = json_decode((string) $line, true);
            if (is_array($decoded) && ($decoded['action'] ?? '') === 'quarantined'
                && ($decoded['original_path'] ?? '') === $relative) {
                $auditRecord = $decoded;
                break;
            }
        }
    }
    if ($auditRecord === null) {
        fwrite(STDERR, "未找到对应的隔离审计记录\n");
        exit(2);
    }
    $hash = (string) ($auditRecord['sha256'] ?? '');
} else {
    if (!is_file($source) || is_link($source) || !$contained($uploadsRoot, $source)) {
        fwrite(STDERR, "源文件不存在或不在受控存储根目录内\n");
        exit(2);
    }
    $hash = (string) @hash_file('sha256', $source);
    if ($hash === '') {
        fwrite(STDERR, "无法计算源文件 SHA-256\n");
        exit(1);
    }
}
$target = $quarantineRoot . '/' . substr($hash, 0, 2) . '/' . basename($relative);

// 回滚以数据库资产记录为准；仅在数据库无隔离记录时回退到 v2.1.5 文件审计。
$dbAsset = null;
if ($mode === 'rollback') {
    $dbAsset = FileAssetLifecycle::assetByPath($relative);
    if ($dbAsset !== null && (string) $dbAsset['status'] === FileAssetLifecycle::STATUS_QUARANTINED) {
        $hash = (string) $dbAsset['sha256'];
        $quarantineRelative = (string) ($dbAsset['quarantine_path'] ?? '');
        if ($quarantineRelative !== '') {
            $target = BASE_PATH . '/' . ltrim($quarantineRelative, '/');
        }
    }
}

$writeAudit = static function (string $action, array $record) use ($auditFile): void {
    $dir = dirname($auditFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    @file_put_contents($auditFile, (string) json_encode([
        'at' => date(DATE_ATOM), 'action' => $action,
    ] + $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
};

if ($mode === 'plan') {
    echo (string) json_encode([
        'action' => 'plan', 'source' => $relative, 'target' => 'storage/quarantine/' . substr($hash, 0, 2) . '/' . basename($relative),
        'sha256' => $hash, 'size' => (int) @filesize($source),
        'note' => '计划不执行任何改动；隔离需要人工审批令牌，永久删除不在本工具范围内',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

if ($mode === 'execute') {
    if ($approvalToken === '' || $operator === '') {
        fwrite(STDERR, "隔离必须提供 --approval 与 --operator\n");
        exit(2);
    }
    $assetId = FileAssetLifecycle::assetId($relative);
    $code = FileAssetLifecycle::withAssetLock($assetId, static function () use (
        $approvalToken, $operator, $relative, $hash, $source, $target, $quarantineRoot,
        $contained, $writeAudit, $assetId
    ): int {
        try {
            $approval = FileAssetLifecycle::findApprovalByToken($approvalToken);
            if ($approval === null) {
                fwrite(STDERR, "审批令牌不存在\n");
                return 2;
            }
            if ($approval['file_path'] !== $relative || $approval['sha256'] !== $hash
                || $approval['operation'] !== 'quarantine') {
                fwrite(STDERR, "审批与文件、哈希或操作不匹配\n");
                return 2;
            }
            if ($approval['expires_at'] < date('Y-m-d H:i:s')) {
                fwrite(STDERR, "审批与文件不匹配或已过期\n");
                return 2;
            }
            // 消费与资产状态预占在同一事务内完成；并发重复消费只会有一个成功。
            FileAssetLifecycle::consumeApproval($approval, $relative, $hash, $operator);
            $mime = @mime_content_type($source);
            FileAssetLifecycle::upsertAsset($relative, $hash, (int) @filesize($source), $mime === false ? null : $mime);
            FileAssetLifecycle::transition($assetId, FileAssetLifecycle::STATUS_PENDING_APPROVAL, $operator, '审批消费，准备隔离');

            $targetDir = dirname($target);
            if (!is_dir($targetDir)) {
                @mkdir($targetDir, 0770, true);
            }
            if (!$contained($quarantineRoot, $targetDir) || is_file($target)) {
                FileAssetLifecycle::failQuarantine($assetId, '隔离目标不合法或已存在', $operator);
                fwrite(STDERR, "隔离目标不在受控目录内或已存在，禁止覆盖\n");
                return 2;
            }
            if (!@rename($source, $target)) {
                FileAssetLifecycle::failQuarantine($assetId, '隔离移动失败', $operator);
                fwrite(STDERR, "隔离移动失败\n");
                return 1;
            }
            clearstatcache();
            $after = (string) @hash_file('sha256', $target);
            if ($after !== $hash) {
                // 哈希不一致立即回滚，绝不留下无法核验的资产。
                @rename($target, $source);
                FileAssetLifecycle::failQuarantine($assetId, '隔离后哈希不一致，已自动回滚', $operator);
                fwrite(STDERR, "隔离后哈希不一致，已自动回滚\n");
                return 1;
            }
            $relativeTarget = 'storage/quarantine/' . substr($hash, 0, 2) . '/' . basename($relative);
            FileAssetLifecycle::transition($assetId, FileAssetLifecycle::STATUS_QUARANTINED, $operator,
                '人工审批隔离完成', ['quarantine_path' => $relativeTarget, 'sha256' => $hash]);
            $writeAudit('quarantined', [
                'original_path' => $relative, 'quarantine_path' => $relativeTarget,
                'sha256' => $hash, 'operator' => $operator, 'approval_token_hash' => hash('sha256', $approvalToken),
            ]);
            echo (string) json_encode(['ok' => true, 'sha256' => $hash], JSON_UNESCAPED_UNICODE), "\n";
            return 0;
        } catch (Throwable $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            return 2;
        }
    });
    exit($code);
}

else {
    if ($operator === '') {
        fwrite(STDERR, "回滚必须提供 --operator\n");
        exit(2);
    }
    $assetId = FileAssetLifecycle::assetId($relative);
    $code = FileAssetLifecycle::withAssetLock($assetId, static function () use (
        $dbAsset, $assetId, $target, $source, $hash, $quarantineRoot, $contained, $writeAudit,
        $operator, $relative, $reason
    ): int {
        try {
            $fromDatabase = $dbAsset !== null
                && (string) $dbAsset['status'] === FileAssetLifecycle::STATUS_QUARANTINED;
            if ($fromDatabase) {
                FileAssetLifecycle::transition($assetId, FileAssetLifecycle::STATUS_RESTORE_REQUESTED, $operator, $reason);
            }
            if (!is_file($target) || is_link($target) || !$contained($quarantineRoot, dirname($target))) {
                fwrite(STDERR, "未找到对应隔离记录或隔离文件不存在\n");
                return 2;
            }
            $quarantineHash = (string) @hash_file('sha256', $target);
            if ($quarantineHash !== $hash) {
                fwrite(STDERR, "隔离文件哈希与审计记录不一致，拒绝回滚\n");
                return 1;
            }
            if (is_file($source) || !is_dir(dirname($source))) {
                fwrite(STDERR, "原路径已存在文件或父目录不存在，禁止覆盖\n");
                return 2;
            }
            if (!@rename($target, $source)) {
                fwrite(STDERR, "回滚移动失败\n");
                return 1;
            }
            clearstatcache();
            if ((string) @hash_file('sha256', $source) !== $quarantineHash) {
                fwrite(STDERR, "回滚后哈希不一致，请人工核查\n");
                return 1;
            }
            if ($fromDatabase) {
                FileAssetLifecycle::transition($assetId, FileAssetLifecycle::STATUS_RESTORED, $operator, $reason);
                FileAssetLifecycle::transition($assetId, FileAssetLifecycle::STATUS_ACTIVE, $operator, $reason,
                    ['quarantine_path' => null]);
            } else {
                FileAssetLifecycle::upsertAsset($relative, $quarantineHash, (int) @filesize($source), null);
            }
            $writeAudit('restored', [
                'original_path' => $relative, 'sha256' => $quarantineHash,
                'operator' => $operator, 'reason' => $reason,
            ]);
            echo (string) json_encode(['ok' => true, 'sha256' => $quarantineHash], JSON_UNESCAPED_UNICODE), "\n";
            return 0;
        } catch (Throwable $e) {
            // 回滚准备失败时把状态恢复到 QUARANTINED，避免停留在中间态。
            try {
                if ($dbAsset !== null) {
                    $current = FileAssetLifecycle::assetByPath($relative);
                    if ($current !== null && (string) $current['status'] === FileAssetLifecycle::STATUS_RESTORE_REQUESTED) {
                        FileAssetLifecycle::transition($assetId, FileAssetLifecycle::STATUS_QUARANTINED,
                            $operator, '回滚失败，恢复隔离状态');
                    }
                }
            } catch (Throwable $ignored) {
                // 主错误优先报告，恢复失败保留现场供人工处置。
            }
            fwrite(STDERR, $e->getMessage() . "\n");
            return 2;
        }
    });
    exit($code);
}
