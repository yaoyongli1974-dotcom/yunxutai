<?php
declare(strict_types=1);

/**
 * v2.1.5 人工审批隔离与回滚测试。
 * 仅使用本测试自建的临时文件，不触碰任何真实用户资产。
 */

$root = dirname(__DIR__, 2);
$uploads = $root . '/storage/uploads';
$governance = $root . '/storage/governance';
$approvalsFile = $governance . '/approvals.json';
$relative = 'v215-quarantine-test-' . bin2hex(random_bytes(5)) . '.txt';
$source = $uploads . '/' . $relative;
$content = 'v2.1.5 quarantine test payload ' . bin2hex(random_bytes(8));
$hash = hash('sha256', $content);
$token = 'approval-' . bin2hex(random_bytes(8));

$hadApprovals = is_file($approvalsFile);
$originalApprovals = $hadApprovals ? (string) file_get_contents($approvalsFile) : null;
if (!is_dir($governance)) {
    @mkdir($governance, 0770, true);
}
file_put_contents($source, $content);
file_put_contents($approvalsFile, (string) json_encode([
    $token => ['file' => $relative, 'sha256' => $hash, 'expires_at' => time() + 3600],
]));

$run = static function (array $args) use ($root): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/file-quarantine.php');
    foreach ($args as $key => $value) {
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
    return [$code, implode("\n", $out)];
};

try {
    test('v215：隔离计划只读且输出 SHA-256', static function () use ($run, $source, $relative, $hash): void {
        [$code, $out] = $run(['--plan', '--file' => $relative]);
        check($code === 0, '计划模式应成功：' . $out);
        check(str_contains($out, $hash), '计划应包含 SHA-256');
        check(is_file($source), '计划模式不得移动文件');
    });

    test('v215：无审批令牌无法隔离文件', static function () use ($run, $relative, $source): void {
        [$code] = $run(['--execute', '--file' => $relative, '--operator' => 'ci']);
        check($code === 2, '缺少审批令牌必须拒绝');
        check(is_file($source), '未审批文件必须保持原位');
    });

    test('v215：审批后隔离保留哈希并可回滚', static function () use ($run, $root, $relative, $source, $token, $hash): void {
        [$code, $out] = $run([
            '--execute', '--file' => $relative, '--approval' => $token, '--operator' => 'ci',
        ]);
        check($code === 0, '审批隔离应成功：' . $out);
        check(!is_file($source), '隔离后原路径应无文件');
        $target = $root . '/storage/quarantine/' . substr($hash, 0, 2) . '/' . basename($relative);
        check(is_file($target), '隔离文件应存在');
        check((string) @hash_file('sha256', $target) === $hash, '隔离后 SHA-256 必须一致');

        [$code, $out] = $run(['--rollback', '--file' => $relative, '--operator' => 'ci']);
        check($code === 0, '回滚应成功：' . $out);
        check(is_file($source), '回滚后原路径应恢复');
        check((string) @hash_file('sha256', $source) === $hash, '回滚后 SHA-256 必须一致');
    });
} finally {
    if (is_file($source)) {
        @unlink($source);
    }
    $target = $root . '/storage/quarantine/' . substr($hash, 0, 2) . '/' . basename($relative);
    if (is_file($target)) {
        @unlink($target);
    }
    if ($hadApprovals && $originalApprovals !== null) {
        file_put_contents($approvalsFile, $originalApprovals);
    } elseif (is_file($approvalsFile)) {
        @unlink($approvalsFile);
    }
}
