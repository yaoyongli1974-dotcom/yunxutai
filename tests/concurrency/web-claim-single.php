<?php
declare(strict_types=1);

/**
 * v2.1.3 Phase 2：Web 单任务领取边界测试。
 * Web 入口只允许锁定指定任务，不得像 claim($workerId, 1000) 那样批量占用。
 */

use App\Core\Db;
use App\Services\AiWorkflowService;

echo "\n[v2.1.3 Phase 2：Web 单任务领取]\n";

/** 创建两条待处理工作流，返回 [A, B, owner]。 */
function v213_two_workflows(string $tag): array
{
    $owner = make_family_user('v213-web-' . $tag);
    $familyId = \App\Services\FamilyService::create($owner, 'v213 Web 家族', 'v213-web-' . $tag . '-' . bin2hex(random_bytes(3)));
    $a = AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '任务 A 资料。'], 'v213-web-a-' . bin2hex(random_bytes(4)));
    $b = AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '任务 B 资料。'], 'v213-web-b-' . bin2hex(random_bytes(4)));
    return [$a, $b, $owner, $familyId];
}

test('V213：Web 领取任务 A 不影响任务 B 的租约与状态', function (): void {
    [$a, $b] = v213_two_workflows('isolate');
    $claim = AiWorkflowService::claimOneById($a, 'v213-web-worker');
    check($claim !== null && (int) $claim['id'] === $a, 'A 应被领取');
    $rowB = Db::fetch('SELECT status, locked_by, lease_until, lock_version FROM ai_workflows WHERE id = ?', [$b]);
    check($rowB !== null && $rowB['status'] === 'queued', 'B 不应被锁定');
    check($rowB['locked_by'] === null && $rowB['lease_until'] === null, 'B 不应获得租约');
    check((int) $rowB['lock_version'] === 0, 'B 的 fencing 版本不应变化');
});

test('V213：A 已被其他 Worker 领取时 Web 请求不能抢占', function (): void {
    [$a] = v213_two_workflows('taken');
    $first = AiWorkflowService::claimOneById($a, 'v213-web-owner');
    check($first !== null, '前置：A 应被领取');
    check(AiWorkflowService::claimOneById($a, 'v213-web-intruder') === null, 'Web 不得抢占其他 Worker 的任务');
    $row = Db::fetch('SELECT locked_by, lock_version FROM ai_workflows WHERE id = ?', [$a]);
    check($row !== null && $row['locked_by'] === 'v213-web-owner', '原持有者不得被覆盖');
    check((int) $row['lock_version'] === (int) $first['lock_version'], '版本不得被抢占递增');
});

test('V213：已完成 / 已取消任务不能被 Web 重新领取', function (): void {
    [$a, $b] = v213_two_workflows('terminal');
    $claim = AiWorkflowService::claimOneById($a, 'v213-web-worker');
    AiWorkflowService::process($a, 'v213-web-worker', (int) $claim['lock_version']);
    check(AiWorkflowService::claimOneById($a, 'v213-web-worker-2') === null, '已完成任务不得重新领取');

    [, $b2, $cancelOwner] = v213_two_workflows('cancel');
    AiWorkflowService::cancel($cancelOwner, $b2);
    check(AiWorkflowService::claimOneById($b2, 'v213-web-worker-3') === null, '已取消任务不得重新领取');
});

test('V213：Web 领取失败不留下任何其他任务租约', function (): void {
    [$a, $b] = v213_two_workflows('noresidue');
    AiWorkflowService::claimOneById($a, 'v213-web-owner');
    check(AiWorkflowService::claimOneById($a, 'v213-web-fail') === null, '重复领取应失败');
    $rowB = Db::fetch('SELECT status, locked_by FROM ai_workflows WHERE id = ?', [$b]);
    check($rowB !== null && $rowB['status'] === 'queued' && $rowB['locked_by'] === null, 'B 不应残留租约');
    check(db_count('ai_workflow_status_history', "workflow_id = ? AND to_status = 'processing'", [$b]) === 0, 'B 不应产生处理历史');
});

test('V213：Web 与后台 Worker 并发领取同一任务只有一个合法所有者', function (): void {
    [$a] = v213_two_workflows('race');
    $webScript = BASE_PATH . '/tests/concurrency/web-claim-child.php';
    $workerScript = BASE_PATH . '/tests/concurrency/claim-once.php';
    $commands = [
        'php ' . escapeshellarg($webScript) . ' ' . $a . ' v213-web-racer',
        'php ' . escapeshellarg($workerScript) . ' v213-worker-racer 1',
    ];
    $processes = [];
    foreach ($commands as $command) {
        $handles = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $handle = proc_open($command, $handles, $pipes);
        check(is_resource($handle), '无法启动并发领取子进程');
        $processes[] = [$handle, $pipes];
    }
    $winners = 0;
    foreach ($processes as [$handle, $pipes]) {
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(proc_close($handle) === 0, '并发子进程失败：' . $err);
        $data = json_decode($out, true);
        check(is_array($data), '并发子进程输出不是 JSON：' . $out);
        if ((int) ($data['id'] ?? 0) === $a || (is_array($data) && in_array($a, array_map('intval', $data), true))) {
            $winners++;
        }
    }
    check($winners === 1, '并发领取只能有一个合法所有者，实际：' . $winners);
});

test('V213：重复 Web 提交只产生一个执行实例', function (): void {
    [$a] = v213_two_workflows('repeat');
    $claim = AiWorkflowService::claimOneById($a, 'v213-web-repeat');
    check($claim !== null, '首次领取应成功');
    check(AiWorkflowService::claimOneById($a, 'v213-web-repeat') === null, '重复提交不得产生第二个执行实例');
    AiWorkflowService::process($a, 'v213-web-repeat', (int) $claim['lock_version']);
    check(db_count('ai_workflow_status_history', "workflow_id = ? AND to_status = 'processing'", [$a]) === 1, '只能有一条领取历史');
    check(db_count('ai_generation_logs', 'workflow_id = ?', [$a]) === 1, '只能有一条生成日志');
});
