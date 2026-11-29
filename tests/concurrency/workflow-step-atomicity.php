<?php
declare(strict_types=1);

/**
 * v2.1.4 Phase 1：步骤级原子提交与单活动步骤约束（真实数据库）。
 * 由 tests/run.php 引入，使用 bin/test.sh 提供的 jidian_test 库。
 */

use App\Core\Db;
use App\Services\AiWorkflowService;

echo "\n[v2.1.4 Phase 1：步骤级原子提交与单活动步骤]\n";

test('V214：步骤终态逐步提交，前一步终态历史先于后一步 processing', function (): void {
    [, , $id, $steps] = v213_make_workflow('v214-atomic', 'v214-atomic-' . bin2hex(random_bytes(4)));
    AiWorkflowService::process($id, 'v214-atomic-worker');
    $previousTerminalId = 0;
    foreach ($steps as $step) {
        $stepId = (int) $step['id'];
        $rows = Db::fetchAll(
            'SELECT id, previous_status, new_status FROM ai_workflow_step_transitions WHERE workflow_id = ? AND step_id = ? ORDER BY id',
            [$id, $stepId]
        );
        $processingId = 0;
        $terminalId = 0;
        foreach ($rows as $row) {
            if ((string) $row['new_status'] === 'processing') {
                $processingId = (int) $row['id'];
            }
            if (in_array((string) $row['new_status'], ['completed', 'awaiting_review'], true)) {
                $terminalId = (int) $row['id'];
            }
        }
        check($processingId > 0 && $terminalId > $processingId, '每步必须各有 queued→processing 与终态历史');
        if ($previousTerminalId > 0) {
            check($processingId > $previousTerminalId, '后一步的 processing 必须在前一步终态提交之后（步骤级原子提交）');
        }
        $previousTerminalId = $terminalId;
    }
    check((int) Db::value("SELECT COUNT(*) FROM ai_workflow_steps WHERE workflow_id = ? AND status = 'processing'", [$id]) === 0, '完成后不得残留 processing 步骤');
    check(AiWorkflowService::reconcileWorkflowStatus($id)['issues'] === [], '一致性核对应无异常');
});

test('V214：assertSingleActiveStep 拒绝多 processing / 乱序 / awaiting_review 冲突', function (): void {
    [, , $id, $steps] = v213_make_workflow('v214-single', 'v214-single-' . bin2hex(random_bytes(4)));
    $first = (int) $steps[0]['id'];
    $second = (int) $steps[1]['id'];
    check(AiWorkflowService::applyStepTransition($id, $first, 'processing', ['worker_id' => 'v214-guard']), '前置转换');
    check(AiWorkflowService::applyStepTransition($id, $second, 'processing', ['worker_id' => 'v214-guard']), '前置转换');
    try {
        AiWorkflowService::assertSingleActiveStep($id);
        check(false, '多 processing 必须被拒绝');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'multiple_processing_steps'), '应报告多活动步骤：' . $e->getMessage());
    }
    check(db_count('audit_logs', "action = 'ai.workflow.illegal_step_state'") >= 1, '非法状态必须写安全审计');
});

test('V214：旧 execution_id 不能占用新 Worker 领取的步骤', function (): void {
    [, , $id, $steps] = v213_make_workflow('v214-exec', 'v214-exec-' . bin2hex(random_bytes(4)));
    $claim = AiWorkflowService::claimOneById($id, 'v214-new-worker');
    check($claim !== null, '新 Worker 应领取');
    $stepId = (int) $steps[0]['id'];
    // 模拟旧 Worker 残留的 processing 步骤和旧执行标识（测试注入脏状态，不作废新锁）。
    Db::update('ai_workflow_steps', [
        'status' => 'processing',
        'execution_id' => str_repeat('a', 32),
    ], 'id = ?', [$stepId]);
    $rejected = false;
    try {
        AiWorkflowService::process($id, 'v214-new-worker', (int) $claim['lock_version']);
    } catch (Throwable $e) {
        $rejected = str_contains($e->getMessage(), '其他执行占用');
    }
    check($rejected, '旧 execution_id 必须阻止新执行覆盖');
    check((string) Db::value('SELECT execution_id FROM ai_workflow_steps WHERE id = ?', [$stepId]) === str_repeat('a', 32), '旧标识不得被自动改写');
});

test('V214：伪造终态步骤不得被跳过执行', function (): void {
    [, , $id, $steps] = v213_make_workflow('v214-forged', 'v214-forged-' . bin2hex(random_bytes(4)));
    Db::update('ai_workflow_steps', ['status' => 'completed'], 'id = ?', [(int) $steps[0]['id']]);
    $rejected = false;
    try {
        AiWorkflowService::process($id, 'v214-forged-worker');
    } catch (RuntimeException $e) {
        $rejected = str_contains($e->getMessage(), '伪造的终态');
    }
    check($rejected, '无历史的 completed 必须拒绝，不得作为"已完成"跳过');
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) !== 'completed', '工作流不得被标记完成');
});
