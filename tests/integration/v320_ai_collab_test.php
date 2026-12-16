<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Settings;
use App\Services\AiWorkflowService;
use App\Services\ArchiveService;
use App\Services\ContributionService;
use App\Services\ExhibitionService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\GenealogyService;

/**
 * v3.2.0 阶段 4：AI 记忆整理闭环、人工确认、异议、贡献记录与家族协作。
 */

test('v3.2 阶段4 AI 工作流事实候选、人工确认、幂等写入时间轴与来源追溯', function (): void {
    Settings::set('ai.enabled', '1');
    Settings::set('ai.provider', 'demo');
    Settings::reset();
    $owner = make_family_user('v32-ai-owner');
    $familyId = FamilyService::create($owner, 'v3.2 AI 家族', 'v32-ai-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => 'AI 来源家书', 'privacy' => 'private', 'archive_type' => 'document',
    ]);
    $key = 'v32-ai-key-' . bin2hex(random_bytes(4));
    $wf1 = AiWorkflowService::create($owner, $familyId, 'extract_facts', [
        'archive_id' => $archiveId,
        'text' => "1978年3月，祖父迁居县城。\n1990年5月，父亲与母亲回到老家。",
    ], $key);
    $wf2 = AiWorkflowService::create($owner, $familyId, 'extract_facts', [
        'archive_id' => $archiveId,
        'text' => "1978年3月，祖父迁居县城。\n1990年5月，父亲与母亲回到老家。",
    ], $key);
    check($wf1 === $wf2, '同一幂等键创建 AI 工作流不得重复建任务');
    $claim = AiWorkflowService::claimOneById($wf1, 'v32-ai-worker');
    check($claim !== null, 'AI 工作流应可领取');
    AiWorkflowService::process($wf1, 'v32-ai-worker', (int) $claim['lock_version']);
    $wf = AiWorkflowService::find($wf1);
    check(($wf['status'] ?? '') === 'completed', 'AI 工作流应完成');
    check(Db::value('SELECT id FROM archives WHERE id = ?', [$archiveId]) !== null, 'AI 处理不得破坏原始档案');

    $facts = Db::fetchAll('SELECT * FROM memory_facts WHERE workflow_id = ? ORDER BY id', [$wf1]);
    check(count($facts) >= 1, '应生成候选事实');
    foreach ($facts as $f) {
        check($f['verification_status'] === 'pending' && $f['review_status'] === 'pending', '候选事实默认应待人工确认');
        check((int) ($f['source_archive_id'] ?? 0) === $archiveId, '事实应保留来源档案');
        check((int) ($f['submitted_by'] ?? 0) === (int) $owner['id'], '事实应记录提交人');
    }
    $factId = (int) $facts[0]['id'];
    AiWorkflowService::reviewFact($owner, $factId, 'confirmed', '人工核对通过');
    $confirmed = Db::fetch('SELECT * FROM memory_facts WHERE id = ?', [$factId]);
    check($confirmed['verification_status'] === 'confirmed' && $confirmed['review_status'] === 'approved', '人工确认后状态应更新');
    check((int) Db::value('SELECT COUNT(*) FROM ai_fact_revisions WHERE fact_id = ?', [$factId]) >= 1, '审核应保留修订历史');
    $rejectBlocked = false;
    try {
        AiWorkflowService::reviewFact($owner, $factId, 'rejected');
    } catch (HttpException $e) {
        $rejectBlocked = $e->getStatusCode() === 422;
    }
    check($rejectBlocked, '已确认事实不得直接驳回（应先标记争议）');
    check((string) Db::value('SELECT verification_status FROM memory_facts WHERE id = ?', [$factId]) === 'confirmed', '拒绝操作不得覆盖已确认事实');

    $eventId1 = AiWorkflowService::promoteFactToTimeline($owner, $factId);
    $eventId2 = AiWorkflowService::promoteFactToTimeline($owner, $factId);
    check($eventId1 === $eventId2 && $eventId1 > 0, '事实写入时间轴应幂等');
    check((int) Db::value('SELECT source_id FROM family_events WHERE id = ?', [$eventId1]) === $factId, '时间轴事件应保留事实来源');

    $contributions = ContributionService::forUser($owner, 100);
    $types = array_column($contributions, 'contribution_type');
    check(in_array('archive.create', $types, true), '贡献记录应包含档案创建');
    check(in_array('ai.workflow', $types, true), '贡献记录应包含 AI 工作流发起');
    check(in_array('ai.fact.review', $types, true), '贡献记录应包含 AI 事实审核');
    check(in_array('ai.fact.promote', $types, true), '贡献记录应包含事实写入时间轴');
});

test('v3.2 阶段4 家族成员可对事实提出异议并保留修订历史', function (): void {
    $owner = make_family_user('v32-dispute-owner');
    $outsider = make_family_user('v32-dispute-out');
    $familyId = FamilyService::create($owner, 'v3.2 异议家族', 'v32-dispute-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $member = make_family_user('v32-dispute-member');
    $invite = FamilyService::invite($owner, $familyId, (string) $member['email'], 'member');
    FamilyService::acceptInvitation($member, (string) $invite['token']);
    Policy::clearCache();
    $factId = (int) Db::insert('memory_facts', [
        'family_id' => $familyId, 'fact_type' => 'event', 'fact_content' => '有争议的家族事实',
        'source_type' => 'user_input', 'submitted_by' => (int) $owner['id'],
        'verification_status' => 'confirmed', 'review_status' => 'approved',
    ]);
    AiWorkflowService::disputeFact($member, $factId, '时间记录可能有误，请复核');
    $fact = Db::fetch('SELECT * FROM memory_facts WHERE id = ?', [$factId]);
    check($fact['verification_status'] === 'disputed' && $fact['review_status'] === 'needs_revision', '成员异议应转为争议待复核，不直接删除事实');
    check(str_contains((string) $fact['review_note'], '时间记录可能有误'), '异议说明应保留在记录中');
    check((int) Db::value('SELECT COUNT(*) FROM ai_fact_revisions WHERE fact_id = ?', [$factId]) >= 1, '异议应写入修订历史');
    check((int) Db::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'ai.fact.disputed' AND target_id = ?", [$factId]) >= 1, '异议应记录审计');

    $outsiderBlocked = false;
    try {
        AiWorkflowService::disputeFact($outsider, $factId, '无权异议');
    } catch (HttpException $e) {
        $outsiderBlocked = $e->getStatusCode() === 404;
    }
    check($outsiderBlocked, '非家族成员提出异议应 404');

    // 成员通过 API 对其余事实提出异议
    $fact2 = (int) Db::insert('memory_facts', [
        'family_id' => $familyId, 'fact_type' => 'event', 'fact_content' => '第二条待异议事实',
        'source_type' => 'user_input', 'submitted_by' => (int) $owner['id'],
        'verification_status' => 'confirmed', 'review_status' => 'approved',
    ]);
    $token = v29_api_login((string) $member['email'], 'FamilyTest@123');
    $apiRes = api('POST', '/api/v1/ai/facts/' . $fact2 . '/dispute', ['reason' => 'API 异议说明'], $token);
    check($apiRes['status'] === 200, '成员 API 提出异议应 200');
    check((string) Db::value('SELECT verification_status FROM memory_facts WHERE id = ?', [$fact2]) === 'disputed', 'API 异议应生效');

    // 成员贡献记录仅含自己且可通过 API/Web 查看
    $contrib = ContributionService::forUser($member, 50);
    check(count($contrib) >= 1, '成员应看到自己的异议贡献记录');
    $types = array_column($contrib, 'contribution_type');
    check(in_array('ai.fact.dispute', $types, true), '贡献记录应包含事实异议');
    $apiContrib = api('GET', '/api/v1/me/contributions', null, $token);
    check($apiContrib['status'] === 200 && count($apiContrib['data']['data']['items'] ?? []) >= 1, 'API 应返回我的贡献记录');

    login((string) $member['email'], 'FamilyTest@123');
    $page = http('GET', '/contributions');
    check($page['status'] === 200 && str_contains($page['body'], '我的贡献记录'), 'Web 贡献记录页应可访问');
    check_contains($page['body'], '提出事实异议');

    // 退出家族后不再返回该家族的贡献记录
    Db::update('family_members', ['status' => 'left'], 'family_id = ? AND user_id = ?', [$familyId, (int) $member['id']]);
    Policy::clearCache();
    check(ContributionService::forUser($member, 50) === [], '退出家族后不应返回该家族贡献记录');
});

test('v3.2 阶段4 家族协作提交关系与贡献记录可见性', function (): void {
    $owner = make_family_user('v32-collab-owner');
    $familyId = FamilyService::create($owner, 'v3.2 协作家族', 'v32-collab-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $member = make_family_user('v32-collab-member');
    $invite = FamilyService::invite($owner, $familyId, (string) $member['email'], 'member');
    FamilyService::acceptInvitation($member, (string) $invite['token']);
    Policy::clearCache();
    $pA = FamilyPersonService::create($owner, $familyId, ['name' => '协作甲', 'is_deceased' => 1, 'privacy' => 'family']);
    $pB = FamilyPersonService::create($owner, $familyId, ['name' => '协作乙', 'is_deceased' => 1, 'privacy' => 'family']);
    $relId = GenealogyService::submit($member, $familyId, $pA, $pB, 'sibling', '成员补充关系');
    $memberContrib = ContributionService::forUser($member, 50);
    $hasRel = false;
    foreach ($memberContrib as $c) {
        if ($c['contribution_type'] === 'relationship.submit' && (int) $c['resource_id'] === $relId) {
            $hasRel = true;
        }
    }
    check($hasRel, '成员提交关系应记录到本人贡献');
    $ownerTypes = array_column(ContributionService::forUser($owner, 50), 'contribution_type');
    check(in_array('person.create', $ownerTypes, true), 'owner 贡献应包含人物创建');
    check(!in_array('relationship.submit', $ownerTypes, true), '贡献记录不得混入他人记录');

    GenealogyService::review($owner, $familyId, $relId, 'confirmed');
    check((string) Db::value('SELECT status FROM person_relationships WHERE id = ?', [$relId]) === 'confirmed', 'owner 应可审核成员提交的关系');
});
