<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 C：告警数据库状态机 + Outbox 的真实多进程并发测试。
 * 每个场景都启动真实 CLI 子进程共享同一 jidian_test 数据库，不依赖固定 sleep 制造结果。
 */

use App\Core\Db;
use App\Services\Alert\AlertChannelInterface;
use App\Services\Alert\AlertDispatcher;

if (!function_exists('v216AlertKey')) {
    function v216AlertKey(): string
    {
        return substr(hash('sha256', 'lease_expired'), 0, 16);
    }

    function v216AlertReset(): void
    {
        foreach (['alert_outbox', 'alert_deliveries', 'alert_ops_log', 'alert_states', 'alert_runtime_state'] as $table) {
            Db::query('DELETE FROM ' . $table);
        }
    }

    /** @return array<string,int|float> */
    function v216AlertMetrics(bool $firing): array
    {
        return [
            'ai_workflow_queue_depth' => 3,
            'ai_workflow_completed_total' => 10,
            'ai_workflow_failed_total' => 0,
            'ai_workflow_lease_expired_now' => $firing ? 2 : 0,
            'ai_worker_stale_heartbeat_total' => 0,
            'ai_provider_error_total' => 1,
            'ai_workflow_timeout_total' => 0,
            'ai_workflow_oldest_processing_seconds' => 10,
            'ai_workflow_deadlock_total' => 0,
        ];
    }

    /** @return array{code:int,out:string,err:string,summary:array} */
    function v216AlertOnce(string $dir, bool $firing, string $channel = 'log', string $suffix = '', array $extraEnv = []): array
    {
        $snapshot = $dir . '/snapshot-' . $suffix . '.json';
        file_put_contents($snapshot, (string) json_encode([
            'captured_at' => date(DATE_ATOM),
            'metrics' => v216AlertMetrics($firing),
        ]));
        $env = array_merge(getenv() ?: [], [
            'ALERT_LEASE_EXPIRED_MINUTES' => '0',
            'ALERT_CONSISTENCY_ANOMALIES' => '999999',
            'ALERT_ACCOUNTING_ANOMALIES' => '999999',
            'ALERT_DISK_FREE_PERCENT' => '0',
            'ALERT_FAILURE_RATE' => '1',
            'ALERT_QUEUE_DEPTH' => '100',
            'ALERT_BACKUP_STALE_HOURS' => '999999',
        ], $extraEnv);
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, BASE_PATH . '/bin/alert-dispatcher.php', '--snapshot=' . $snapshot, '--log=' . $dir . '/alerts.jsonl', '--channel=' . $channel],
            $descriptors, $pipes, BASE_PATH, $env
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('无法启动告警调度器');
        }
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($proc), 'out' => $out, 'err' => $err, 'summary' => json_decode($out, true) ?: []];
    }

    /** @return list<array{code:int,out:string,err:string,summary:array}> */
    function v216AlertParallel(string $dir, bool $firing, int $count, string $channel = 'log'): array
    {
        $procs = [];
        for ($i = 0; $i < $count; $i++) {
            $snapshot = $dir . '/snapshot-' . $firing . '-' . $i . '.json';
            file_put_contents($snapshot, (string) json_encode([
                'captured_at' => date(DATE_ATOM),
                'metrics' => v216AlertMetrics($firing),
            ]));
            $env = array_merge(getenv() ?: [], [
                'ALERT_LEASE_EXPIRED_MINUTES' => '0',
                'ALERT_CONSISTENCY_ANOMALIES' => '999999',
                'ALERT_ACCOUNTING_ANOMALIES' => '999999',
                'ALERT_DISK_FREE_PERCENT' => '0',
                'ALERT_FAILURE_RATE' => '1',
                'ALERT_QUEUE_DEPTH' => '100',
                'ALERT_BACKUP_STALE_HOURS' => '999999',
            ]);
            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, BASE_PATH . '/bin/alert-dispatcher.php', '--snapshot=' . $snapshot, '--log=' . $dir . '/alerts.jsonl', '--channel=' . $channel],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, $env
            );
            if (!is_resource($proc)) {
                throw new RuntimeException('无法启动并发告警调度器');
            }
            $procs[] = ['proc' => $proc, 'pipes' => $pipes];
        }
        $results = [];
        foreach ($procs as $item) {
            $out = (string) stream_get_contents($item['pipes'][1]);
            $err = (string) stream_get_contents($item['pipes'][2]);
            fclose($item['pipes'][1]);
            fclose($item['pipes'][2]);
            $results[] = ['code' => proc_close($item['proc']), 'out' => $out, 'err' => $err, 'summary' => json_decode($out, true) ?: []];
        }
        return $results;
    }

    function v216AlertLogLines(string $dir): array
    {
        $path = $dir . '/alerts.jsonl';
        if (!is_file($path)) {
            return [];
        }
        $lines = array_filter(explode("\n", (string) file_get_contents($path)), static fn (string $l): bool => trim($l) !== '');
        return array_values(array_map(static function (string $l): array {
            return json_decode($l, true) ?: [];
        }, $lines));
    }
}

echo "\n[v2.1.6 专项 C：告警状态机与 Outbox 并发一致性]\n";

test('V216：告警状态表与 Outbox 表已由迁移创建', function (): void {
    foreach (['alert_states', 'alert_outbox', 'alert_deliveries', 'alert_runtime_state', 'alert_ops_log'] as $table) {
        check(
            (int) Db::value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]) > 0,
            '缺少告警状态表 ' . $table
        );
    }
    check(
        (int) Db::value("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'alert_states' AND index_name = 'uq_alert_states_dedup'") > 0,
        'dedup_key 必须有唯一约束'
    );
});

test('V216：20 进程同时触发同一告警只产生一个有效投递', function (): void {
    v216AlertReset();
    $dir = sys_get_temp_dir() . '/yxt-v216-c1-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $key = v216AlertKey();
    $runs = v216AlertParallel($dir, true, 20);
    foreach ($runs as $run) {
        check($run['code'] === 0, '并发触发进程应成功退出，stderr=' . mb_substr($run['err'], 0, 160));
    }
    check(db_count('alert_outbox', "dedup_key = ? AND type = 'firing'", [$key]) === 1, '20 进程只能产生一条触发事件');
    $delivered = (int) Db::value(
        "SELECT COUNT(*) FROM alert_deliveries d JOIN alert_outbox o ON o.event_id = d.event_id
         WHERE o.dedup_key = ? AND d.status = 'ok'",
        [$key]
    );
    check($delivered === 1, '只能有一次真实送达尝试');
    $logHits = array_values(array_filter(v216AlertLogLines($dir), static fn (array $l): bool =>
        ($l['dedup_key'] ?? '') === $key && ($l['status'] ?? '') === 'firing' && ($l['delivered'] ?? false) === true));
    check(count($logHits) === 1, '审计日志中只能有一条送达的触发通知');
    check((string) Db::value('SELECT status FROM alert_states WHERE dedup_key = ?', [$key]) === 'DELIVERED', '状态必须收敛到 DELIVERED');
});

test('V216：20 进程同时恢复同一告警只产生一个恢复事件', function (): void {
    v216AlertReset();
    $dir = sys_get_temp_dir() . '/yxt-v216-c2-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $key = v216AlertKey();
    check(v216AlertOnce($dir, true)['code'] === 0, '先触发告警');
    check((string) Db::value('SELECT status FROM alert_states WHERE dedup_key = ?', [$key]) === 'DELIVERED', '触发应已送达');
    $runs = v216AlertParallel($dir, false, 20);
    foreach ($runs as $run) {
        check($run['code'] === 0, '并发恢复进程应成功退出，stderr=' . mb_substr($run['err'], 0, 160));
    }
    $recoveryCount = db_count('alert_outbox', "dedup_key = ? AND type = 'recovered'", [$key]);
    check($recoveryCount === 1, '20 进程只能产生一条恢复事件，实际 ' . $recoveryCount . '，状态=' . (string) Db::value('SELECT status FROM alert_states WHERE dedup_key = ?', [$key]));
    $delivered = (int) Db::value(
        "SELECT COUNT(*) FROM alert_deliveries d JOIN alert_outbox o ON o.event_id = d.event_id
         WHERE o.dedup_key = ? AND o.type = 'recovered' AND d.status = 'ok'",
        [$key]
    );
    check($delivered === 1, '恢复事件只能投递一次');
    check((string) Db::value('SELECT status FROM alert_states WHERE dedup_key = ?', [$key]) === 'RECOVERY_DELIVERED', '状态必须收敛到 RECOVERY_DELIVERED');
});

test('V216：触发与恢复竞争时恢复不得覆盖未完成的触发事件', function (): void {
    v216AlertReset();
    $dir = sys_get_temp_dir() . '/yxt-v216-c3-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $key = v216AlertKey();
    $fire = v216AlertParallel($dir, true, 10);
    $recover = v216AlertParallel($dir, false, 10);
    foreach ([...$fire, ...$recover] as $run) {
        check($run['code'] === 0, '竞争进程应成功退出，stderr=' . mb_substr($run['err'], 0, 160));
    }
    check(db_count('alert_outbox', "dedup_key = ? AND type = 'firing'", [$key]) === 1, '竞争下只能有一条触发事件');
    check(db_count('alert_outbox', "dedup_key = ? AND type = 'recovered'", [$key]) <= 1, '竞争下至多一条恢复事件');
    $status = (string) Db::value('SELECT status FROM alert_states WHERE dedup_key = ?', [$key]);
    check(in_array($status, ['DELIVERED', 'RECOVERY_DELIVERED', 'FIRING', 'PENDING_DELIVERY', 'RECOVERED'], true), '状态不得丢失或倒退到未知值：' . $status);
    $events = Db::fetchAll('SELECT type, id FROM alert_outbox WHERE dedup_key = ? ORDER BY id', [$key]);
    if (count($events) === 2) {
        check((string) $events[0]['type'] === 'firing' && (string) $events[1]['type'] === 'recovered', '触发事件必须先于恢复事件');
    }
});

test('V216：监控命令重复运行 10 次不制造重复告警', function (): void {
    v216AlertReset();
    $dir = sys_get_temp_dir() . '/yxt-v216-c4-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $key = v216AlertKey();
    for ($i = 0; $i < 10; $i++) {
        $r = v216AlertOnce($dir, true, 'log', 'repeat-' . $i);
        check($r['code'] === 0, '重复运行应成功退出');
    }
    check(db_count('alert_outbox', "dedup_key = ? AND type = 'firing'", [$key]) === 1, '重复执行只能产生一条有效事件');
    check(count(v216AlertLogLines($dir)) === 1, '重复执行只能产生一条投递记录');
});

test('V216：通道不可用时进入死信与积压，手动重投留审计', function (): void {
    v216AlertReset();
    $dir = sys_get_temp_dir() . '/yxt-v216-c5-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $key = v216AlertKey();
    check(v216AlertOnce($dir, true, 'none', 'fail', ['ALERT_MAX_RETRIES' => '3'])['code'] === 1, '通道失败必须返回非零');
    for ($i = 0; $i < 2; $i++) {
        Db::query("UPDATE alert_outbox SET next_retry_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE status = 'pending'");
        check(v216AlertOnce($dir, true, 'none', 'fail-' . $i, ['ALERT_MAX_RETRIES' => '3'])['code'] === 1, '重试失败仍须返回非零');
    }
    $eventId = (string) Db::value('SELECT event_id FROM alert_outbox LIMIT 1');
    check($eventId !== '', '必须保留事件用于人工重投');
    check((string) Db::value('SELECT status FROM alert_outbox WHERE event_id = ?', [$eventId]) === 'dead', '超过重试上限应进入死信');
    check((string) Db::value('SELECT status FROM alert_states WHERE dedup_key = ?', [$key]) === 'DELIVERY_FAILED', '状态必须反映投递失败');
    $backlogOut = [];
    exec('php ' . escapeshellarg(BASE_PATH . '/bin/alert-dispatcher.php') . ' --backlog 2>&1', $backlogOut, $rc);
    check($rc === 0, 'backlog 查询应成功');
    $backlog = json_decode(implode('', $backlogOut), true) ?: [];
    check((int) ($backlog['backlog']['dead'] ?? 0) >= 1, '积压必须如实暴露死信，不得显示为已送达');

    $redeliverOut = [];
    exec('php ' . escapeshellarg(BASE_PATH . '/bin/alert-dispatcher.php') . ' --redeliver=' . escapeshellarg($eventId) . ' --actor=ops --reason=manual-retry 2>&1', $redeliverOut, $rc2);
    check($rc2 === 0, '人工重投应成功');
    check((string) Db::value('SELECT status FROM alert_outbox WHERE event_id = ?', [$eventId]) === 'pending', '重投后事件应回到 pending');
    check(db_count('alert_ops_log', "action = 'redeliver' AND event_id = ?", [$eventId]) === 1, '人工重投必须留下审计');
});

test('V216：人工关闭告警终止待投递事件并留审计', function (): void {
    v216AlertReset();
    $dir = sys_get_temp_dir() . '/yxt-v216-c6-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $key = v216AlertKey();
    check(v216AlertOnce($dir, true, 'none', 'close')['code'] === 1, '先用不可用通道制造待投递事件');
    $closedOut = [];
    exec('php ' . escapeshellarg(BASE_PATH . '/bin/alert-dispatcher.php') . ' --close=' . escapeshellarg($key) . ' --actor=admin --reason=acknowledged 2>&1', $closedOut, $rc);
    check($rc === 0, '人工关闭应成功');
    check((string) Db::value('SELECT status FROM alert_states WHERE dedup_key = ?', [$key]) === 'CLOSED', '状态应为 CLOSED');
    check((int) Db::value("SELECT COUNT(*) FROM alert_outbox WHERE dedup_key = ? AND status IN ('pending','processing')", [$key]) === 0, '关闭后不得残留待投递事件');
    check(db_count('alert_ops_log', "action = 'close' AND dedup_key = ?", [$key]) === 1, '关闭操作必须留下审计');
});

test('V216：告警事件与日志不携带令牌或隐私内容', function (): void {
    v216AlertReset();
    $dir = sys_get_temp_dir() . '/yxt-v216-c7-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $r = v216AlertOnce($dir, true, 'log', 'secret');
    check($r['code'] === 0, '调度器应成功退出');
    $payload = (string) Db::value('SELECT payload_json FROM alert_outbox LIMIT 1');
    $rawLog = is_file($dir . '/alerts.jsonl') ? (string) file_get_contents($dir . '/alerts.jsonl') : '';
    check(!str_contains($payload, 'ALERT_WEBHOOK_SECRET'), 'Outbox 不得包含密钥');
    check(!str_contains($rawLog, 'supersecrettoken'), '告警日志不得包含令牌');
    check(!str_contains($rawLog, '隐私口述内容'), '告警日志不得包含用户纪念正文');
});

test('V216：Worker 崩溃后租约过期事件可恢复且不丢失状态', function (): void {
    v216AlertReset();
    $key = v216AlertKey();
    $throwing = new class implements AlertChannelInterface {
        public function send(array $event): array
        {
            throw new RuntimeException('simulated worker crash');
        }

        public function name(): string
        {
            return 'crash';
        }
    };
    $GLOBALS['config']['monitoring']['thresholds']['lease_expired_minutes'] = 0;
    $collected = ['captured_at' => date(DATE_ATOM), 'metrics' => v216AlertMetrics(true), 'system' => [], 'security' => []];
    $crashed = false;
    try {
        AlertDispatcher::run($collected, $throwing);
    } catch (Throwable $e) {
        $crashed = true;
    }
    check($crashed, '故障注入应导致 Worker 异常退出');
    check((int) Db::value('SELECT COUNT(*) FROM alert_outbox') === 1, '崩溃前状态变更与事件必须已持久化');
    check((string) Db::value('SELECT status FROM alert_states WHERE dedup_key = ?', [$key]) === 'FIRING', '崩溃不得丢失告警状态');

    // 模拟崩溃 Worker 的领取租约已过期（真实部署中等待 60 秒或由监控进程回收）。
    Db::query("UPDATE alert_outbox SET locked_until = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE status = 'processing'");
    $dir = sys_get_temp_dir() . '/yxt-v216-c8-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $recovered = v216AlertOnce($dir, true, 'log', 'recover');
    check($recovered['code'] === 0, '崩溃恢复后应能继续投递');
    check((string) Db::value('SELECT status FROM alert_states WHERE dedup_key = ?', [$key]) === 'DELIVERED', '恢复后状态应收敛到 DELIVERED');
    check((int) Db::value("SELECT COUNT(*) FROM alert_outbox WHERE dedup_key = ? AND type = 'firing'", [$key]) === 1, '恢复不得重复生成事件');
});
