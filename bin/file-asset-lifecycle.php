#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 E：文件资产生命周期管理（人工操作入口）。
 *
 * --issue --file=<相对路径> --sha256=<哈希> --approver=<审批人> --reason=<原因>
 *        [--operator=<执行人>] [--ttl=3600] [--operation=quarantine|restore]
 * --revoke --token=<令牌> --actor=<操作人> --reason=<原因>
 * --status --file=<相对路径> --to=<状态> --actor=<操作人> --reason=<原因>
 * --list [--status=ACTIVE] / --events --file=<相对路径> / --pending / --references
 *
 * 不提供永久删除；--to=DELETED 会被显式拒绝。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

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
$modes = ['issue', 'revoke', 'status', 'list', 'events', 'pending', 'references'];
$mode = '';
foreach ($modes as $candidate) {
    if (in_array('--' . $candidate, $args, true)) {
        $mode = $candidate;
        break;
    }
}
if ($mode === '') {
    fwrite(STDERR, "必须指定 --issue/--revoke/--status/--list/--events/--pending/--references 之一\n");
    exit(2);
}

try {
    if ($mode === 'issue') {
        $issued = FileAssetLifecycle::issueApproval(
            $option('file'),
            $option('sha256'),
            $option('approver'),
            $option('reason'),
            $option('ttl') === '' ? 3600 : (int) $option('ttl'),
            $option('operation') === '' ? 'quarantine' : $option('operation'),
            $option('operator') === '' ? null : $option('operator')
        );
        // 明文令牌只在本次输出中出现一次，不写日志、不落库。
        echo (string) json_encode(['ok' => true] + $issued, JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    if ($mode === 'revoke') {
        FileAssetLifecycle::revokeApproval($option('token'), $option('actor'), $option('reason'));
        echo (string) json_encode(['ok' => true, 'action' => 'revoked'], JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    if ($mode === 'status') {
        $file = FileAssetLifecycle::normalizePath($option('file'));
        $asset = FileAssetLifecycle::assetByPath($file);
        if ($asset === null) {
            fwrite(STDERR, "资产未登记；请先通过 plan/execute 流程登记\n");
            exit(2);
        }
        $to = strtoupper($option('to'));
        $updated = FileAssetLifecycle::transition((string) $asset['asset_id'], $to, $option('actor'), $option('reason'));
        echo (string) json_encode([
            'ok' => true, 'asset_id' => $updated['asset_id'], 'status' => $updated['status'],
        ], JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    if ($mode === 'list') {
        $status = $option('status');
        echo (string) json_encode([
            'ok' => true,
            'assets' => FileAssetLifecycle::listAssets($status === '' ? null : strtoupper($status)),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($mode === 'events') {
        $file = FileAssetLifecycle::normalizePath($option('file'));
        echo (string) json_encode([
            'ok' => true, 'asset_id' => FileAssetLifecycle::assetId($file),
            'events' => FileAssetLifecycle::listEvents($file),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($mode === 'pending') {
        echo (string) json_encode([
            'ok' => true, 'approvals' => FileAssetLifecycle::pendingApprovals(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    echo (string) json_encode(['ok' => true] + FileAssetLifecycle::referenceReport(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}
