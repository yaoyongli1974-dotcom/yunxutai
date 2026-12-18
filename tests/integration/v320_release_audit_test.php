<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;
use App\Services\ExhibitionService;
use App\Services\FamilyPersonService;
use App\Services\FamilySearchService;
use App\Services\FamilyService;
use App\Services\GenealogyBookService;
use App\Services\WorkbenchService;

/**
 * v3.2.0 发布前独立复审回归：
 * - 历史 created_by 特权残留（世谱 / 纪年 / 迁徙图）收敛
 * - 公开家族访客不得读取 AI 工坊 / 草稿展馆 / 未核验人物
 * - 平台管理员不再隐式获得家族口述/AI 数据
 * - 工作台统计不泄露家族内部数量
 */

test('v3.2 audit 世谱与迁徙图不再因 created_by 泄露私密人物/事件', function (): void {
    $owner = make_family_user('v32audit-book-owner');
    $familyId = FamilyService::create($owner, '审校世谱家族', 'v32audit-book-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $member = v320_member($owner, $familyId, 'member');

    // owner 创建在世私密人物；普通成员不得通过世谱或迁徙图看到
    $livingId = FamilyPersonService::create($owner, $familyId, [
        'name' => '在世私密人', 'privacy' => 'private', 'is_deceased' => 0,
        'birth_place' => '杭州', 'biography' => '不应出现在世谱中',
    ]);
    \App\Services\FamilyTimelineService::create($owner, $familyId, [
        'title' => '私密事件', 'event_date' => '2024-01-01', 'privacy' => 'private', 'event_type' => 'other',
    ]);
    \App\Services\FamilyTimelineService::create($owner, $familyId, [
        'title' => '公开事件', 'event_date' => '2024-02-02', 'privacy' => 'public', 'event_type' => 'other',
    ]);

    // 普通成员可编译世谱，但只能看到自己有权查看的人物/事件（不含他人在世私密人物）
    $book = GenealogyBookService::compile($member, $familyId);
    $ids = array_map(static fn (array $r): int => (int) $r['id'], $book['persons']);
    check(!in_array($livingId, $ids, true), '普通成员世谱不应包含他人禁止的私密在世人物');
    $eventTitles = array_map(static fn (array $r): string => (string) $r['title'], $book['events']);
    check(!in_array('私密事件', $eventTitles, true), '普通成员世谱不应包含 created_by 私密事件');
    check(in_array('公开事件', $eventTitles, true), '普通成员世谱应包含家族公开事件');

    // owner 仍可见（owner 具备 person.view 权限）
    $ownerVisible = FamilyPersonService::listVisible($owner, $familyId);
    $ownerIds = array_map(static fn (array $r): int => (int) $r['id'], $ownerVisible);
    check(in_array($livingId, $ownerIds, true), 'owner 应可见家族在世私密人物');
    $ownerBook = GenealogyBookService::compile($owner, $familyId);
    $ownerBookIds = array_map(static fn (array $r): int => (int) $r['id'], $ownerBook['persons']);
    check(in_array($livingId, $ownerBookIds, true), 'owner 世谱应包含家族在世私密人物');

    // 非成员（公开家族访客）不得读取含私密人物的世谱
    $publicFamily = FamilyService::create($owner, '审校公开世谱家族', 'v32audit-pubbook-' . bin2hex(random_bytes(4)), ['privacy' => 'public']);
    $stranger = make_family_user('v32audit-book-stranger');
    $denied = false;
    try {
        GenealogyBookService::compile($stranger, $publicFamily);
    } catch (HttpException) {
        $denied = true;
    }
    check($denied, '非成员不应读取家族世谱');

    $memberMap = \App\Services\MigrationMapService::build($member, $familyId);
    $labels = [];
    foreach ($memberMap['nodes'] as $node) {
        foreach ($node['items'] as $item) {
            $labels[] = (string) $item['label'];
        }
    }
    check(!in_array('在世私密人 出生', $labels, true), '迁徙图不应泄露成员不可见的私密人物');
});

test('v3.2 audit 公开家族访客不能读取 AI 工坊与草稿展馆，且不再享受平台管理员口述越权', function (): void {
    $owner = make_family_user('v32audit-public-owner');
    $familyId = FamilyService::create($owner, '审校公开家族', 'v32audit-pub-' . bin2hex(random_bytes(4)), ['privacy' => 'public']);
    $stranger = make_family_user('v32audit-stranger');
    $unverifiedPublic = FamilyPersonService::create($owner, $familyId, [
        'name' => '未核验公开人', 'privacy' => 'public', 'is_deceased' => 1,
    ]);

    $exhDraft = ExhibitionService::create($owner, $familyId, ['title' => '草稿展馆', 'privacy' => 'public']);
    $exhPrivate = ExhibitionService::create($owner, $familyId, ['title' => '私密展馆', 'privacy' => 'private']);
    ExhibitionService::publish($owner, $exhDraft);
    ExhibitionService::publish($owner, $exhPrivate);

    $strangerExh = ExhibitionService::listForFamily($stranger, $familyId);
    $ids = array_map(static fn (array $r): int => (int) $r['id'], $strangerExh);
    check(in_array($exhDraft, $ids, true), '公开家族访客应能看到公开已发布展馆');
    check(!in_array($exhPrivate, $ids, true), '公开家族访客不应看到私密展馆');

    // 平台管理员不再隐式读取家族口述会话
    $admin = make_family_user('v32audit-platform-admin');
    Db::update('users', ['role' => 'admin'], 'id = ?', [(int) $admin['id']]);
    $session = \App\Services\AiWorkflowService::createOralSession($owner, $familyId, ['title' => '管理员不可见口述']);
    check(\App\Services\AiWorkflowService::getVisible($admin, $session) === null, '平台管理员不应隐式读取家族口述会话');

    // 非成员搜索不应看到未核验公开人物
    $res = FamilySearchService::search($stranger, $familyId, ['scope' => 'persons']);
    check(!v320_has_row($res['persons'], $unverifiedPublic), '访客搜索不应包含未核验公开人物');
});

test('v3.2 audit 工作台家族统计仅按角色可见范围计数', function (): void {
    $owner = make_family_user('v32audit-wb-owner');
    $familyId = FamilyService::create($owner, '审校统计家族', 'v32audit-wb-' . bin2hex(random_bytes(4)), ['privacy' => 'private']);
    $member = v320_member($owner, $familyId, 'member');
    FamilyPersonService::create($owner, $familyId, ['name' => '公开可见人', 'privacy' => 'public', 'is_deceased' => 1]);
    Db::update('family_persons', ['verification_status' => 'verified'], 'family_id = ?', [$familyId]);
    FamilyPersonService::create($owner, $familyId, ['name' => '私密人', 'privacy' => 'private', 'is_deceased' => 1]);
    \App\Services\AiWorkflowService::create($owner, $familyId, 'extract_facts', ['text' => '测试统计']);

    $ownerRows = WorkbenchService::myFamilies($owner);
    $ownerStat = null;
    foreach ($ownerRows as $r) {
        if ((int) $r['id'] === $familyId) {
            $ownerStat = $r;
        }
    }
    $memberRows = WorkbenchService::myFamilies($member);
    $memberStat = null;
    foreach ($memberRows as $r) {
        if ((int) $r['id'] === $familyId) {
            $memberStat = $r;
        }
    }
    check($ownerStat !== null && $memberStat !== null, '家族统计应返回当前用户家族');
    $ownerCounts = is_array($ownerStat) ? ($ownerStat['counts'] ?? []) : [];
    $memberCounts = is_array($memberStat) ? ($memberStat['counts'] ?? []) : [];
    check((int) ($ownerCounts['persons'] ?? 0) === 2, 'owner 应看到全部人物计数');
    check((int) ($memberCounts['persons'] ?? 0) === 1, '普通成员人物计数应只含可见人物');
    check((int) ($memberCounts['ai_tasks'] ?? -1) === 0, '普通成员不应看到家族 AI 任务计数');
});
