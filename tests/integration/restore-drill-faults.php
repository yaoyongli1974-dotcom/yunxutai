<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 F：真实数据库 + 文件联合恢复演练与故障注入。
 * 使用测试库 jidian_test 的独立备份；所有恢复目标均为隔离库/隔离目录，源备份只读。
 */

$drillKey = 'ci-only-v216-drill-key-0123456789';

if (!function_exists('v216DrillRun')) {
    /** @return array{code:int,out:string} */
    function v216DrillRun(array $command, array $extraEnv = []): array
    {
        $prefix = '';
        foreach ($extraEnv as $key => $value) {
            $prefix .= $key . '=' . escapeshellarg((string) $value) . ' ';
        }
        $cmd = $prefix;
        foreach ($command as $part) {
            $cmd .= escapeshellarg((string) $part) . ' ';
        }
        $lines = [];
        $code = 0;
        exec($cmd . ' 2>&1', $lines, $code);
        return ['code' => $code, 'out' => implode("\n", $lines)];
    }

    function v216DrillTemp(string $tag): string
    {
        $dir = sys_get_temp_dir() . '/v216-f-restore-drill-' . $tag . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        return $dir;
    }

    function v216DrillCleanup(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /** @return array{code:int,out:string,backup:string} */
    function v216DrillBackup(): array
    {
        $result = v216DrillRun([PHP_BINARY, BASE_PATH . '/bin/backup.php', '--keep=3'], ['BACKUP_ENCRYPTION_KEY' => 'ci-only-v216-drill-key-0123456789']);
        if ($result['code'] !== 0 || !preg_match('/备份完成：(\S+)/u', $result['out'], $match)) {
            return ['code' => 1, 'out' => $result['out'], 'backup' => ''];
        }
        return ['code' => 0, 'out' => $result['out'], 'backup' => $match[1]];
    }

    function v216DrillReport(string $dir): ?array
    {
        $path = $dir . '/restore-drill-report.json';
        $raw = is_file($path) ? file_get_contents($path) : false;
        $report = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($report) ? $report : null;
    }
}

test('v216-F：备份清单覆盖数据库类型、迁移版本、文件数量与完整对象列表', function () use ($drillKey): void {
    $created = v216DrillBackup();
    check($created['code'] === 0, '测试备份创建成功：' . $created['out']);
    $backup = $created['backup'];
    if ($backup === '') {
        return;
    }
    try {
        $raw = file_get_contents($backup . '/manifest.json');
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        check(is_array($manifest), 'manifest 可解析');
        check(($manifest['backup_status'] ?? null) === 'completed', '备份状态标记完成');
        check(in_array(($manifest['database_type'] ?? null), ['mysql', 'mariadb'], true), '数据库类型已记录');
        check(is_string($manifest['schema_version'] ?? null) && $manifest['schema_version'] !== '', '迁移版本已记录');
        check(is_int($manifest['file_count'] ?? null) && ($manifest['file_count'] ?? 0) >= 0, '文件数量已记录');
        check(is_int($manifest['total_bytes'] ?? null) && ($manifest['total_bytes'] ?? 0) >= 0, '文件总字节已记录');
        check(is_array($manifest['file_manifest'] ?? null), '文件清单存在');
        $objects = array_column($manifest['backup_objects'] ?? [], 'object');
        foreach (['user_uploads', 'verification_documents', 'database_schema_and_data', 'file_asset_metadata', 'ai_generated_files'] as $object) {
            check(in_array($object, $objects, true), '备份对象覆盖：' . $object);
        }
        check(array_key_exists('config-snapshot.json', $manifest['files'] ?? []), '非敏感配置快照纳入备份');
    } finally {
        v216DrillCleanup($backup);
    }
});

test('v216-F：真实隔离库与文件联合恢复 PASS，记录 RPO/RTO 与归档检查', function () use ($drillKey): void {
    $created = v216DrillBackup();
    check($created['code'] === 0, '测试备份创建成功');
    $backup = $created['backup'];
    if ($backup === '') {
        return;
    }
    $dir = v216DrillTemp('pass');
    try {
        $result = v216DrillRun([
            PHP_BINARY, BASE_PATH . '/bin/restore-drill.php',
            '--backup=' . $backup,
            '--database=jidian_restore_drill_v216_pass',
            '--restore-dir=' . $dir,
            '--rpo-hours=24', '--rto-hours=4', '--recreate',
        ], ['BACKUP_ENCRYPTION_KEY' => $drillKey]);
        check($result['code'] === 0, '联合恢复演练 PASS：' . $result['out']);
        $report = v216DrillReport($dir);
        check(is_array($report), '演练报告已生成');
        check(($report['status'] ?? null) === 'PASS', '报告状态为 PASS');
        check(array_key_exists('rpo_seconds_measured', $report) && is_int($report['rpo_seconds_measured']), 'RPO 实测记录存在');
        check(array_key_exists('rto_seconds', $report) && is_int($report['rto_seconds']), 'RTO 实测记录存在');
        check(($report['rpo_met'] ?? false) === true && ($report['rto_met'] ?? false) === true, 'RPO/RTO 目标判断有实测依据');
        check(($report['snapshot_differences'] ?? null) === [], '业务快照一致');
        $archives = $report['backup_objects']['archive_inspection'] ?? [];
        check(count($archives) >= 1 && ($archives[0]['entries'] ?? 0) > 0, '归档经过条目级安全校验');
        check(($report['file_hash_check']['matched'] ?? 0) > 0, '恢复文件哈希核对通过');
        $evidenceDir = BASE_PATH . '/storage/logs/v216';
        if (!is_dir($evidenceDir) && !mkdir($evidenceDir, 0775, true) && !is_dir($evidenceDir)) {
            throw new RuntimeException('无法创建灾备证据目录');
        }
        copy($dir . '/restore-drill-report.json', $evidenceDir . '/restore-drill-ci-report.json');
    } finally {
        v216DrillCleanup($dir);
        v216DrillCleanup($backup);
    }
});

test('v216-F：故障注入导致演练失败且源备份未被篡改', function () use ($drillKey): void {
    $created = v216DrillBackup();
    check($created['code'] === 0, '测试备份创建成功');
    $backup = $created['backup'];
    if ($backup === '') {
        return;
    }
    $manifestBefore = (string) hash_file('sha256', $backup . '/manifest.json');
    $cases = [
        'BEFORE_DB' => ['jidian_restore_drill_v216_f1', 'E_INJECTED'],
        'MISSING_KEY' => ['jidian_restore_drill_v216_f2', 'E_AUTH'],
        'CORRUPT_BACKUP' => ['jidian_restore_drill_v216_f3', 'E_AUTH'],
        'MISSING_FILE' => ['jidian_restore_drill_v216_f4', 'E_FILE_HASH'],
        'HASH_MISMATCH' => ['jidian_restore_drill_v216_f5', 'E_FILE_HASH'],
        'MIGRATION_MISMATCH' => ['jidian_restore_drill_v216_f6', 'E_INJECTED'],
        'DISK_FULL' => ['jidian_restore_drill_v216_f7', 'E_INJECTED'],
    ];
    try {
        foreach ($cases as $scenario => [$targetDb, $expectedCode]) {
            $dir = v216DrillTemp('inject-' . $scenario);
            try {
                $env = ['BACKUP_ENCRYPTION_KEY' => $drillKey];
                if ($scenario === 'MISSING_KEY') {
                    unset($env['BACKUP_ENCRYPTION_KEY']);
                    $env['BACKUP_ENCRYPTION_KEY'] = '';
                }
                $result = v216DrillRun([
                    PHP_BINARY, BASE_PATH . '/bin/restore-drill.php',
                    '--backup=' . $backup,
                    '--database=' . $targetDb,
                    '--restore-dir=' . $dir,
                    '--inject=' . $scenario,
                    '--recreate',
                ], $env);
                check($result['code'] !== 0, $scenario . ' 演练按预期失败');
                check(str_contains($result['out'], $expectedCode), $scenario . ' 返回错误码 ' . $expectedCode);
                $report = v216DrillReport($dir);
                check(($report['status'] ?? null) === 'FAIL', $scenario . ' 报告标记 FAIL，未误报 PASS');
            } finally {
                v216DrillCleanup($dir);
            }
        }
        check(hash_file('sha256', $backup . '/manifest.json') === $manifestBefore, '故障注入后源备份清单未改变');
    } finally {
        v216DrillCleanup($backup);
    }
});
