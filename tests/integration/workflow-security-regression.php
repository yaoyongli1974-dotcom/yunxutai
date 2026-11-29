<?php
declare(strict_types=1);

/**
 * v2.1.4 Phase 7：工作流权限与伪造标识回归（真实数据库 + 真实 API）。
 */

use App\Core\Db;
use App\Core\HttpException;
use App\Services\AiWorkflowService;
use App\Services\FamilyService;

test('V214：普通成员不能取消他人任务（服务层与 API 均为 404）', function (): void {
    $owner = make_family_user('v214-sec-owner');
    $member = make_family_user('v214-sec-member');
    $familyId = FamilyService::create($owner, 'v214 权限家族', 'v214-sec-' . bin2hex(random_bytes(3)));
    $invite = FamilyService::invite($owner, $familyId, (string) $member['email'], 'member');
    FamilyService::acceptInvitation($member, (string) $invite['token']);
    $id = AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '仅创建者可见的家族记忆']);

    try {
        AiWorkflowService::cancel($member, $id);
        check(false, '普通成员不应能取消他人创建的任务');
    } catch (HttpException $e) {
        check($e->getStatusCode() === 404, '服务层越权取消应返回 404');
    }
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) !== 'cancelled', '越权取消不得改变任务状态');

    $token = api_token_of(api('POST', '/api/v1/auth/token', [
        'email' => (string) $member['email'], 'password' => 'FamilyTest@123',
    ]));
    $res = api('POST', '/api/v1/ai/workflows/' . $id . '/cancel', null, $token);
    check($res['status'] === 404, 'API 越权取消应返回 404，实际 ' . $res['status']);
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) !== 'cancelled', 'API 越权取消不得改变任务状态');
});

test('V214：撤销口述授权时 processing 步骤经状态机取消，旧 Worker 无法回写', function (): void {
    $owner = make_family_user('v214-consent-owner');
    $familyId = FamilyService::create($owner, 'v214 授权家族', 'v214-consent-' . bin2hex(random_bytes(3)));
    $sessionId = AiWorkflowService::createOralSession($owner, $familyId, ['title' => '授权撤回测试']);
    AiWorkflowService::setConsent($owner, $sessionId, true);
    $id = AiWorkflowService::create($owner, $familyId, 'extract_facts', [
        'session_id' => $sessionId, 'text' => '已授权口述内容',
    ], 'v214-consent-' . $sessionId);
    $claim = AiWorkflowService::claimOneById($id, 'v214-old-worker');
    check($claim !== null, '前置领取失败');
    $stepId = (int) Db::value('SELECT id FROM ai_workflow_steps WHERE workflow_id = ? ORDER BY step_no LIMIT 1', [$id]);
    // claimOneById 只锁定工作流；这里显式模拟 Worker 已领取步骤、尚未提交结果的状态。
    AiWorkflowService::applyStepTransition($id, $stepId, 'processing', [
        'actor_type' => 'worker', 'worker_id' => 'v214-old-worker',
        'execution_id' => str_repeat('a', 32),
    ]);
    check((string) Db::value('SELECT status FROM ai_workflow_steps WHERE id = ?', [$stepId]) === 'processing', '步骤应处于 processing');

    AiWorkflowService::revokeSessionConsent($owner, $sessionId);
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) === 'cancelled', '撤销授权后工作流应为 cancelled');
    check(db_count('ai_workflow_steps', "workflow_id = ? AND status IN ('queued','processing','failed','awaiting_review')", [$id]) === 0, '撤销授权后不得残留活动步骤');
    check(db_count('ai_workflow_step_transitions', 'workflow_id = ? AND new_status = ?', [$id, 'cancelled']) >= 1, '步骤取消必须写入状态历史');

    $rejected = false;
    try {
        AiWorkflowService::process($id, 'v214-old-worker', (int) $claim['lock_version']);
    } catch (Throwable $e) {
        $rejected = true;
    }
    check($rejected, '撤销授权后旧 Worker 提交必须被拒绝');
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$id]) === 'cancelled', '旧 Worker 不得覆盖取消态');
});

test('V214：伪造 workflow_id 不能修改其他工作流的步骤（含 API 取消伪造 id）', function (): void {
    $owner = make_family_user('v214-forged-owner');
    $outsider = make_family_user('v214-forged-outsider');
    $familyId = FamilyService::create($owner, 'v214 伪造家族', 'v214-forged-' . bin2hex(random_bytes(3)));
    $otherFamilyId = FamilyService::create($outsider, 'v214 他族', 'v214-forged-other-' . bin2hex(random_bytes(3)));
    $mine = AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '自己的资料']);
    $foreign = AiWorkflowService::create($outsider, $otherFamilyId, 'extract_facts', ['text' => '他族资料']);
    $stepId = (int) Db::value('SELECT id FROM ai_workflow_steps WHERE workflow_id = ? ORDER BY step_no LIMIT 1', [$mine]);
    check($stepId > 0, '前置步骤不存在');

    try {
        AiWorkflowService::applyStepTransition($foreign, $stepId, 'cancelled');
        check(false, '伪造 workflow_id 不应修改他人工作流步骤');
    } catch (Throwable $e) {
        check(true, '伪造 workflow_id 被状态机拒绝');
    }
    check((string) Db::value('SELECT status FROM ai_workflow_steps WHERE id = ?', [$stepId]) === 'queued', '伪造 workflow_id 不得改变真实步骤状态');
    check(db_count('ai_workflow_step_transitions', 'step_id = ?', [$stepId]) === 0, '伪造 workflow_id 不得写入步骤历史');

    $token = api_token_of(api('POST', '/api/v1/auth/token', [
        'email' => (string) $owner['email'], 'password' => 'FamilyTest@123',
    ]));
    $res = api('POST', '/api/v1/ai/workflows/' . $foreign . '/cancel', null, $token);
    check($res['status'] === 404, '伪造他人工作流 id 的 API 取消应返回 404，实际 ' . $res['status']);
    check((string) Db::value('SELECT status FROM ai_workflows WHERE id = ?', [$foreign]) !== 'cancelled', '伪造 id 不得取消他人任务');

    $detail = api('GET', '/api/v1/ai/workflows/' . $mine, null, $token);
    check($detail['status'] === 200, '自己的工作流详情应可访问');
    check(!str_contains($detail['raw'], 'execution_id') && !str_contains($detail['raw'], 'step_error_code'), 'API 不得暴露内部 fencing/错误码字段');
});
