<?php
declare(strict_types=1);

/**
 * v2.1.3 Phase 1.5：Worker 崩溃 / Provider 返回后未提交 / 租约失效的恢复测试。
 * 由 tests/run.php 引入，运行在真实 jidian_test 数据库上。
 */

use App\Core\Db;
use App\Services\AiWorkflowService;

echo "\n[v2.1.3 Phase 1：崩溃恢复与幂等]\n";

test('V213：Worker 在步骤 processing 后崩溃，新 Worker 不重复生成产物', function (): void {
    $owner = make_family_user('v213-crash-1');
    $familyId = \App\Services\FamilyService::create($owner, 'v213 崩溃家族', 'v213-crash1-' . bin2hex(random_bytes(3)));
    $id = AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '崩溃恢复验证资料。'], 'v213-crash1-' . bin2hex(random_bytes(4)));
    $stepId = (int) AiWorkflowService::steps($id)[0]['id'];

    // 模拟 Phase A 已提交、Phase B 未执行即进程崩溃。
    check(AiWorkflowService::applyStepTransition($id, $stepId, 'processing', [
        'worker_id' => 'v213-crashed-worker', 'execution_id' => 'crash-exec-1',
    ]), 'Phase A 应成功落库');
    Db::update('ai_workflows', [
        'status' => 'processing', 'locked_by' => 'v213-crashed-worker',
        'lock_version' => 1, 'lease_until' => date('Y-m-d H:i:s', time() - 60),
    ], 'id = ?', [$id]);
    AiWorkflowService::recoverExpired();
    Db::update('ai_workflows', ['run_after' => date('Y-m-d H:i:s', time() - 1)], 'id = ?', [$id]);

    $claim = AiWorkflowService::claimOneById($id, 'v213-rescue-worker');
    check($claim !== null, '新 Worker 应能领取');
    check((string) Db::value('SELECT status FROM ai_workflow_steps WHERE id = ?', [$stepId]) === 'queued', '崩溃遗留步骤应回到 queued');
    AiWorkflowService::process($id, 'v213-rescue-worker', (int) $claim['lock_version']);
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) === 'completed', '恢复后应正常完成');
    check(db_count('ai_generation_logs', 'workflow_id = ?', [$id]) === 1, '只能有一条生成日志，不得重复计费/重复产物');
});

test('V213：Provider 返回后提交前崩溃，重试复用幂等键且不重复扣费', function (): void {
    $owner = make_family_user('v213-crash-2');
    $familyId = \App\Services\FamilyService::create($owner, 'v213 崩溃家族2', 'v213-crash2-' . bin2hex(random_bytes(3)));
    $key = 'v213-crash2-' . bin2hex(random_bytes(4));
    $id = AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '提交前崩溃验证。'], $key);
    $originalKeyHash = (string) Db::value('SELECT idempotency_key FROM ai_workflows WHERE id = ?', [$id]);
    $stepId = (int) AiWorkflowService::steps($id)[1]['id'];

    // 模拟所有步骤已进入 processing、输出已生成，但工作流提交未发生。
    foreach (AiWorkflowService::steps($id) as $step) {
        AiWorkflowService::applyStepTransition($id, (int) $step['id'], 'processing', ['worker_id' => 'v213-crashed-worker-2']);
    }
    Db::update('ai_workflows', [
        'status' => 'processing', 'locked_by' => 'v213-crashed-worker-2',
        'lock_version' => 1, 'lease_until' => date('Y-m-d H:i:s', time() - 60),
    ], 'id = ?', [$id]);
    AiWorkflowService::recoverExpired();
    Db::update('ai_workflows', ['run_after' => date('Y-m-d H:i:s', time() - 1)], 'id = ?', [$id]);

    $beforeLogs = db_count('ai_generation_logs', 'workflow_id = ?', [$id]);
    $claim = AiWorkflowService::claimOneById($id, 'v213-rescue-worker-2');
    check($claim !== null, '新 Worker 应能领取');
    AiWorkflowService::process($id, 'v213-rescue-worker-2', (int) $claim['lock_version']);
    check((string) Db::value('SELECT status FROM ai_workflow_steps WHERE id = ?', [$stepId]) !== 'failed', '恢复后步骤不应停留在失败态');
    check(db_count('ai_generation_logs', 'workflow_id = ?', [$id]) === $beforeLogs + 1, '重试只应生成一条新日志');
    check(db_count('ai_workflows', 'idempotency_key = ?', [$originalKeyHash]) === 1, '幂等键保证不会生成第二条工作流');
});

test('V213：一致性核对器对恢复后的合法数据返回 0 个问题', function (): void {
    $owner = make_family_user('v213-reconcile');
    $familyId = \App\Services\FamilyService::create($owner, 'v213 核对家族', 'v213-rec-' . bin2hex(random_bytes(3)));
    $id = AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '核对验证资料。'], 'v213-rec-' . bin2hex(random_bytes(4)));
    AiWorkflowService::process($id, 'v213-rec-worker');
    $result = AiWorkflowService::reconcileWorkflowStatus($id);
    check($result['issues'] === [], '合法数据核对应 0 问题：' . json_encode($result['issues'], JSON_UNESCAPED_UNICODE));
});
