<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\ArchiveService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;

/**
 * v3.2.0 阶段 2：个人数字记忆中心与统一工作台聚合。
 */

test('v3.2 阶段2 工作台 API 聚合与权限隔离', function (): void {
    $owner = make_family_user('v32-wb-owner');
    $familyId = FamilyService::create($owner, 'v3.2 工作台家族', 'v32-wb-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $personId = FamilyPersonService::create($owner, $familyId, [
        'name' => '工作台人物', 'is_deceased' => 1, 'privacy' => 'family', 'biography' => '工作台人物生平',
    ]);
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '工作台档案', 'privacy' => 'private', 'archive_type' => 'document',
    ]);
    FamilyTimelineService::create($owner, $familyId, [
        'title' => '工作台事件', 'event_date' => '2021-05-01', 'privacy' => 'family',
    ]);
    Db::insert('ai_workflows', [
        'family_id' => $familyId,
        'workflow_type' => 'extract_facts',
        'status' => 'queued',
        'idempotency_key' => 'v320-' . bin2hex(random_bytes(6)),
        'input_json' => '{}',
        'created_by' => (int) $owner['id'],
    ]);
    $member = make_family_user('v32-wb-member');
    $invite = FamilyService::invite($owner, $familyId, (string) $member['email'], 'member');
    FamilyService::acceptInvitation($member, (string) $invite['token']);

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('GET', '/api/v1/me/overview', null, $token);
    check($res['status'] === 200, '个人概览接口应 200，实际 ' . $res['status']);
    $data = $res['data']['data'] ?? [];
    $stats = $data['stats'] ?? [];
    check(($stats['families'] ?? 0) >= 1 && ($stats['persons'] ?? 0) >= 1, '概览应统计家族与人物');
    check(($stats['archives'] ?? 0) >= 1 && ($stats['events'] ?? 0) >= 1, '概览应统计档案与事件');
    check(($stats['ai_tasks'] ?? 0) >= 1, '概览应统计 AI 任务');
    check(count($data['memory_items'] ?? []) >= 1, '我的记忆应返回我创建的条目');
    check(count($data['archives'] ?? []) >= 1, '我的档案应返回可访问档案');

    $memberToken = v29_api_login((string) $member['email'], 'FamilyTest@123');
    $memberRes = api('GET', '/api/v1/me/overview', null, $memberToken);
    check($memberRes['status'] === 200, '成员概览接口应 200');
    $memberStats = $memberRes['data']['data']['stats'] ?? [];
    check(($memberStats['archives'] ?? 0) === 0, '普通成员不应在统计中看到私密档案数量');
    check(($memberStats['persons'] ?? 0) >= 1, '普通成员应看到 family 人物数量');

    $outsider = make_family_user('v32-wb-out');
    $outsideToken = v29_api_login((string) $outsider['email'], 'FamilyTest@123');
    $outsideRes = api('GET', '/api/v1/me/overview', null, $outsideToken);
    check($outsideRes['status'] === 200, '局外人概览应 200');
    $outsideStats = $outsideRes['data']['data']['stats'] ?? [];
    check(($outsideStats['families'] ?? 0) === 0 && ($outsideStats['archives'] ?? 0) === 0, '局外人概览不得泄露他人资料');

    $unauth = api('GET', '/api/v1/me/overview');
    check($unauth['status'] === 401, '未登录访问个人概览应 401');
});

test('v3.2 阶段2 工作台待办扩展与 Web 入口', function (): void {
    $owner = make_family_user('v32-wb-todo');
    $familyId = FamilyService::create($owner, 'v3.2 工作台待办家族', 'v32-wbt-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $p1 = FamilyPersonService::create($owner, $familyId, ['name' => '候选甲', 'is_deceased' => 1, 'privacy' => 'family']);
    $p2 = FamilyPersonService::create($owner, $familyId, ['name' => '候选乙', 'is_deceased' => 1, 'privacy' => 'family']);
    $person1 = (int) Db::value('SELECT person_id FROM family_persons WHERE id = ?', [$p1]);
    $person2 = (int) Db::value('SELECT person_id FROM family_persons WHERE id = ?', [$p2]);
    Db::insert('person_merge_candidates', [
        'family_id' => $familyId, 'person_id' => $person1, 'candidate_person_id' => $person2, 'reason' => '工作台候选测试',
    ]);
    Db::insert('memory_facts', [
        'family_id' => $familyId, 'person_id' => $p1, 'fact_type' => 'event',
        'fact_content' => '待确认事实', 'source_type' => 'user_input', 'submitted_by' => (int) $owner['id'],
        'verification_status' => 'pending',
    ]);

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $todos = api('GET', '/api/v1/me/todos', null, $token);
    check($todos['status'] === 200, '待办接口应 200');
    $counts = $todos['data']['data']['counts'] ?? [];
    check(($counts['merge_candidates'] ?? 0) >= 1, '待办应包含重复人物候选');
    check(($counts['pending_facts'] ?? 0) >= 1, '待办应包含待确认 AI 事实');

    $mem = api('GET', '/api/v1/me/memory?limit=10', null, $token);
    check($mem['status'] === 200 && count($mem['data']['data']['items'] ?? []) >= 1, '我的记忆接口应返回条目');
    $arc = api('GET', '/api/v1/me/archives', null, $token);
    check($arc['status'] === 200, '我的档案接口应 200');
    $ai = api('GET', '/api/v1/me/ai-tasks', null, $token);
    check($ai['status'] === 200, '我的 AI 任务接口应 200');

    login((string) $owner['email'], 'FamilyTest@123');
    $dash = http('GET', '/dashboard');
    check($dash['status'] === 200, '个人数字记忆中心页面应 200');
    check_contains($dash['body'], '个人数字记忆中心');
    check_contains($dash['body'], '我的待办');
    check_contains($dash['body'], '我的家族');
    check_contains($dash['body'], '工作台');
});
