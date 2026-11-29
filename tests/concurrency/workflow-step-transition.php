<?php
declare(strict_types=1);

/**
 * v2.1.3 Phase 1：步骤级状态机真实数据库测试。
 * 由 tests/run.php 引入，使用 bin/test.sh 提供的 jidian_test 数据库。
 */

use App\Core\Db;
use App\Services\AiWorkflowService;

/** 创建一条带独立家族/用户的测试工作流，返回 [owner, familyId, workflowId, steps]。 */
function v213_make_workflow(string $tag, string $key, string $type = 'extract_facts'): array
{
    $owner = make_family_user('v213-' . $tag);
    $familyId = \App\Services\FamilyService::create($owner, 'v213 状态机家族', 'v213-' . $tag . '-' . bin2hex(random_bytes(3)));
    $id = AiWorkflowService::create($owner, $familyId, $type, ['text' => '1990年，家族从北方迁往南方。'], $key);
    $steps = AiWorkflowService::steps($id);
    return [$owner, $familyId, $id, $steps];
}

echo "\n[v2.1.3 Phase 1：步骤状态持久化与非法转换]\n";

test('V213：queued→processing→completed 全流程均有持久化历史', function (): void {
    [, , $id, $steps] = v213_make_workflow('persist', 'v213-persist-' . bin2hex(random_bytes(4)));
    $result = AiWorkflowService::process($id, 'v213-persist-worker');
    check((string) $result['status'] === 'completed', '工作流应完成');
    foreach ($steps as $step) {
        if ((string) $step['name'] === 'review_draft') {
            continue;
        }
        $stepId = (int) $step['id'];
        check(
            db_count('ai_workflow_step_transitions', "workflow_id = ? AND step_id = ? AND previous_status = 'queued' AND new_status = 'processing'", [$id, $stepId]) === 1,
            '步骤 ' . (string) $step['name'] . ' 缺少 queued→processing 历史'
        );
        check(
            db_count('ai_workflow_step_transitions', "workflow_id = ? AND step_id = ? AND previous_status = 'processing' AND new_status = 'completed'", [$id, $stepId]) === 1,
            '步骤 ' . (string) $step['name'] . ' 缺少 processing→completed 历史'
        );
        check(
            (int) Db::value('SELECT step_attempt FROM ai_workflow_steps WHERE id = ?', [$stepId]) >= 1,
            '步骤执行次数应递增'
        );
        check(
            (string) Db::value('SELECT finished_at FROM ai_workflow_steps WHERE id = ?', [$stepId]) !== '',
            '完成步骤应写入 finished_at'
        );
    }
    check(AiWorkflowService::reconcileWorkflowStatus($id)['issues'] === [], '合法数据核对应无异常');
});

test('V213：queued→processing→awaiting_review 历史完整', function (): void {
    [, , $id, $steps] = v213_make_workflow('review', 'v213-review-' . bin2hex(random_bytes(4)), 'biography_draft');
    AiWorkflowService::process($id, 'v213-review-worker');
    $review = null;
    foreach ($steps as $step) {
        if ((string) $step['name'] === 'review_draft') {
            $review = $step;
        }
    }
    check($review !== null, '缺少审核步骤');
    $stepId = (int) $review['id'];
    check((string) Db::value('SELECT status FROM ai_workflow_steps WHERE id = ?', [$stepId]) === 'awaiting_review', '审核步骤应待审核');
    check(
        db_count('ai_workflow_step_transitions', "workflow_id = ? AND step_id = ? AND previous_status = 'processing' AND new_status = 'awaiting_review'", [$id, $stepId]) === 1,
        '应有 processing→awaiting_review 历史'
    );
    check(AiWorkflowService::reconcileWorkflowStatus($id)['issues'] === [], '待审核任务的合法数据核对应无异常');
});

test('V213：queued 直接跳到 completed / awaiting_review 必须被拒绝', function (): void {
    [, , $id, $steps] = v213_make_workflow('illegal', 'v213-illegal-' . bin2hex(random_bytes(4)));
    $stepId = (int) $steps[0]['id'];
    foreach (['completed', 'awaiting_review'] as $illegal) {
        $rejected = false;
        try {
            AiWorkflowService::applyStepTransition($id, $stepId, $illegal, ['actor_type' => 'worker']);
        } catch (RuntimeException $e) {
            $rejected = str_contains($e->getMessage(), '步骤状态不允许执行该转换');
        }
        check($rejected, 'queued 直接到 ' . $illegal . ' 必须被拒绝');
        check((string) Db::value('SELECT status FROM ai_workflow_steps WHERE id = ?', [$stepId]) === 'queued', '非法转换不得改变步骤状态');
    }
    check(db_count('ai_workflow_step_transitions', 'workflow_id = ?', [$id]) === 0, '非法转换不得写入历史');
});

test('V213：两个 Worker 同时开始同一步骤只有一个成功', function (): void {
    [, , $id, $steps] = v213_make_workflow('race', 'v213-race-' . bin2hex(random_bytes(4)));
    $stepId = (int) $steps[0]['id'];
    $ctxA = ['actor_type' => 'worker', 'worker_id' => 'v213-worker-A', 'execution_id' => bin2hex(random_bytes(8))];
    $ctxB = ['actor_type' => 'worker', 'worker_id' => 'v213-worker-B', 'execution_id' => bin2hex(random_bytes(8))];
    $a = AiWorkflowService::applyStepTransition($id, $stepId, 'processing', $ctxA);
    $b = AiWorkflowService::applyStepTransition($id, $stepId, 'processing', $ctxB);
    check($a && !$b, '同一步骤只能有一个 Worker 成功进入 processing');
    check(
        db_count('ai_workflow_step_transitions', "workflow_id = ? AND step_id = ? AND new_status = 'processing'", [$id, $stepId]) === 1,
        '只能写入一条 processing 历史'
    );
});

test('V213：租约过期后新 Worker 接管，processing 步骤安全回退为 queued', function (): void {
    [, , $id, $steps] = v213_make_workflow('lease', 'v213-lease-' . bin2hex(random_bytes(4)));
    $stepId = (int) $steps[0]['id'];
    AiWorkflowService::applyStepTransition($id, $stepId, 'processing', ['worker_id' => 'v213-old-worker']);
    Db::update('ai_workflows', [
        'status' => 'processing',
        'locked_by' => 'v213-old-worker',
        'lock_version' => 1,
        'lease_until' => date('Y-m-d H:i:s', time() - 60),
    ], 'id = ?', [$id]);
    AiWorkflowService::recoverExpired();
    // 跳过指数退避窗口，模拟运维立即重试。
    Db::update('ai_workflows', ['run_after' => date('Y-m-d H:i:s', time() - 1)], 'id = ?', [$id]);
    $claimed = AiWorkflowService::claimOneById($id, 'v213-new-worker');
    check($claimed !== null, '新 Worker 应能接管');
    check((string) Db::value('SELECT status FROM ai_workflow_steps WHERE id = ?', [$stepId]) === 'queued', '遗留 processing 步骤应回到 queued');
    check(
        db_count('ai_workflow_step_transitions', "workflow_id = ? AND step_id = ? AND previous_status = 'processing' AND new_status = 'queued'", [$id, $stepId]) === 1,
        '接管回退必须留下历史'
    );
});

test('V213：旧 fencing token 无法提交完成结果', function (): void {
    [, , $id] = v213_make_workflow('fencing', 'v213-fencing-' . bin2hex(random_bytes(4)));
    $claim = AiWorkflowService::claimOneById($id, 'v213-new-worker');
    check($claim !== null, '前置：新 Worker 应领取任务');
    $rejected = false;
    try {
        AiWorkflowService::process($id, 'v213-old-worker', (int) $claim['lock_version'] - 1);
    } catch (Throwable $e) {
        $rejected = true;
    }
    check($rejected, '旧 fencing token 必须被拒绝');
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) === 'processing', '旧 Worker 不得改写任务状态');
});

test('V213：步骤完成后取消不能回滚完成态；处理中取消不能写入完成结果', function (): void {
    [$owner, , $id] = v213_make_workflow('cancel', 'v213-cancel-' . bin2hex(random_bytes(4)));
    AiWorkflowService::process($id, 'v213-cancel-worker');
    try {
        AiWorkflowService::cancel($owner, $id);
    } catch (\App\Core\HttpException $e) {
        check($e->getStatusCode() === 422, '完成态应拒绝取消');
    }
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) === 'completed', '完成态不得被回滚');

    [$owner2, , $processingId] = v213_make_workflow('cancel2', 'v213-cancel2-' . bin2hex(random_bytes(4)));
    $claim = AiWorkflowService::claimOneById($processingId, 'v213-cancel-worker2');
    check($claim !== null, '前置：应领取任务');
    AiWorkflowService::cancel($owner2, $processingId);
    $rejected = false;
    try {
        AiWorkflowService::process($processingId, 'v213-cancel-worker2', (int) $claim['lock_version']);
    } catch (Throwable $e) {
        $rejected = true;
    }
    check($rejected, '处理中取消后提交完成结果必须失败');
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$processingId]) === 'cancelled', '取消状态不得被覆盖');
});

test('V213：事务中断时步骤结果与历史全部回滚', function (): void {
    [, , $id, $steps] = v213_make_workflow('rollback', 'v213-rollback-' . bin2hex(random_bytes(4)));
    $stepId = (int) $steps[0]['id'];
    $rolledBack = false;
    try {
        Db::transaction(static function () use ($id, $stepId): void {
            check(AiWorkflowService::applyStepTransition($id, $stepId, 'processing', ['worker_id' => 'v213-rollback-worker']), '前置转换应成功');
            check(AiWorkflowService::applyStepTransition($id, $stepId, 'completed', ['worker_id' => 'v213-rollback-worker']), '前置转换应成功');
            throw new RuntimeException('注入事务中断');
        });
    } catch (RuntimeException $e) {
        $rolledBack = $e->getMessage() === '注入事务中断';
    }
    check($rolledBack, '事务应真实中断');
    check((string) Db::value('SELECT status FROM ai_workflow_steps WHERE id = ?', [$stepId]) === 'queued', '中断后步骤状态应回滚');
    check(db_count('ai_workflow_step_transitions', 'workflow_id = ?', [$id]) === 0, '中断后转换历史应回滚');
});

test('V213：重复提交幂等键只生成一条工作流，不产生重复业务事实', function (): void {
    $owner = make_family_user('v213-idempotent');
    $familyId = \App\Services\FamilyService::create($owner, 'v213 幂等家族', 'v213-idem-' . bin2hex(random_bytes(3)));
    $key = 'v213-idem-' . bin2hex(random_bytes(6));
    $first = AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '幂等验证资料。'], $key);
    $storedKey = (string) Db::value('SELECT idempotency_key FROM ai_workflows WHERE id = ?', [$first]);
    $again = AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '幂等验证资料。'], $key);
    check($again === $first, '相同幂等键重复提交必须复用原任务，不得新建实例');
    check(db_count('ai_workflows', 'idempotency_key = ?', [$storedKey]) === 1, '只能存在一条工作流');
    AiWorkflowService::process($first, 'v213-idem-worker');
    check(db_count('ai_generation_logs', 'workflow_id = ?', [$first]) === 1, '重试不得产生重复生成日志');
});
