<?php
declare(strict_types=1);

namespace App\Release;

use App\Core\Db;
use App\Services\AiWorkflowService;

/**
 * v2.1.7 长跑压测的崩溃注入取证工具。
 *
 * 只做三件事：读取 Worker 注册表并严格核对进程身份、向已核对的进程发 SIGTERM 并确认真实退出、
 * 通过既有 AiWorkflowService::recoverExpired() API 取证租约恢复。不修改任何队列/状态机实现。
 */
final class WorkerCrashInjection
{
    /** 读取编排器写出的 worker-registry.json；文件缺失或内容非法时返回空数组。 */
    public static function readRegistry(string $path): array
    {
        if ($path === '' || !is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /**
     * 读取当前进程的不可变指纹：/proc/<pid>/stat 字段 22（starttime）与内核 boot_id。
     * PID 被复用时 starttime/boot_id 必然变化，据此禁止向错误进程发送信号。
     *
     * @return array{starttime:string,boot_id:string}|null
     */
    public static function procFingerprint(int $pid): ?array
    {
        if ($pid <= 0) {
            return null;
        }
        $statRaw = @file_get_contents('/proc/' . $pid . '/stat');
        if (!is_string($statRaw)) {
            return null;
        }
        $close = strrpos($statRaw, ')');
        if ($close === false) {
            return null;
        }
        $fields = preg_split('/\s+/', trim(substr($statRaw, $close + 1))) ?: [];
        $starttime = $fields[19] ?? ''; // 字段 22：comm 之后的第 20 个值（索引 19）
        if ($starttime === '') {
            return null;
        }
        $bootRaw = @file_get_contents('/proc/sys/kernel/random/boot_id');
        $bootId = is_string($bootRaw) ? trim($bootRaw) : '';
        return ['starttime' => (string) $starttime, 'boot_id' => $bootId];
    }

    /** 判断租约是否已真实过期；未来的租约绝不允许被当作已过期。 */
    public static function leaseIsExpired(?string $leaseUntil, int $now): bool
    {
        if ($leaseUntil === null || $leaseUntil === '') {
            return false;
        }
        $expiry = strtotime($leaseUntil);
        return $expiry !== false && $expiry <= $now;
    }

    /**
     * 严格核对 Worker 身份：字段完整、round id/tag 一致、脚本为绝对路径，
     * /proc/<pid>/cmdline 同时出现脚本路径、匹配的 --id=<n> 与 --round-tag=<tag>，
     * 且注册表记录的 starttime/boot_id 与当前进程一致（PID 复用检测）。
     * 任何一项不可确认都返回 false，调用方必须 FAIL 且禁止发送信号。
     */
    public static function verifyIdentity(array $worker, string $scriptPath, string $roundTag, string $roundId = ''): bool
    {
        $workerId = $worker['worker_id'] ?? null;
        $pid = $worker['pid'] ?? null;
        $script = $worker['script'] ?? null;
        $tag = $worker['round_tag'] ?? null;
        if (!is_string($workerId) || $workerId === '') {
            return false;
        }
        if (!is_int($pid) || $pid <= 0) {
            return false;
        }
        if (!is_string($tag) || $tag !== $roundTag) {
            return false;
        }
        if ($roundId !== '') {
            if (!EvidenceReport::isUuid($roundId) || (string) ($worker['round_id'] ?? '') !== $roundId) {
                return false;
            }
        }
        if (!is_string($script) || !str_starts_with($script, '/') || !str_ends_with($script, 'workflow-load-worker.php')) {
            return false;
        }
        if ($scriptPath !== '') {
            $expected = realpath($scriptPath);
            if ($expected !== false && $script !== $expected) {
                return false;
            }
        }
        // 从 worker_id 中提取数字 id：v214-load-<id>[-<round-tag>]。
        if (preg_match('/^v214-load-(\d+)(?:-|$)/', $workerId, $m) !== 1) {
            return false;
        }
        $statPath = '/proc/' . $pid . '/stat';
        if (!is_file($statPath)) {
            return false;
        }
        $fingerprint = self::procFingerprint($pid);
        if ($fingerprint === null) {
            return false;
        }
        $expectedStart = $worker['proc_starttime'] ?? null;
        if ($expectedStart !== null && (string) $expectedStart !== $fingerprint['starttime']) {
            return false; // PID 被复用或注册表已被篡改
        }
        $expectedBoot = $worker['boot_id'] ?? null;
        if (is_string($expectedBoot) && $expectedBoot !== '' && $expectedBoot !== $fingerprint['boot_id']) {
            return false; // 系统重启后 PID 可能复用
        }
        $cmdRaw = @file_get_contents('/proc/' . $pid . '/cmdline');
        if (!is_string($cmdRaw) || $cmdRaw === '') {
            return false;
        }
        $parts = [];
        foreach (explode("\0", $cmdRaw) as $part) {
            if ($part !== '') {
                $parts[] = $part;
            }
        }
        if ($parts === []) {
            return false;
        }
        if (!in_array($script, $parts, true)) {
            return false;
        }
        if (!in_array('--id=' . $m[1], $parts, true)) {
            return false;
        }
        if (!in_array('--round-tag=' . $roundTag, $parts, true)) {
            return false;
        }
        if ($roundId !== '' && !in_array('--round-id=' . $roundId, $parts, true)) {
            return false;
        }
        return true;
    }

    /**
     * 对已核对身份的 Worker 发送 SIGTERM，并轮询确认进程确实退出。
     * 绝不因为 kill 命令执行过就返回 PASS。
     *
     * @return array<string,mixed>
     */
    public static function signalAndWait(
        array $worker,
        string $scriptPath,
        string $roundTag,
        int $timeoutSeconds = 15,
        string $roundId = ''
    ): array {
        $workerId = is_string($worker['worker_id'] ?? null) ? $worker['worker_id'] : '';
        $pid = is_int($worker['pid'] ?? null) ? $worker['pid'] : 0;
        $result = [
            'worker_id' => $workerId,
            'worker_pid' => $pid,
            'round_tag' => $roundTag,
            'round_id' => $roundId,
            'identity_verified' => false,
            'identity_reverified_before_signal' => false,
            'identity_fingerprint' => self::procFingerprint($pid),
            'pid_reuse_detected' => false,
            'signal_sent' => false,
            'signal_method' => null,
            'process_exit_confirmed' => false,
            'exit_detected_at' => null,
            'wait_seconds' => 0,
            'exit_status' => null,
            'status' => 'FAIL',
        ];
        // 发送信号前再做一次身份核对（TOCTOU 防护）；失败绝不发送终止信号。
        if (!self::verifyIdentity($worker, $scriptPath, $roundTag, $roundId)) {
            $result['reason'] = 'worker identity verification failed';
            return $result;
        }
        $result['identity_verified'] = true;
        $fingerprint = self::procFingerprint($pid);
        if ($fingerprint === null
            || ($result['identity_fingerprint']['starttime'] ?? '') !== $fingerprint['starttime']) {
            $result['pid_reuse_detected'] = true;
            $result['reason'] = 'PID reuse detected before signal';
            return $result;
        }
        $result['identity_reverified_before_signal'] = true;

        $signalNo = defined('SIGTERM') ? (int) constant('SIGTERM') : 15;
        if (function_exists('posix_kill')) {
            $sent = @posix_kill($pid, $signalNo);
            $method = 'posix_kill(SIGTERM)';
        } else {
            $output = [];
            $code = 0;
            @exec('/bin/kill -TERM ' . escapeshellarg((string) $pid) . ' 2>/dev/null', $output, $code);
            $sent = $code === 0;
            $method = '/bin/kill -TERM';
        }
        $result['signal_sent'] = (bool) $sent;
        $result['signal_method'] = $method;
        if (!$sent) {
            $result['reason'] = 'SIGTERM delivery failed (' . $method . ')';
            return $result;
        }

        $timeoutSeconds = max(1, $timeoutSeconds);
        $start = microtime(true);
        $exitConfirmed = false;
        $exitStatus = 'unobservable_after_exit';
        while (true) {
            $goneBySignal = function_exists('posix_kill') ? @posix_kill($pid, 0) === false : false;
            $goneByProc = !is_dir('/proc/' . $pid);
            $statRaw = @file_get_contents('/proc/' . $pid . '/stat');
            $state = null;
            if (is_string($statRaw)) {
                // comm 字段自身可能含 ')'，从最后一个 ')' 之后读取字段 3。
                $close = strrpos($statRaw, ')');
                if ($close !== false && preg_match('/^\s+(\S)/', substr($statRaw, $close + 1), $m) === 1) {
                    $state = $m[1];
                }
            }
            $exitStatus = $state ?? 'unobservable_after_exit';
            // 僵尸态表示进程已经终止，仅等待父进程回收，不应让取证误判为仍在运行。
            if ($goneBySignal || $goneByProc || $state === 'Z') {
                $exitConfirmed = true;
                $result['exit_detected_at'] = date(DATE_ATOM);
                break;
            }
            // 进程仍存在但指纹变化：说明 PID 已被复用，绝不可记为成功。
            $current = self::procFingerprint($pid);
            if ($current !== null && $current['starttime'] !== $fingerprint['starttime']) {
                $result['pid_reuse_detected'] = true;
                $result['reason'] = 'PID reuse detected after signal';
                break;
            }
            if ((microtime(true) - $start) >= $timeoutSeconds) {
                break;
            }
            usleep(100000);
        }
        $result['process_exit_confirmed'] = $exitConfirmed;
        $result['exit_status'] = $exitStatus;
        $result['wait_seconds'] = round(microtime(true) - $start, 3);
        // 身份、PID 复用与信号失败已在上方处理；此处只需确认进程真实退出。
        $pass = $result['process_exit_confirmed'] && !$result['pid_reuse_detected'];
        $result['status'] = $pass ? 'PASS' : 'FAIL';
        if (!$pass) {
            $result['reason'] = 'process exit not confirmed within ' . $timeoutSeconds . 's';
        }
        return $result;
    }

    /**
     * 取证租约恢复：真实等待租约过期，只通过既有 recoverExpired() API 回收，
     * 再从 audit_logs / ai_workflow_status_history / ai_workflows 实证重领与终态。
     *
     * @return array<string,mixed>
     */
    public static function inspectLeaseRecovery(
        string $dbName,
        int $workflowId,
        string $crashedWorkerId,
        int $waitSeconds = 120
    ): array {
        $waitSeconds = max(1, $waitSeconds);
        $start = microtime(true);
        $select = 'SELECT status, locked_by, lock_version, lease_until FROM ai_workflows WHERE id = ? LIMIT 1';
        $auditSql = "SELECT COUNT(*) FROM audit_logs
                     WHERE action = 'ai.workflow.lease_expired' AND target_type = 'ai_workflow' AND target_id = ?";
        $describe = static function (?array $row): ?array {
            if ($row === null) {
                return null;
            }
            return [
                'status' => (string) $row['status'],
                'locked_by' => $row['locked_by'] !== null ? (string) $row['locked_by'] : null,
                'lock_version' => (int) $row['lock_version'],
                'lease_until' => $row['lease_until'] !== null ? (string) $row['lease_until'] : null,
                'observed_at' => date(DATE_ATOM),
            ];
        };
        $initial = Db::fetch($select, [$workflowId]);
        $evidence = [
            'database' => $dbName,
            'workflow_id' => $workflowId,
            'crashed_worker_id' => $crashedWorkerId,
            'initial' => $describe($initial),
            'lease_expired_observed' => false,
            'lease_expired_at' => null,
            'audit_count_before' => null,
            'audit_count_after' => null,
            'lease_expired_audit' => false,
            'recovery_call' => null,
            'recovery_called_at' => null,
            'recovery_error' => null,
            'recovered_state' => null,
            'lease_recovered' => false,
            'reclaimed_by_other_worker' => false,
            'reclaim_evidence' => null,
            'terminal_state_verified' => false,
            'terminal_status' => null,
            'terminal_observed_at' => null,
            'final_invariants' => null,
            'premature_recovery_blocked' => true,
            'wait_seconds' => 0,
            'status' => 'FAIL',
        ];
        if (!preg_match('/^jidian_test(_[a-z0-9_]+)?$/', $dbName)) {
            $evidence['reason'] = 'refusing to inspect lease recovery outside an isolated jidian_test database';
            return $evidence;
        }
        if ($initial === null) {
            $evidence['reason'] = 'workflow row not found';
            return $evidence;
        }
        if (function_exists('config') && (string) \config('db.database') !== $dbName) {
            $evidence['reason'] = 'bootstrapped database does not match requested database';
            return $evidence;
        }
        $auditBefore = (int) Db::value($auditSql, [$workflowId]);
        $evidence['audit_count_before'] = $auditBefore;

        // 1) 等待租约真正过期（或超时）。
        $leaseDeadline = $start + $waitSeconds;
        while (microtime(true) < $leaseDeadline) {
            $row = Db::fetch($select, [$workflowId]);
            if ($row === null) {
                break;
            }
            $lease = $row['lease_until'] !== null ? (string) $row['lease_until'] : null;
            if (self::leaseIsExpired($lease, time())) {
                $evidence['lease_expired_observed'] = true;
                $evidence['lease_expired_at'] = date(DATE_ATOM);
                break;
            }
            usleep(250000);
        }
        // 其他 Worker 可能已先一步回收；审计新增同样证明租约确已过期。
        if (!$evidence['lease_expired_observed']) {
            $rowNow = Db::fetch($select, [$workflowId]);
            $auditNow = (int) Db::value($auditSql, [$workflowId]);
            if ($rowNow !== null && (string) $rowNow['status'] !== 'processing' && $auditNow > $auditBefore) {
                $evidence['lease_expired_observed'] = true;
                $evidence['lease_expired_at'] = date(DATE_ATOM);
            }
        }
        if ($evidence['lease_expired_observed']) {
            $evidence['premature_recovery_blocked'] = false;
        }

        // 2) 只调用既有恢复 API，绝不直接 UPDATE ai_workflows。
        try {
            $counts = AiWorkflowService::recoverExpired();
            $evidence['recovery_call'] = $counts;
        } catch (\Throwable $e) {
            $evidence['recovery_error'] = mb_substr($e->getMessage(), 0, 200);
        }
        $evidence['recovery_called_at'] = date(DATE_ATOM);

        // 3) 取证：审计 -> 其他 Worker 重新领取 -> 终态。
        $postDeadline = microtime(true) + 45;
        while (microtime(true) < $postDeadline) {
            $auditAfter = (int) Db::value($auditSql, [$workflowId]);
            $evidence['audit_count_after'] = $auditAfter;
            $evidence['lease_expired_audit'] = $auditAfter > $auditBefore;
            $row = Db::fetch($select, [$workflowId]);
            if ($row !== null) {
                $evidence['recovered_state'] = $describe($row);
                $reclaim = null;
                try {
                    $reclaim = Db::fetch(
                        "SELECT worker_id, created_at FROM ai_workflow_status_history
                         WHERE workflow_id = ? AND to_status = 'processing'
                           AND worker_id IS NOT NULL AND worker_id <> ?
                         ORDER BY id DESC LIMIT 1",
                        [$workflowId, $crashedWorkerId]
                    );
                } catch (\Throwable) {
                    $reclaim = null; // 旧环境可能没有状态历史表，退回当前持锁证据
                }
                if ($reclaim !== null) {
                    $evidence['reclaimed_by_other_worker'] = true;
                    $evidence['reclaim_evidence'] = [
                        'source' => 'status_history',
                        'worker_id' => (string) $reclaim['worker_id'],
                        'at' => (string) $reclaim['created_at'],
                    ];
                } elseif ((string) $row['status'] === 'processing'
                    && $row['locked_by'] !== null
                    && (string) $row['locked_by'] !== $crashedWorkerId) {
                    $evidence['reclaimed_by_other_worker'] = true;
                    $evidence['reclaim_evidence'] = [
                        'source' => 'current_lock',
                        'worker_id' => (string) $row['locked_by'],
                        'at' => date(DATE_ATOM),
                    ];
                }
                $statusNow = (string) $row['status'];
                if (in_array($statusNow, ['completed', 'failed', 'cancelled'], true)) {
                    $evidence['terminal_state_verified'] = true;
                    $evidence['terminal_status'] = $statusNow;
                    $evidence['terminal_observed_at'] = date(DATE_ATOM);
                }
            }
            $evidence['lease_recovered'] = $evidence['lease_expired_audit'] && $evidence['lease_expired_observed'];
            if ($evidence['lease_recovered'] && $evidence['reclaimed_by_other_worker'] && $evidence['terminal_state_verified']) {
                break;
            }
            usleep(250000);
        }
        $evidence['final_invariants'] = self::inspectFinalInvariants($workflowId);
        $evidence['wait_seconds'] = round(microtime(true) - $start, 3);
        $finalInvariants = $evidence['final_invariants'];
        $pass = $evidence['lease_recovered'] && $evidence['reclaimed_by_other_worker']
            && $evidence['terminal_state_verified'] && !$evidence['premature_recovery_blocked']
            && $finalInvariants['status'] === 'PASS';
        $evidence['status'] = $pass ? 'PASS' : 'FAIL';
        if (!$pass) {
            $reasons = [];
            if (!$evidence['lease_expired_observed']) {
                $reasons[] = 'lease expiry not observed';
            }
            if (!$evidence['lease_recovered']) {
                $reasons[] = 'no new ai.workflow.lease_expired audit evidence';
            }
            if (!$evidence['reclaimed_by_other_worker']) {
                $reasons[] = 'no re-claim by a different worker observed';
            }
            if (!$evidence['terminal_state_verified']) {
                $reasons[] = 'terminal state not observed';
            }
            if ($evidence['premature_recovery_blocked']) {
                $reasons[] = 'lease not expired: recovery must not be treated as complete';
            }
            if ($finalInvariants['status'] !== 'PASS') {
                $reasons[] = 'final invariants failed: ' . implode(', ', $finalInvariants['reasons']);
            }
            if ($evidence['recovery_error'] !== null) {
                $reasons[] = 'recoverExpired error: ' . $evidence['recovery_error'];
            }
            $evidence['reason'] = implode('; ', $reasons);
        }
        return $evidence;
    }

    /**
     * 崩溃恢复终态一致性：禁止重复终态、永久 processing、孤儿步骤与越界重试。
     *
     * @return array{status:string,reasons:list<string>,terminal_transitions:int,stuck_processing:int,orphan_terminal_steps:int,retry_exceeded:int}
     */
    public static function inspectFinalInvariants(int $workflowId): array
    {
        $result = [
            'status' => 'FAIL',
            'reasons' => [],
            'terminal_transitions' => 0,
            'stuck_processing' => 0,
            'orphan_terminal_steps' => 0,
            'retry_exceeded' => 0,
        ];
        try {
            $result['terminal_transitions'] = (int) Db::value(
                "SELECT COUNT(*) FROM ai_workflow_status_history
                 WHERE workflow_id = ? AND to_status IN ('completed','failed','cancelled')",
                [$workflowId]
            );
            $result['stuck_processing'] = (int) Db::value(
                "SELECT COUNT(*) FROM ai_workflows
                 WHERE id = ? AND status = 'processing'
                   AND (lease_until IS NULL OR lease_until < NOW())",
                [$workflowId]
            );
            $result['orphan_terminal_steps'] = (int) Db::value(
                "SELECT COUNT(*) FROM ai_workflow_steps s
                 WHERE s.workflow_id = ? AND s.status IN ('completed','failed','skipped')
                   AND NOT EXISTS (SELECT 1 FROM ai_workflow_step_transitions t WHERE t.step_id = s.id)",
                [$workflowId]
            );
            $result['retry_exceeded'] = (int) Db::value(
                'SELECT COUNT(*) FROM ai_workflows WHERE id = ? AND retry_count > max_retries', [$workflowId]
            );
        } catch (\Throwable $e) {
            $result['reasons'][] = 'invariant query error: ' . mb_substr($e->getMessage(), 0, 120);
            return $result;
        }
        if ($result['terminal_transitions'] > 1) {
            $result['reasons'][] = 'duplicate terminal states';
        }
        if ($result['stuck_processing'] > 0) {
            $result['reasons'][] = 'orphaned permanent processing lease';
        }
        if ($result['orphan_terminal_steps'] > 0) {
            $result['reasons'][] = 'terminal steps without history';
        }
        if ($result['retry_exceeded'] > 0) {
            $result['reasons'][] = 'retry count beyond limit';
        }
        $result['status'] = $result['reasons'] === [] ? 'PASS' : 'FAIL';
        return $result;
    }
}
