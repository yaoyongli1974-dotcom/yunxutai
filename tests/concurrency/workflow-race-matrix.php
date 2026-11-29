<?php
declare(strict_types=1);

/**
 * v2.1.4 Phase 3：真实数据库竞争矩阵（每类 100 次）。
 * 由 tests/run.php 引入；所有对象在独立 jidian_test 库内，Provider 为 demo（无真实收费请求）。
 */

use App\Core\Db;
use App\Services\AiWorkflowService;
use App\Services\FamilyService;

echo "\n[v2.1.4 Phase 3：并发竞争矩阵（5 × 100 次）]\n";

$owner = make_family_user('v214-race');
$familyId = FamilyService::create($owner, 'v214 竞争矩阵家族', 'v214-race-' . bin2hex(random_bytes(3)));
$make = static function (string $tag) use ($owner, $familyId): int {
    return AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '1990年，家族迁居南方。'], 'v214-' . $tag . '-' . bin2hex(random_bytes(8)));
};

test('V214：重复领取竞争 100 次，只有一个 Worker 成功', function () use ($make): void {
    $wins = 0;
    for ($i = 0; $i < 100; $i++) {
        $id = $make('claim');
        $a = AiWorkflowService::claimOneById($id, 'v214-claim-a');
        $b = AiWorkflowService::claimOneById($id, 'v214-claim-b');
        $wins += ($a !== null ? 1 : 0) + ($b !== null ? 1 : 0);
        check(!($a !== null && $b !== null), '同一任务不得被两个 Worker 领取');
    }
    check($wins === 100, '100 次竞争应恰好 100 次成功领取，实际 ' . $wins);
});

test('V214：取消与执行竞争 100 次，取消后不得写入完成结果', function () use ($owner, $make): void {
    for ($i = 0; $i < 100; $i++) {
        $id = $make('cancel');
        $claim = AiWorkflowService::claimOneById($id, 'v214-cancel-worker');
        check($claim !== null, '前置领取失败');
        AiWorkflowService::cancel($owner, $id);
        $rejected = false;
        try {
            AiWorkflowService::process($id, 'v214-cancel-worker', (int) $claim['lock_version']);
        } catch (Throwable $e) {
            $rejected = true;
        }
        check($rejected, '取消后旧 Worker 提交必须被拒绝');
        check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) === 'cancelled', '取消态不得被覆盖');
        check(db_count('ai_workflow_steps', "workflow_id = ? AND status IN ('processing','completed','awaiting_review')", [$id]) === 0, '取消后不得残留执行态步骤');
    }
});

test('V214：租约过期恢复 100 次，新 Worker 可接管且不重复执行', function () use ($make): void {
    for ($i = 0; $i < 100; $i++) {
        $id = $make('lease');
        $claim = AiWorkflowService::claimOneById($id, 'v214-old-worker');
        check($claim !== null, '前置领取失败');
        Db::update('ai_workflows', [
            'lease_until' => date('Y-m-d H:i:s', time() - 60),
            'lock_version' => (int) $claim['lock_version'],
        ], 'id = ?', [$id]);
        $recovered = AiWorkflowService::recoverExpired();
        check((int) ($recovered['expired'] ?? 0) >= 1, '过期租约应被回收');
        Db::update('ai_workflows', ['run_after' => date('Y-m-d H:i:s', time() - 1)], 'id = ?', [$id]);
        $newClaim = AiWorkflowService::claimOneById($id, 'v214-new-worker');
        check($newClaim !== null, '新 Worker 应能接管');
        AiWorkflowService::process($id, 'v214-new-worker', (int) $newClaim['lock_version']);
        check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) === 'completed', '恢复后应正常完成');
        check(db_count('ai_generation_logs', 'workflow_id = ?', [$id]) === 1, '只能有一条生成日志');
    }
});

test('V214：旧 Worker 回写竞争 100 次，fencing token 全部拒绝', function () use ($make): void {
    for ($i = 0; $i < 100; $i++) {
        $id = $make('fence');
        $claim = AiWorkflowService::claimOneById($id, 'v214-fence-new');
        check($claim !== null, '前置领取失败');
        $rejected = false;
        try {
            AiWorkflowService::process($id, 'v214-fence-old', (int) $claim['lock_version'] - 1);
        } catch (Throwable $e) {
            $rejected = true;
        }
        check($rejected, '旧 fencing token 必须被拒绝');
        check((string) Db::value('SELECT locked_by FROM ai_workflows WHERE id = ?', [$id]) === 'v214-fence-new', '旧 Worker 不得改写所有权');
    }
});

test('V214：步骤状态转换竞争 100 次，同一步只有一个成功', function () use ($make): void {
    for ($i = 0; $i < 100; $i++) {
        $id = $make('transition');
        $stepId = (int) AiWorkflowService::steps($id)[0]['id'];
        $a = AiWorkflowService::applyStepTransition($id, $stepId, 'processing', [
            'worker_id' => 'v214-step-a', 'execution_id' => bin2hex(random_bytes(16)),
        ]);
        $b = AiWorkflowService::applyStepTransition($id, $stepId, 'processing', [
            'worker_id' => 'v214-step-b', 'execution_id' => bin2hex(random_bytes(16)),
        ]);
        check($a && !$b, '同一步骤只允许一个 processing 转换');
        check(db_count('ai_workflow_step_transitions', "step_id = ? AND new_status = 'processing'", [$stepId]) === 1, '只能写入一条 processing 历史');
    }
});
