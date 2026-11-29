<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 E：资产状态机、一次性审批令牌、并发消费与只读引用核对。
 * 只使用本测试自建的临时文件；不触碰真实用户纪念资料。
 */

use App\Core\Db;
use App\Core\Storage;
use App\Services\FileAssetLifecycle;

if (!function_exists('v216AssetRun')) {
    /** @return array{code:int,out:string} */
    function v216AssetRun(array $args): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/bin/');
        $cmd .= str_contains((string) $args[0], 'lifecycle') ? 'file-asset-lifecycle.php' : 'file-quarantine.php';
        foreach (array_slice($args, 1) as $key => $value) {
            if (is_int($key)) {
                $cmd .= ' ' . escapeshellarg((string) $value);
                continue;
            }
            $cmd .= ' ' . escapeshellarg((string) $key);
            if ($value !== null) {
                $cmd .= '=' . escapeshellarg((string) $value);
            }
        }
        $out = [];
        $code = 0;
        exec($cmd . ' 2>&1', $out, $code);
        return ['code' => $code, 'out' => implode("\n", $out)];
    }

    function v216AssetUnique(string $tag): string
    {
        return 'v216-e-' . $tag . '-' . bin2hex(random_bytes(5)) . '.txt';
    }

    /** @return array{token:string,hash:string,relative:string,source:string,target:string} */
    function v216AssetMake(string $tag): array
    {
        $relative = v216AssetUnique($tag);
        $source = rtrim(Storage::uploadsPath(''), '/') . '/' . $relative;
        $content = 'v216 lifecycle test ' . bin2hex(random_bytes(8));
        file_put_contents($source, $content);
        $hash = hash('sha256', $content);
        return [
            'token' => '', 'hash' => $hash, 'relative' => $relative, 'source' => $source,
            'target' => rtrim(BASE_PATH, '/') . '/storage/quarantine/' . substr($hash, 0, 2) . '/' . basename($relative),
        ];
    }

    /** @return array{issue:array{code:int,out:string},token:string} */
    function v216AssetIssue(string $relative, string $hash, string $approver = 'auditor', string $reason = '安全核查'): array
    {
        $issue = v216AssetRun([
            'bin/file-asset-lifecycle.php', '--issue', '--file' => $relative, '--sha256' => $hash,
            '--approver' => $approver, '--reason' => $reason, '--operator' => 'ci',
        ]);
        $decoded = json_decode($issue['out'], true);
        $token = is_array($decoded) ? (string) ($decoded['token'] ?? '') : '';
        return ['issue' => $issue, 'token' => $token];
    }
}

$governanceDir = BASE_PATH . '/storage/governance';
$approvalsFile = $governanceDir . '/approvals.json';
$hadApprovals = is_file($approvalsFile);
$originalApprovals = $hadApprovals ? (string) file_get_contents($approvalsFile) : null;
$created = [];
$targets = [];

try {
    test('v216-E：审批令牌只落摘要，明文不入库', static function () use (&$created): void {
        $asset = v216AssetMake('hash');
        $created[] = $asset['source'];
        $issued = v216AssetIssue($asset['relative'], $asset['hash']);
        check($issued['issue']['code'] === 0, '签发审批应成功：' . $issued['issue']['out']);
        check($issued['token'] !== '', '应返回一次性令牌');
        $row = Db::fetch('SELECT * FROM file_asset_approvals WHERE token_hash = ?', [hash('sha256', $issued['token'])]);
        check($row !== null, '数据库应保存令牌摘要');
        check(!str_contains((string) json_encode($row), $issued['token']), '数据库不得保存令牌明文');
        check((string) $row['status'] === 'ACTIVE', '新令牌应为 ACTIVE');
    });

    test('v216-E：撤销后的令牌不能隔离文件', static function () use (&$created): void {
        $asset = v216AssetMake('revoke');
        $created[] = $asset['source'];
        $issued = v216AssetIssue($asset['relative'], $asset['hash']);
        $revoke = v216AssetRun([
            'bin/file-asset-lifecycle.php', '--revoke', '--token' => $issued['token'],
            '--actor' => 'admin', '--reason' => '人工撤销',
        ]);
        check($revoke['code'] === 0, '撤销应成功：' . $revoke['out']);
        $exec = v216AssetRun([
            'bin/file-quarantine.php', '--execute', '--file' => $asset['relative'],
            '--approval' => $issued['token'], '--operator' => 'ci',
        ]);
        check($exec['code'] !== 0, '已撤销令牌必须拒绝');
        check(is_file($asset['source']), '被拒绝后文件必须保持原位');
    });

    test('v216-E：哈希不匹配与过期令牌均被拒绝', static function () use (&$created): void {
        $asset = v216AssetMake('mismatch');
        $created[] = $asset['source'];
        $issued = v216AssetIssue($asset['relative'], str_repeat('0', 64));
        $exec = v216AssetRun([
            'bin/file-quarantine.php', '--execute', '--file' => $asset['relative'],
            '--approval' => $issued['token'], '--operator' => 'ci',
        ]);
        check($exec['code'] !== 0, '哈希不匹配必须拒绝');

        $expired = v216AssetIssue($asset['relative'], $asset['hash']);
        Db::query(
            'UPDATE file_asset_approvals SET expires_at = ? WHERE token_hash = ?',
            [date('Y-m-d H:i:s', time() - 10), hash('sha256', $expired['token'])]
        );
        $exec2 = v216AssetRun([
            'bin/file-quarantine.php', '--execute', '--file' => $asset['relative'],
            '--approval' => $expired['token'], '--operator' => 'ci',
        ]);
        check($exec2['code'] !== 0, '过期令牌必须拒绝');
        check(is_file($asset['source']), '拒绝后文件必须保持原位');
    });

    test('v216-E：审批消费、隔离、回滚与令牌一次性', static function () use (&$created, &$targets): void {
        $asset = v216AssetMake('cycle');
        $created[] = $asset['source'];
        $targets[] = $asset['target'];
        $issued = v216AssetIssue($asset['relative'], $asset['hash']);
        $exec = v216AssetRun([
            'bin/file-quarantine.php', '--execute', '--file' => $asset['relative'],
            '--approval' => $issued['token'], '--operator' => 'ci',
        ]);
        check($exec['code'] === 0, '隔离应成功：' . $exec['out']);
        check(!is_file($asset['source']) && is_file($asset['target']), '隔离文件应位于受控目录');
        check((string) @hash_file('sha256', $asset['target']) === $asset['hash'], '隔离后哈希必须一致');
        $record = FileAssetLifecycle::assetByPath($asset['relative']);
        check($record !== null && (string) $record['status'] === FileAssetLifecycle::STATUS_QUARANTINED,
            '资产状态应为 QUARANTINED');
        $events = FileAssetLifecycle::listEvents($asset['relative']);
        check(count(array_filter($events, static fn (array $e): bool => $e['action'] === 'approval_consumed')) === 1,
            '审批消费必须留下且只留下一次审计');

        $rollback = v216AssetRun([
            'bin/file-quarantine.php', '--rollback', '--file' => $asset['relative'],
            '--operator' => 'ci', '--reason' => '核查完成',
        ]);
        check($rollback['code'] === 0, '回滚应成功：' . $rollback['out']);
        check(is_file($asset['source']), '回滚后原路径应恢复');
        check((string) @hash_file('sha256', $asset['source']) === $asset['hash'], '回滚后哈希必须一致');
        $after = FileAssetLifecycle::assetByPath($asset['relative']);
        check($after !== null && (string) $after['status'] === FileAssetLifecycle::STATUS_ACTIVE,
            '回滚后资产状态应为 ACTIVE');

        $reuse = v216AssetRun([
            'bin/file-quarantine.php', '--execute', '--file' => $asset['relative'],
            '--approval' => $issued['token'], '--operator' => 'ci',
        ]);
        check($reuse['code'] !== 0, '已消费令牌不得重复使用');
    });

    test('v216-E：10 进程并发消费同一令牌只有一个成功', static function () use (&$created, &$targets): void {
        $asset = v216AssetMake('parallel');
        $created[] = $asset['source'];
        $targets[] = $asset['target'];
        $issued = v216AssetIssue($asset['relative'], $asset['hash']);
        $procs = [];
        for ($i = 0; $i < 10; $i++) {
            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, BASE_PATH . '/bin/file-quarantine.php', '--execute',
                    '--file=' . $asset['relative'], '--approval=' . $issued['token'], '--operator=parallel'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH
            );
            check(is_resource($proc), '并发子进程必须真实启动');
            $procs[] = ['proc' => $proc, 'pipes' => $pipes];
        }
        $codes = [];
        foreach ($procs as $item) {
            stream_get_contents($item['pipes'][1]);
            stream_get_contents($item['pipes'][2]);
            fclose($item['pipes'][1]);
            fclose($item['pipes'][2]);
            $codes[] = proc_close($item['proc']);
        }
        check(count(array_filter($codes, static fn (int $c): bool => $c === 0)) === 1,
            '并发消费只能有一个成功，实际：' . json_encode($codes));
        $row = Db::fetch('SELECT status FROM file_asset_approvals WHERE token_hash = ?', [hash('sha256', $issued['token'])]);
        check($row !== null && (string) $row['status'] === 'CONSUMED', '令牌最终必须为 CONSUMED');
        check(is_file($asset['target']), '成功的一次隔离应留下受控文件');
        $rollback = v216AssetRun([
            'bin/file-quarantine.php', '--rollback', '--file' => $asset['relative'], '--operator' => 'ci',
        ]);
        check($rollback['code'] === 0, '并发测试结束后应可回滚：' . $rollback['out']);
    });

    test('v216-E：状态转换受控且永久删除被显式拒绝', static function () use (&$created): void {
        $asset = v216AssetMake('status');
        $created[] = $asset['source'];
        FileAssetLifecycle::upsertAsset($asset['relative'], $asset['hash'], (int) filesize($asset['source']), null);
        $denied = v216AssetRun([
            'bin/file-asset-lifecycle.php', '--status', '--file' => $asset['relative'],
            '--to' => 'DELETED', '--actor' => 'admin', '--reason' => '测试',
        ]);
        check($denied['code'] !== 0, '永久删除必须被拒绝');
        check(is_file($asset['source']), '永久删除被拒后文件必须存在');
        $skip = v216AssetRun([
            'bin/file-asset-lifecycle.php', '--status', '--file' => $asset['relative'],
            '--to' => 'QUARANTINED', '--actor' => 'admin', '--reason' => '测试',
        ]);
        check($skip['code'] !== 0, '不得跳过状态机直接置为 QUARANTINED');
        $archive = v216AssetRun([
            'bin/file-asset-lifecycle.php', '--status', '--file' => $asset['relative'],
            '--to' => 'ARCHIVED', '--actor' => 'admin', '--reason' => '归档核查',
        ]);
        check($archive['code'] === 0, '合法归档转换应成功：' . $archive['out']);
        $restore = v216AssetRun([
            'bin/file-asset-lifecycle.php', '--status', '--file' => $asset['relative'],
            '--to' => 'ACTIVE', '--actor' => 'admin', '--reason' => '解除归档',
        ]);
        check($restore['code'] === 0, '合法恢复转换应成功：' . $restore['out']);
    });

    test('v216-E：引用核对只读且孤儿文件不被删除', static function () use (&$created): void {
        $asset = v216AssetMake('orphan');
        $created[] = $asset['source'];
        $report = v216AssetRun(['bin/file-asset-lifecycle.php', '--references']);
        check($report['code'] === 0, '引用核对应成功：' . $report['out']);
        $decoded = json_decode($report['out'], true);
        check(is_array($decoded) && ($decoded['deletion_performed'] ?? true) === false, '核对不得执行删除');
        check(is_file($asset['source']), '孤儿候选文件必须保持存在');
        $classes = [];
        foreach ((array) ($decoded['samples'] ?? []) as $sample) {
            if (is_array($sample)) {
                $classes[(string) ($sample['class'] ?? '')] = true;
            }
        }
        check(isset($classes['orphan_candidate_review_required']), '应输出待人工核查分类');
    });

    test('v216-E：v2.1.5 文件审批令牌也不能重复使用', static function () use (&$created, &$targets, $approvalsFile, $governanceDir): void {
        $asset = v216AssetMake('legacy');
        $created[] = $asset['source'];
        $targets[] = $asset['target'];
        $token = 'v216-e-legacy-' . bin2hex(random_bytes(8));
        if (!is_dir($governanceDir)) {
            @mkdir($governanceDir, 0770, true);
        }
        file_put_contents($approvalsFile, (string) json_encode([
            $token => ['file' => $asset['relative'], 'sha256' => $asset['hash'], 'expires_at' => time() + 3600,
                'approver' => 'legacy-admin', 'reason' => '兼容测试'],
        ]));
        $exec = v216AssetRun([
            'bin/file-quarantine.php', '--execute', '--file' => $asset['relative'],
            '--approval' => $token, '--operator' => 'ci',
        ]);
        check($exec['code'] === 0, '兼容令牌首次执行应成功：' . $exec['out']);
        $row = Db::fetch('SELECT status, source FROM file_asset_approvals WHERE token_hash = ?', [hash('sha256', $token)]);
        check($row !== null && (string) $row['status'] === 'CONSUMED' && (string) $row['source'] === 'legacy',
            '兼容令牌也必须登记为数据库一次性消费');
        $rollback = v216AssetRun([
            'bin/file-quarantine.php', '--rollback', '--file' => $asset['relative'], '--operator' => 'ci',
        ]);
        check($rollback['code'] === 0, '兼容流程应可回滚：' . $rollback['out']);
        $reuse = v216AssetRun([
            'bin/file-quarantine.php', '--execute', '--file' => $asset['relative'],
            '--approval' => $token, '--operator' => 'ci',
        ]);
        check($reuse['code'] !== 0, '兼容令牌不得重复使用');
    });
} finally {
    foreach ($created as $source) {
        if (is_file($source)) {
            @unlink($source);
        }
    }
    foreach ($targets as $target) {
        if (is_file($target)) {
            @unlink($target);
        }
    }
    if ($hadApprovals && $originalApprovals !== null) {
        file_put_contents($approvalsFile, $originalApprovals);
    } elseif (is_file($approvalsFile)) {
        @unlink($approvalsFile);
    }
}
