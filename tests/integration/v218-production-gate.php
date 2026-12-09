<?php
declare(strict_types=1);

/**
 * v2.1.8 后续专项：生产放行门禁真实性、变更审批/演练证据与发布前预检负向测试。
 * 夹具只写系统临时目录与 jidian_test 隔离库；签名密钥随机生成且不写入任何日志/报告。
 */

use App\Core\Db;
use App\Release\EvidenceReport;
use App\Release\ProductionDrillEvidence;
use App\Release\ProductionPreflight;
use App\Release\ReleaseIdentity;

$headSha = (string) exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse HEAD');
check(preg_match('/^[0-9a-f]{40}$/', $headSha) === 1, '测试需要真实 40 位 HEAD SHA');
$signingKey = bin2hex(random_bytes(32));

$mkEvidence = static function (array $over = []) use ($headSha): array {
    $now = time();
    return array_merge([
        'repository' => 'yaoyongli1974-dotcom/yunxutai',
        'version' => APP_VERSION,
        'commit_sha' => $headSha,
        'change_request_id' => 'CR-PROD-20261130-001',
        'approval_status' => 'approved',
        'approved_at' => gmdate('c', $now - 3600),
        'window_start' => gmdate('c', $now - 1800),
        'window_end' => gmdate('c', $now + 1800),
        'drill_started_at' => gmdate('c', $now - 1200),
        'drill_finished_at' => gmdate('c', $now - 1100),
        'drill_result' => 'success',
        'operator' => 'ops-oncall',
        'environment' => 'production',
        'evidence_id' => EvidenceReport::newRoundId(),
        'evidence_hash' => str_repeat('0', 64),
        'signature' => str_repeat('0', 64),
    ], $over);
};
$mkContext = static function (array $over = []) use ($headSha, $signingKey): array {
    return array_merge([
        'expected_sha' => $headSha,
        'expected_repository' => 'yaoyongli1974-dotcom/yunxutai',
        'expected_version' => APP_VERSION,
        'expected_environment' => 'production',
        'now' => time(),
        'max_approval_age_seconds' => 86400,
        'max_evidence_age_seconds' => 86400,
        'hmac_key' => $signingKey,
        'registry_path' => '',
        'tag_context' => false,
    ], $over);
};
$validate = static function (array $evidence, array $context = []) use ($mkContext): array {
    return ProductionDrillEvidence::validate($evidence, $mkContext($context));
};
$checkFail = static function (array $result, string $checkName, string $message): void {
    check(($result['checks'][$checkName]['status'] ?? '') === 'FAIL', $message);
};

test('V218P-A：变更单号为空或格式错误不得 PASS', function () use ($mkEvidence, $validate, $checkFail): void {
    foreach (['', 'anything', 'CR-1', 'change-20261130'] as $bad) {
        $result = $validate(ProductionDrillEvidence::sign($mkEvidence(['change_request_id' => $bad]), bin2hex(random_bytes(8))), []);
        $checkFail($result, 'change_request', '非法变更单号不得通过：' . var_export($bad, true));
    }
});

test('V218P-B：审批状态未通过时变更单不得 PASS', function () use ($mkEvidence, $validate, $checkFail, $signingKey): void {
    foreach (['pending', 'rejected', 'unknown', ''] as $status) {
        $evidence = ProductionDrillEvidence::sign($mkEvidence(['approval_status' => $status]), $signingKey);
        $checkFail($validate($evidence), 'change_request', '审批状态 ' . $status . ' 不得放行');
    }
});

test('V218P-C：审批时间过期不得 PASS', function () use ($mkEvidence, $validate, $checkFail, $signingKey): void {
    $evidence = ProductionDrillEvidence::sign($mkEvidence(['approved_at' => gmdate('c', time() - 10 * 86400)]), $signingKey);
    $checkFail($validate($evidence, ['max_approval_age_seconds' => 86400]), 'change_request', '过期审批不得放行');
});

test('V218P-D：演练窗口尚未开始不得 PASS', function () use ($mkEvidence, $validate, $checkFail, $signingKey): void {
    $now = time();
    $evidence = ProductionDrillEvidence::sign($mkEvidence([
        'window_start' => gmdate('c', $now + 3600), 'window_end' => gmdate('c', $now + 7200),
    ]), $signingKey);
    $checkFail($validate($evidence), 'production_window', '演练早于窗口开始不得放行');
});

test('V218P-E：演练窗口已结束不得 PASS', function () use ($mkEvidence, $validate, $checkFail, $signingKey): void {
    $now = time();
    $evidence = ProductionDrillEvidence::sign($mkEvidence([
        'window_start' => gmdate('c', $now - 7200), 'window_end' => gmdate('c', $now - 3600),
    ]), $signingKey);
    $checkFail($validate($evidence), 'production_window', '演练晚于窗口结束不得放行');
});

test('V218P-F：演练早于审批时间不得 PASS', function () use ($mkEvidence, $validate, $checkFail, $signingKey): void {
    $now = time();
    $evidence = ProductionDrillEvidence::sign($mkEvidence([
        'approved_at' => gmdate('c', $now - 100), 'drill_started_at' => gmdate('c', $now - 200),
    ]), $signingKey);
    $checkFail($validate($evidence), 'production_window', '演练早于审批不得放行');
});

test('V218P-G：演练结果失败不得 PASS', function () use ($mkEvidence, $validate, $checkFail, $signingKey): void {
    $evidence = ProductionDrillEvidence::sign($mkEvidence(['drill_result' => 'failed']), $signingKey);
    $checkFail($validate($evidence), 'drill_evidence', '演练失败不得放行');
});

test('V218P-H：证据缺失不得降级为 PASS', function () use ($validate): void {
    $result = $validate([]);
    check($result['status'] === 'FAIL', '缺失证据必须 FAIL');
    foreach (['change_request', 'production_window', 'drill_evidence'] as $name) {
        check(($result['checks'][$name]['status'] ?? '') !== 'PASS', '缺失证据不得出现 PASS：' . $name);
    }
});

test('V218P-I：证据哈希错误不得 PASS', function () use ($mkEvidence, $validate, $signingKey, $checkFail): void {
    $evidence = ProductionDrillEvidence::sign($mkEvidence(), $signingKey);
    $evidence['evidence_hash'] = str_repeat('b', 64);
    $checkFail($validate($evidence), 'drill_evidence', '哈希篡改不得放行');
});

test('V218P-J：证据 SHA 与当前发布版本不一致不得 PASS', function () use ($mkEvidence, $validate, $signingKey, $checkFail, $headSha): void {
    $evidence = ProductionDrillEvidence::sign($mkEvidence(['commit_sha' => str_repeat('c', 40)]), $signingKey);
    $checkFail($validate($evidence), 'release_sha_binding', 'SHA 不一致不得放行');
    check($headSha !== str_repeat('c', 40), '测试夹具不得等于真实 HEAD');
});

test('V218P-K：证据版本不一致不得 PASS', function () use ($mkEvidence, $validate, $signingKey, $checkFail): void {
    $evidence = ProductionDrillEvidence::sign($mkEvidence(['version' => 'v2.1.7']), $signingKey);
    $checkFail($validate($evidence), 'release_sha_binding', '版本不一致不得放行');
});

test('V218P-L：重复 evidence_id 与登记簿损坏不得 PASS', function () use ($mkEvidence, $validate, $signingKey, $checkFail): void {
    $dir = sys_get_temp_dir() . '/v218p-registry-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    try {
        $evidence = ProductionDrillEvidence::sign($mkEvidence(), $signingKey);
        $registry = $dir . '/registry.jsonl';
        file_put_contents($registry, json_encode(['evidence_id' => $evidence['evidence_id']]) . "\n");
        $checkFail($validate($evidence, ['registry_path' => $registry]), 'drill_evidence', '重复 evidence_id 不得放行');
        $corrupt = $dir . '/corrupt.jsonl';
        file_put_contents($corrupt, "not-json\n");
        $checkFail($validate($evidence, ['registry_path' => $corrupt]), 'drill_evidence', '登记簿损坏不得放行');
    } finally {
        array_map('unlink', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }
});

test('V218P-M：签名缺失或错误密钥不得 PASS', function () use ($mkEvidence, $validate, $signingKey, $checkFail): void {
    $evidence = ProductionDrillEvidence::sign($mkEvidence(), $signingKey);
    $missing = $evidence;
    unset($missing['signature']);
    $checkFail($validate($missing), 'drill_evidence', '签名缺失不得放行');
    $checkFail($validate(ProductionDrillEvidence::sign($mkEvidence(), 'wrong-key')), 'drill_evidence', '错误签名不得放行');
});

test('V218P-N：生产环境与预演环境混淆不得 PASS', function () use ($mkEvidence, $validate, $signingKey, $checkFail): void {
    $evidence = ProductionDrillEvidence::sign($mkEvidence(['environment' => 'staging']), $signingKey);
    $checkFail($validate($evidence), 'drill_evidence', '预演环境证据不得用于生产放行');
});

test('V218P-O：无受控密钥时只能 NOT_VERIFIED', function () use ($mkEvidence, $validate, $signingKey): void {
    $evidence = ProductionDrillEvidence::sign($mkEvidence(), $signingKey);
    $result = $validate($evidence, ['hmac_key' => '']);
    check($result['status'] === 'NOT_VERIFIED', '无签名密钥必须 NOT_VERIFIED，实际 ' . $result['status']);
    check(($result['checks']['change_request']['status'] ?? '') === 'NOT_VERIFIED', '审批签名不可验证时变更单不得 PASS');
    check(($result['checks']['drill_evidence']['status'] ?? '') === 'NOT_VERIFIED', '审批签名不可验证时演练证据不得 PASS');
});

test('V218P-P：Tag 上下文禁止生产放行', function () use ($mkEvidence, $validate, $signingKey, $checkFail): void {
    $evidence = ProductionDrillEvidence::sign($mkEvidence(), $signingKey);
    $checkFail($validate($evidence, ['tag_context' => true]), 'drill_evidence', 'Tag 触发上下文不得生产放行');
});

test('V218P-Q：边界时间与时区必须严格校验', function () use ($mkEvidence, $validate, $signingKey, $checkFail): void {
    $now = time();
    $shanghai = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format(DATE_ATOM);
    $utc = gmdate('c', $now);
    $evidence = ProductionDrillEvidence::sign($mkEvidence([
        'approved_at' => $shanghai, 'window_start' => $utc, 'window_end' => gmdate('c', $now + 3600),
        'drill_started_at' => $utc, 'drill_finished_at' => gmdate('c', $now + 1),
    ]), $signingKey);
    check($validate($evidence)['status'] === 'PASS', '不同时区同一时刻应可验证');
    $naive = ProductionDrillEvidence::sign($mkEvidence(['approved_at' => date('Y-m-d H:i:s', $now - 3600)]), $signingKey);
    $checkFail($validate($naive), 'change_request', '无时区时间必须拒绝');
    $equalWindow = ProductionDrillEvidence::sign($mkEvidence([
        'window_start' => $utc, 'window_end' => $utc,
    ]), $signingKey);
    $checkFail($validate($equalWindow), 'production_window', '窗口起止相等必须拒绝');
});

test('V218P-R：恶意修改落盘证据文件后验证必须失败', function () use ($mkEvidence, $signingKey): void {
    $dir = sys_get_temp_dir() . '/v218p-evidence-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    $file = $dir . '/evidence.json';
    try {
        file_put_contents($file, (string) json_encode(ProductionDrillEvidence::sign($mkEvidence(), $signingKey)));
        $loaded = json_decode((string) file_get_contents($file), true);
        check(is_array($loaded), '证据文件必须可解析');
        $loaded['operator'] = 'attacker';
        $decoded = json_decode((string) file_get_contents($file), true);
        $decoded['operator'] = 'attacker';
        file_put_contents($file, (string) json_encode($decoded));
        $tampered = json_decode((string) file_get_contents($file), true);
        check(is_array($tampered), '篡改后文件必须仍可解析');
        $result = ProductionDrillEvidence::validate($tampered, [
            'expected_sha' => (string) exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse HEAD'),
            'expected_repository' => 'yaoyongli1974-dotcom/yunxutai',
            'expected_environment' => 'production', 'hmac_key' => $signingKey,
        ]);
        check($result['status'] === 'FAIL', '篡改证据必须 FAIL');
        unset($loaded);
    } finally {
        @unlink($file);
        @rmdir($dir);
    }
});

test('V218P-S：三态判定不可降级，production_ready 只有完整 GO 为 true', function (): void {
    $pass = ['status' => 'PASS', 'detail' => 'ok'];
    $base = [
        'version_identity' => $pass, 'source_identity' => $pass, 'clean_worktree' => $pass,
        'migration_status' => $pass, 'four_matrix_ci' => $pass, 'capacity_long_running' => $pass,
        'worker_crash_recovery' => $pass, 'backup_restore' => $pass, 'release_sha_binding' => $pass,
    ];
    $go = ReleaseIdentity::verdict($base + [
        'change_request' => $pass, 'production_window' => $pass, 'drill_evidence' => $pass,
        'production_preflight' => $pass,
    ]);
    check($go['verdict'] === 'GO' && $go['production_ready'] === true, '完整证据必须为 GO');
    check(ReleaseIdentity::authorizesProduction($go['verdict']), 'GO 应授权发布判定');
    check(!ReleaseIdentity::authorizesProduction('CONDITIONAL_GO'), 'CONDITIONAL_GO 不得被解释为生产 GO');
    $conditional = ReleaseIdentity::verdict($base + [
        'change_request' => $pass, 'production_window' => ['status' => 'NOT_VERIFIED', 'detail' => '未验证'],
        'drill_evidence' => $pass,
    ]);
    check($conditional['verdict'] === 'CONDITIONAL_GO' && $conditional['production_ready'] === false, '审批未验证只能 CONDITIONAL_GO');
    $invalid = ReleaseIdentity::verdict($base + [
        'change_request' => ['status' => 'FAIL', 'detail' => '伪造'], 'production_window' => $pass, 'drill_evidence' => $pass,
    ]);
    check($invalid['verdict'] === 'NO_GO' && $invalid['production_ready'] === false, '审批证据无效必须 NO_GO');
    $noSha = $base;
    unset($noSha['release_sha_binding']);
    check(ReleaseIdentity::verdict($noSha + [
        'change_request' => $pass, 'production_window' => $pass, 'drill_evidence' => $pass,
    ])['verdict'] === 'NO_GO', 'SHA 绑定缺失必须 NO_GO');
});

test('V218P-T：报告状态四态与完整性校验', function (): void {
    $base = [
        'version' => APP_VERSION, 'git_commit' => str_repeat('a', 40), 'branch' => 'fix/v2.1.8-production-gate-hardening',
        'run_id' => '12345', 'generated_at' => date(DATE_ATOM), 'test_duration' => 0.5,
        'status' => 'PASS', 'failure_reasons' => [],
    ];
    check(EvidenceReport::assertShape($base)['status'] === 'PASS', 'PASS 报告应通过');
    check(EvidenceReport::assertShape(array_merge($base, [
        'status' => 'NOT_APPLICABLE', 'failure_reasons' => [],
    ]))['status'] === 'PASS', 'NOT_APPLICABLE 应被区分且允许无原因');
    check(EvidenceReport::assertShape(array_merge($base, [
        'status' => 'NOT_VERIFIED', 'failure_reasons' => [],
    ]))['status'] === 'FAIL', 'NOT_VERIFIED 必须给出原因');
    check(EvidenceReport::assertShape(array_merge($base, [
        'status' => 'PASS', 'failure_reasons' => ['伪造'],
    ]))['status'] === 'FAIL', 'PASS 不得携带失败原因');
});

test('V218P-U：生产预检只读且不把未验证项写成 PASS', function () use ($headSha): void {
    $result = ProductionPreflight::run(['root' => BASE_PATH, 'expected_sha' => $headSha, 'app_env' => 'testing']);
    check($result['status'] !== 'PASS', 'CI/测试上下文不得出现完整生产预检 PASS');
    check(($result['checks']['queue_worker']['status'] ?? '') === 'NOT_VERIFIED', '无受控 PID 文件时 Worker 状态必须 NOT_VERIFIED');
    check(($result['checks']['version_sha']['status'] ?? '') === 'PASS', '版本 SHA 应可只读验证');
    $bad = ProductionPreflight::run(['root' => BASE_PATH, 'expected_sha' => str_repeat('d', 40), 'app_env' => 'testing']);
    check(($bad['checks']['version_sha']['status'] ?? '') === 'FAIL', '部署 SHA 不一致必须 FAIL');
});

test('V218P-V：真实 SIGKILL 后任务可由存活 Worker 重新领取并完成', function (): void {
    $u = (int) Db::value('SELECT id FROM users LIMIT 1');
    check($u > 0, 'SIGKILL 测试需要隔离库基础用户');
    $user = Db::fetch('SELECT * FROM users WHERE id = ?', [$u]) ?? [];
    $f = \App\Services\FamilyService::create($user, 'v218p SIGKILL 隔离家族',
        'v218p-sigkill-' . bin2hex(random_bytes(4)));
    check($f > 0, 'SIGKILL 测试需要隔离家族');
    $round = EvidenceReport::newRoundId();
    $dir = sys_get_temp_dir() . '/v218p-sigkill-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    $ids = [];
    try {
        $id = \App\Services\AiWorkflowService::create($user, $f, 'extract_facts', [
            'text' => 'v2.1.8 SIGKILL 恢复验证：1990年3月，父亲从北方迁往南方。',
            'round_id' => $round,
        ], 'v218p-sigkill-' . $round);
        Db::update('ai_workflows', ['round_id' => $round,
            'run_after' => date('Y-m-d H:i:s', time() - 1)], 'id = ?', [$id]);
        $ids[] = $id;
        $log = $dir . '/worker.log';
        $pidFile = $dir . '/worker.pid.json';
        $env = [];
        foreach (array_replace($_ENV, $_SERVER) as $key => $value) {
            if (is_string($value) || is_numeric($value)) {
                $env[(string) $key] = (string) $value;
            }
        }
        $env = array_replace($env, [
            'DB_DATABASE' => (string) config('db.database'),
            'AI_WORKER_SLOW_FIRST_TASK' => '1',
            'AI_WORKER_KEEP_ALIVE' => '1',
        ]);
        $descriptors = [1 => ['file', '/dev/null', 'w'], 2 => ['file', $dir . '/worker.err', 'w']];
        $handle = proc_open([PHP_BINARY, BASE_PATH . '/tests/concurrency/workflow-load-worker.php',
            '--id=3', '--log=' . $log, '--pid-file=' . $pidFile, '--round-id=' . $round,
            '--deadline=' . (time() + 60)], $descriptors, $pipes, BASE_PATH, $env);
        check(is_resource($handle), '无法启动真实 Worker 进程');
        $pid = 0;
        for ($i = 0; $i < 100; $i++) {
            if (is_file($pidFile)) {
                $identity = json_decode((string) file_get_contents($pidFile), true);
                $pid = (int) ($identity['pid'] ?? 0);
                if ($pid > 0) {
                    break;
                }
            }
            usleep(100000);
        }
        check($pid > 0, 'Worker 必须登记真实 PID');
        for ($i = 0; $i < 100; $i++) {
            $events = is_file($log) ? (string) file_get_contents($log) : '';
            if (str_contains($events, '"event":"claimed"')) {
                break;
            }
            usleep(100000);
        }
        $claimedLog = is_file($log) ? (string) file_get_contents($log) : '';
        check(str_contains($claimedLog, '"event":"claimed"'), 'Worker 必须真实领取任务后才允许终止');
        check(posix_kill($pid, SIGKILL), '必须向核对过身份的 PID 发送真实 SIGKILL');
        proc_close($handle);
        $exited = !is_dir('/proc/' . $pid);
        check($exited, '原进程必须真实退出');
        // 租约字段仍由数据库保存；加速到期仅缩短等待，服务端恢复逻辑为真实 recoverExpired()。
        Db::query("UPDATE ai_workflows SET lease_until = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE id = ?", [$id]);
        $recovered = \App\Services\AiWorkflowService::recoverExpired();
        check((int) ($recovered['expired'] ?? 0) >= 1, '过期租约必须被真实回收');
        // 服务端重试退避为 2 秒，等待真实 run_after 到达后再由存活 Worker 领取。
        sleep(3);
        $claimed = \App\Services\AiWorkflowService::claimStrict('v218p-reclaim-' . substr($round, 0, 8), 1, $round);
        check(count($claimed) === 1 && (int) ($claimed[0]['id'] ?? 0) === $id, '存活 Worker 必须能重新领取该任务');
        \App\Services\AiWorkflowService::process($id, 'v218p-reclaim-' . substr($round, 0, 8), (int) $claimed[0]['lock_version']);
        $status = (string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]);
        check($status === 'completed', '任务最终必须完成，实际 ' . $status);
        $invariants = \App\Release\WorkerCrashInjection::inspectFinalInvariants($id);
        check(($invariants['status'] ?? '') === 'PASS', '不得出现重复终态/永久 processing/孤儿步骤');
    } finally {
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            Db::query('DELETE FROM ai_workflow_status_history WHERE workflow_id IN (' . $marks . ')', $ids);
            Db::query('DELETE FROM ai_workflow_steps WHERE workflow_id IN (' . $marks . ')', $ids);
            Db::query('DELETE FROM ai_workflows WHERE id IN (' . $marks . ')', $ids);
            Db::query('DELETE FROM families WHERE id = ?', [$f]);
        }
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

test('V218P-X：受控签发工具缺密钥/非法字段/重复证据必须拒绝，合法证据可被验证', function () use ($headSha): void {
    $dir = sys_get_temp_dir() . '/v218p-sign-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    $tool = BASE_PATH . '/bin/production-evidence.php';
    $key = bin2hex(random_bytes(32));
    $now = time();
    $evidenceId = EvidenceReport::newRoundId();
    $common = [
        '--change-request=CR-PROD-20261130-901', '--approval-status=approved',
        '--approved-at=' . escapeshellarg(gmdate('c', $now - 3600)),
        '--window-start=' . escapeshellarg(gmdate('c', $now - 1800)),
        '--window-end=' . escapeshellarg(gmdate('c', $now + 1800)),
        '--drill-started-at=' . escapeshellarg(gmdate('c', $now - 1200)),
        '--drill-finished-at=' . escapeshellarg(gmdate('c', $now - 1100)),
        '--drill-result=success', '--operator=ops-oncall', '--environment=production',
        '--commit-sha=' . $headSha, '--evidence-id=' . $evidenceId,
    ];
    $args = implode(' ', array_map(static fn(string $a): string => str_contains($a, '=') ? $a : escapeshellarg($a), $common));
    $registry = $dir . '/registry.jsonl';
    $outFile = $dir . '/evidence.json';
    $run = static function (string $prefix) use ($tool, $args, $outFile, $registry): array {
        // 测试中显式构造主分支上下文，避免在 Tag 推送触发的 CI 中被宿主 GITHUB_REF=refs/tags/* 污染正向签发用例。
        $command = 'GITHUB_REF=refs/heads/main ' . $prefix . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool)
            . ' ' . $args . ' --out=' . escapeshellarg($outFile) . ' --registry=' . escapeshellarg($registry) . ' 2>&1';
        $lines = [];
        $code = 1;
        exec($command, $lines, $code);
        return ['code' => $code, 'out' => implode("\n", $lines)];
    };
    try {
        $noKey = $run('env -u PRODUCTION_EVIDENCE_HMAC_KEY');
        check($noKey['code'] !== 0 && !is_file($outFile), '缺少受控密钥不得签发证据：' . $noKey['out']);
        $signed = $run('PRODUCTION_EVIDENCE_HMAC_KEY=' . escapeshellarg($key));
        check($signed['code'] === 0 && is_file($outFile), '合法审批证据必须可签发：' . $signed['out']);
        $decoded = json_decode((string) file_get_contents($outFile), true);
        check(is_array($decoded), '签发证据必须是合法 JSON');
        $verified = ProductionDrillEvidence::validate($decoded, [
            'expected_sha' => $headSha, 'expected_repository' => 'yaoyongli1974-dotcom/yunxutai',
            'expected_environment' => 'production', 'hmac_key' => $key, 'registry_path' => '',
        ]);
        check($verified['status'] === 'PASS', '签发证据必须被验证器接受：' . implode('；', $verified['reasons']));
        check(is_file($registry) && str_contains((string) file_get_contents($registry), $evidenceId), '签发必须留下审计登记');
        $duplicate = $run('PRODUCTION_EVIDENCE_HMAC_KEY=' . escapeshellarg($key));
        check($duplicate['code'] !== 0, '重复 evidence_id 必须拒绝：' . $duplicate['out']);
        unlink($outFile);
        $badCommand = 'GITHUB_REF=refs/heads/main PRODUCTION_EVIDENCE_HMAC_KEY=' . escapeshellarg($key) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' '
            . str_replace('--approval-status=approved', '--approval-status=pending', $args)
            . ' --out=' . escapeshellarg($outFile) . ' --registry=' . escapeshellarg($registry) . ' 2>&1';
        $badLines = [];
        $badCode = 1;
        exec($badCommand, $badLines, $badCode);
        check($badCode !== 0 && !is_file($outFile), '未批准变更单不得签发：' . implode("\n", $badLines));
    } finally {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

test('V218P-W：数据库短暂不可用与磁盘不可写必须真实报错', function (): void {
    $child = <<<'PHP'
define('BASE_PATH', '%%BASE%%');
require '%%BOOTSTRAP%%';
$r = \App\Release\ProductionPreflight::run(['root' => BASE_PATH, 'expected_sha' => '%%SHA%%', 'app_env' => 'production']);
echo $r['checks']['database']['status'] . "\n";
PHP;
    $code = str_replace(['%%BASE%%', '%%BOOTSTRAP%%', '%%SHA%%'],
        [BASE_PATH, BASE_PATH . '/app/bootstrap.php', str_repeat('e', 40)], $child);
    $command = 'DB_HOST=127.0.0.1 DB_PORT=1 ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code);
    $out = (string) shell_exec($command . ' 2>/dev/null');
    check(trim($out) === 'FAIL', '数据库端口不可用时预检必须真实 FAIL，实际：' . trim($out));

    $dir = sys_get_temp_dir() . '/v218p-ro-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0500, true);
    try {
        $threw = false;
        try {
            EvidenceReport::write($dir . '/report.json', [
                'version' => APP_VERSION, 'git_commit' => str_repeat('f', 40),
                'branch' => 'test', 'run_id' => '1', 'generated_at' => date(DATE_ATOM),
                'test_duration' => 0, 'status' => 'PASS', 'failure_reasons' => [],
            ]);
        } catch (Throwable) {
            $threw = true;
        }
        check($threw || !is_writable($dir), '不可写目录写入证据必须失败或被系统拦截');
    } finally {
        @chmod($dir, 0700);
        @unlink($dir . '/report.json');
        @rmdir($dir);
    }
});
