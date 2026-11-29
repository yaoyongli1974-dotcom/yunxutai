#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.5 文件资产隔离/回滚工具（默认关闭，绝不永久删除）。
 *
 * --plan     --file=<相对路径>                         只生成隔离计划，不做任何改动
 * --execute  --file=<相对路径> --approval=<令牌> --operator=<姓名>
 * --rollback --file=<相对路径> --operator=<姓名>
 *
 * 审批令牌须预先登记在 storage/governance/approvals.json：
 *   {"<token>": {"file":"archives/...","sha256":"...","expires_at":<unix>}}
 * 由管理员人工审批写入；本工具不生成审批。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Storage;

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
    $approvals = is_file($approvalsFile) ? json_decode((string) file_get_contents($approvalsFile), true) : [];
    if (!is_array($approvals) || !isset($approvals[$approvalToken]) || !is_array($approvals[$approvalToken])) {
        fwrite(STDERR, "审批令牌不存在\n");
        exit(2);
    }
    $approval = $approvals[$approvalToken];
    if ((string) ($approval['file'] ?? '') !== $relative
        || (string) ($approval['sha256'] ?? '') !== $hash
        || (int) ($approval['expires_at'] ?? 0) < time()) {
        fwrite(STDERR, "审批与文件不匹配或已过期\n");
        exit(2);
    }
    $targetDir = dirname($target);
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0770, true);
    }
    if (!$contained($quarantineRoot, $targetDir) || is_file($target)) {
        fwrite(STDERR, "隔离目标不在受控目录内或已存在，禁止覆盖\n");
        exit(2);
    }
    if (!@rename($source, $target)) {
        fwrite(STDERR, "隔离移动失败\n");
        exit(1);
    }
    clearstatcache();
    $after = (string) @hash_file('sha256', $target);
    if ($after !== $hash) {
        // 哈希不一致立即回滚，绝不留下无法核验的资产。
        @rename($target, $source);
        fwrite(STDERR, "隔离后哈希不一致，已自动回滚\n");
        exit(1);
    }
    $writeAudit('quarantined', [
        'original_path' => $relative, 'quarantine_path' => 'storage/quarantine/' . substr($hash, 0, 2) . '/' . basename($relative),
        'sha256' => $hash, 'operator' => $operator, 'approval_token_hash' => hash('sha256', $approvalToken),
    ]);
    echo (string) json_encode(['ok' => true, 'sha256' => $hash], JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

else {
    if ($operator === '') {
        fwrite(STDERR, "回滚必须提供 --operator\n");
        exit(2);
    }
    $record = $auditRecord;
    if (!is_file($target)) {
        fwrite(STDERR, "未找到对应隔离记录或隔离文件不存在\n");
        exit(2);
    }
    $quarantineHash = (string) @hash_file('sha256', $target);
    if ($quarantineHash !== (string) $record['sha256']) {
        fwrite(STDERR, "隔离文件哈希与审计记录不一致，拒绝回滚\n");
        exit(1);
    }
    if (is_file($source)) {
        fwrite(STDERR, "原路径已存在文件，禁止覆盖\n");
        exit(2);
    }
    if (!@rename($target, $source)) {
        fwrite(STDERR, "回滚移动失败\n");
        exit(1);
    }
    clearstatcache();
    if ((string) @hash_file('sha256', $source) !== $quarantineHash) {
        fwrite(STDERR, "回滚后哈希不一致，请人工核查\n");
        exit(1);
    }
    $writeAudit('restored', [
        'original_path' => $relative, 'sha256' => $quarantineHash, 'operator' => $operator,
    ]);
    echo (string) json_encode(['ok' => true, 'sha256' => $quarantineHash], JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}
