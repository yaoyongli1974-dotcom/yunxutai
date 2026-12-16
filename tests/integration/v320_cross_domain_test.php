<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Services\AiWorkflowService;
use App\Services\ArchiveService;
use App\Services\ExhibitionService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\GenealogyService;
use App\Services\MemorialService;
use App\Services\PersonDetailService;

/**
 * v3.2.0 阶段 3：跨领域数据关联（人物记忆详情、档案关联、口述多人物、AI 来源）。
 */

function v320_memorial(array $owner, int $familyId, string $label): int
{
    $val = MemorialService::validate([
        'full_name' => '关联逝者' . $label,
        'gender' => 'male',
        'visibility' => 'private',
        'slug' => 'v32-cross-m-' . bin2hex(random_bytes(4)),
        'declaration' => true,
    ]);
    check($val['errors'] === [], '纪念馆校验应通过');
    $id = MemorialService::create($val['data'], (int) $owner['id']);
    Db::update('memorials', ['family_id' => $familyId, 'status' => 'active'], 'id = ?', [$id]);
    return $id;
}

test('v3.2 阶段3 人物详情聚合关系/口述/事实来源/争议', function (): void {
    $owner = make_family_user('v32-cross-person');
    $familyId = FamilyService::create($owner, 'v3.2 关联家族', 'v32-cross-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $pA = FamilyPersonService::create($owner, $familyId, ['name' => '关联甲', 'is_deceased' => 1, 'privacy' => 'family']);
    $pB = FamilyPersonService::create($owner, $familyId, ['name' => '关联乙', 'is_deceased' => 1, 'privacy' => 'family']);
    GenealogyService::submit($owner, $familyId, $pA, $pB, 'sibling', '测试关系');

    $memorialId = v320_memorial($owner, $familyId, 'A');
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '关联档案', 'privacy' => 'family', 'archive_type' => 'document',
    ]);
    ArchiveService::linkPerson($owner, $archiveId, $pA, 'subject');
    ArchiveService::linkMemorial($owner, $archiveId, $memorialId);
    $eventId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '关联历史事件', 'event_date' => '2022-03-04', 'privacy' => 'family', 'person_ids' => [$pA],
    ]);
    ArchiveService::linkEvent($owner, $archiveId, $eventId);

    $sessionId = AiWorkflowService::createOralSession($owner, $familyId, [
        'title' => '关联口述历史', 'interviewee_person_id' => $pA, 'person_ids' => [$pB],
    ]);
    AiWorkflowService::setConsent($owner, $sessionId, true);
    Db::insert('oral_history_segments', [
        'session_id' => $sessionId, 'speaker' => '关联甲', 'transcript' => '口述内容', 'review_status' => 'confirmed',
    ]);

    Db::insert('ai_workflows', [
        'family_id' => $familyId, 'workflow_type' => 'extract_facts', 'status' => 'completed',
        'idempotency_key' => 'v32-cross-' . bin2hex(random_bytes(6)), 'input_json' => '{}', 'created_by' => (int) $owner['id'],
    ]);
    $workflowId = (int) Db::value('SELECT MAX(id) FROM ai_workflows WHERE family_id = ?', [$familyId]);
    Db::insert('ai_generation_logs', [
        'workflow_id' => $workflowId, 'family_id' => $familyId, 'provider' => 'demo', 'model' => 'demo-model',
        'prompt_version' => 'v1', 'input_refs' => '{}', 'created_by' => (int) $owner['id'],
    ]);
    $factId = (int) Db::insert('memory_facts', [
        'family_id' => $familyId, 'person_id' => $pA, 'fact_type' => 'event', 'fact_content' => 'AI 抽取事实来源测试',
        'source_type' => 'archive_ocr', 'source_id' => $archiveId, 'source_archive_id' => $archiveId,
        'source_location' => '第 1 页', 'source_excerpt' => '原文摘录', 'workflow_id' => $workflowId,
        'submitted_by' => (int) $owner['id'], 'verification_status' => 'disputed', 'review_status' => 'needs_revision',
    ]);

    $extras = PersonDetailService::extras($owner, $familyId, $pA);
    check(count($extras['relations']) >= 1, '人物详情应包含亲属关系');
    $hasCurrentFamily = false;
    foreach ($extras['linked_families'] as $lf) {
        if ((int) $lf['family_id'] === $familyId && !empty($lf['is_current'])) {
            $hasCurrentFamily = true;
        }
    }
    check($hasCurrentFamily, '人物详情应包含当前家族归属');
    $hasOral = false;
    foreach ($extras['oral_sessions'] as $session) {
        if ((int) $session['id'] === $sessionId) {
            $hasOral = true;
        }
    }
    check($hasOral, '人物详情应包含口述历史');
    $hasFact = false;
    foreach ($extras['facts'] as $fact) {
        if ((int) $fact['id'] === $factId) {
            $hasFact = $fact['source_archive_title'] === '关联档案';
        }
    }
    check($hasFact, '人物详情应包含 AI 事实与可见来源档案');
    check(count($extras['ai_logs']) >= 1, '人物详情应包含 AI 生成记录（provider/model）');
    check(count($extras['disputes']) >= 1, '人物详情应展示争议/待复核提示');

    // 多人物口述关联：第二个人物也能查到同一会话
    $extrasB = PersonDetailService::extras($owner, $familyId, $pB);
    $bHasOral = false;
    foreach ($extrasB['oral_sessions'] as $session) {
        if ((int) $session['id'] === $sessionId) {
            $bHasOral = true;
        }
    }
    check($bHasOral, '口述历史应可关联多个相关人物');
});

test('v3.2 阶段3 档案关联纪念馆/事件与 AI 整理记录权限', function (): void {
    $owner = make_family_user('v32-cross-archive');
    $outsider = make_family_user('v32-cross-out');
    $familyId = FamilyService::create($owner, 'v3.2 档案关联家族', 'v32-crossa-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '关联档案二', 'privacy' => 'family', 'archive_type' => 'document',
    ]);
    $memorialId = v320_memorial($owner, $familyId, 'B');
    $eventId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '档案关联事件', 'event_date' => '2023-06-07', 'privacy' => 'family',
    ]);
    ArchiveService::linkMemorial($owner, $archiveId, $memorialId);
    ArchiveService::linkEvent($owner, $archiveId, $eventId);
    Db::insert('memory_facts', [
        'family_id' => $familyId, 'fact_type' => 'event', 'fact_content' => '档案 AI 整理结果',
        'source_type' => 'archive_ocr', 'source_id' => $archiveId, 'source_archive_id' => $archiveId,
        'submitted_by' => (int) $owner['id'], 'verification_status' => 'pending', 'review_status' => 'pending',
    ]);

    $memLinks = ArchiveService::memorialLinks($owner, $archiveId);
    $evLinks = ArchiveService::eventLinks($owner, $archiveId);
    $aiRecords = ArchiveService::aiRecords($owner, $archiveId);
    check(count($memLinks) === 1 && (int) $memLinks[0]['id'] === $memorialId, '档案应返回关联纪念馆');
    check(count($evLinks) === 1 && (int) $evLinks[0]['id'] === $eventId, '档案应返回关联历史事件');
    check(count($aiRecords) === 1 && $aiRecords[0]['fact_content'] === '档案 AI 整理结果', '档案应返回 AI/人工整理记录');

    // 非成员无权通过服务关联或读取
    $blocked = false;
    try {
        ArchiveService::linkEvent($outsider, $archiveId, $eventId);
    } catch (HttpException $e) {
        $blocked = $e->getStatusCode() === 404;
    }
    check($blocked, '非成员关联档案事件应 404');
    check(ArchiveService::memorialLinks($outsider, $archiveId) === [], '非成员读取关联纪念馆应为空');
    check(ArchiveService::aiRecords($outsider, $archiveId) === [], '非成员读取 AI 整理记录应为空');

    // 跨家族纪念馆不可关联
    $otherFamily = FamilyService::create($owner, 'v3.2 其他家族', 'v32-crosso-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $otherMemorial = v320_memorial($owner, $otherFamily, '其他家族');
    $crossBlocked = false;
    try {
        ArchiveService::linkMemorial($owner, $archiveId, $otherMemorial);
    } catch (HttpException $e) {
        $crossBlocked = $e->getStatusCode() === 404;
    }
    check($crossBlocked, '跨家族纪念馆关联应 404');

    // API 与 Web 详情页展示关联结果
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $apiArchive = api('GET', '/api/v1/archives/' . $archiveId, null, $token);
    check($apiArchive['status'] === 200, 'API 档案详情应 200');
    $apiData = $apiArchive['data']['data'] ?? [];
    check(count($apiData['memorial_links'] ?? []) === 1 && count($apiData['event_links'] ?? []) === 1, 'API 档案详情应返回关联纪念馆与事件');
    check(count($apiData['ai_records'] ?? []) === 1, 'API 档案详情应返回 AI 整理记录');

    login((string) $owner['email'], 'FamilyTest@123');
    $web = http('GET', '/archives/' . $archiveId);
    check($web['status'] === 200, 'Web 档案详情应 200');
    check_contains($web['body'], '关联纪念馆与历史事件');
    check_contains($web['body'], '档案关联事件');
    check_contains($web['body'], 'AI 处理记录与人工整理结果');

    // Web 关联/解除动作验证
    $csrf = csrf_token('/archives/' . $archiveId);
    $event2 = FamilyTimelineService::create($owner, $familyId, [
        'title' => 'Web 关联事件', 'event_date' => '2024-01-01', 'privacy' => 'family',
    ]);
    $post = http('POST', '/archives/' . $archiveId . '/event-links', ['_token' => $csrf, 'event_id' => $event2], [], false);
    check($post['status'] === 302, 'Web 关联事件应重定向');
    check((int) Db::value('SELECT COUNT(*) FROM archive_event_links WHERE archive_id = ? AND event_id = ?', [$archiveId, $event2]) === 1, 'Web 关联事件应写入关联表');
    $remove = http('POST', '/archives/' . $archiveId . '/event-links/remove', ['_token' => $csrf, 'event_id' => $event2], [], false);
    check($remove['status'] === 302, 'Web 解除事件关联应重定向');
    check((int) Db::value('SELECT COUNT(*) FROM archive_event_links WHERE archive_id = ? AND event_id = ?', [$archiveId, $event2]) === 0, 'Web 解除事件关联应删除关联行');
});

test('v3.2 阶段3 统一搜索扩展关联纪念馆与数字展馆范围', function (): void {
    $owner = make_family_user('v32-cross-search');
    $familyId = FamilyService::create($owner, 'v3.2 搜索扩展家族', 'v32-crosss-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $memorialId = v320_memorial($owner, $familyId, '搜索');
    Db::update('memorials', ['title' => '搜索纪念馆'], 'id = ?', [$memorialId]);
    $exhibitionId = ExhibitionService::create($owner, $familyId, [
        'title' => '搜索数字展馆', 'privacy' => 'family',
    ]);
    $memRes = \App\Services\FamilySearchService::search($owner, $familyId, ['q' => '搜索', 'scope' => 'memorials']);
    $hasMemorial = false;
    foreach ($memRes['memorials'] as $row) {
        if ((int) $row['id'] === $memorialId) {
            $hasMemorial = true;
        }
    }
    check($hasMemorial, '统一搜索应命中关联纪念馆');
    $exRes = \App\Services\FamilySearchService::search($owner, $familyId, ['q' => '搜索', 'scope' => 'exhibitions']);
    $hasExhibition = false;
    foreach ($exRes['exhibitions'] as $row) {
        if ((int) $row['id'] === $exhibitionId) {
            $hasExhibition = true;
        }
    }
    check($hasExhibition, '统一搜索应命中数字展馆');
});

test('v3.2 阶段3 API 人物详情与 Web 人物详情展示跨域资料', function (): void {
    $owner = make_family_user('v32-cross-web');
    $familyId = FamilyService::create($owner, 'v3.2 人物详情家族', 'v32-crossw-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $personId = FamilyPersonService::create($owner, $familyId, ['name' => '详情人物', 'is_deceased' => 1, 'privacy' => 'family']);
    Db::insert('memory_facts', [
        'family_id' => $familyId, 'person_id' => $personId, 'fact_type' => 'event', 'fact_content' => '详情页事实展示',
        'source_type' => 'user_input', 'source_location' => '家族口传', 'submitted_by' => (int) $owner['id'],
        'verification_status' => 'pending', 'review_status' => 'pending',
    ]);
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('GET', '/api/v1/persons/' . $personId, null, $token);
    check($res['status'] === 200, 'API 人物详情应 200');
    $data = $res['data']['data'] ?? [];
    check(isset($data['relations'], $data['linked_families'], $data['oral_sessions'], $data['facts'], $data['ai_logs']), 'API 人物详情应返回关联资料集合');
    check(count($data['facts'] ?? []) === 1 && $data['facts'][0]['fact_content'] === '详情页事实展示', 'API 人物详情应返回 AI/整理事实');

    login((string) $owner['email'], 'FamilyTest@123');
    $page = http('GET', '/families/' . $familyId . '/persons/' . $personId);
    check($page['status'] === 200, 'Web 人物详情应 200');
    check_contains($page['body'], '所属家族与关联人物');
    check_contains($page['body'], '口述历史');
    check_contains($page['body'], 'AI 整理事实与资料来源');
    check_contains($page['body'], '详情页事实展示');
});
