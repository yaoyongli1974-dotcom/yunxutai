<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;
use App\Services\ArchiveService;
use App\Services\FamilyPersonService;
use App\Services\FamilyQaService;
use App\Services\FamilySearchService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\GenealogyService;
use App\Services\HeirloomService;

/**
 * v3.2.0 阶段 1：人物主数据闭环、搜索权限、年份过滤、合并撤销与候选审核。
 */

function v320_family(array $owner, string $label, string $privacy = 'private'): int
{
    return FamilyService::create($owner, 'v3.2 家族 ' . $label, 'v32-' . $label . '-' . bin2hex(random_bytes(4)), ['privacy' => $privacy]);
}

function v320_member(array $owner, int $familyId, string $role): array
{
    $user = make_family_user('v32-' . $role);
    $invite = FamilyService::invite($owner, $familyId, (string) $user['email'], $role);
    FamilyService::acceptInvitation($user, (string) $invite['token']);
    Policy::clearCache();
    return $user;
}

/** @param list<array<string,mixed>> $rows */
function v320_has_row(array $rows, int $id): bool
{
    foreach ($rows as $row) {
        if ((int) ($row['id'] ?? 0) === $id) {
            return true;
        }
    }
    return false;
}

/** @param array<string,mixed> $user */
function v320_search_rows(array $user, int $familyId, string $scope): array
{
    return FamilySearchService::search($user, $familyId, ['scope' => $scope]);
}

test('v3.2 阶段1 人物创建/更新同步 persons 主表', function (): void {
    $owner = make_family_user('v32-sync');
    $familyId = v320_family($owner, 'sync');
    $personId = FamilyPersonService::create($owner, $familyId, [
        'name' => '同步人物',
        'gender' => 'male',
        'birth_date' => '1940-01-02',
        'death_date' => '2010-03-04',
        'birth_place' => '江苏',
        'death_place' => '上海',
        'biography' => '同步生平',
        'is_deceased' => 1,
        'privacy' => 'family',
    ]);
    $fp = Db::fetch('SELECT * FROM family_persons WHERE id = ?', [$personId]);
    check($fp !== null && !empty($fp['person_id']), '家族人物应写入 person_id');
    $personIdMaster = (int) $fp['person_id'];
    $person = Db::fetch('SELECT * FROM persons WHERE id = ?', [$personIdMaster]);
    check($person !== null, '应创建 persons 主表记录');
    check($person['full_name'] === '同步人物' && $person['bio'] === '同步生平', 'persons 字段应与创建数据一致');
    check($person['birth_place'] === '江苏' && $person['death_place'] === '上海', 'persons 地点应同步');
    check($person['gender'] === 'male', 'persons 性别应同步');
    check($person['deleted_at'] === null, '新建 persons 不应已删除');
    $dir = Db::fetch('SELECT * FROM person_directory WHERE person_id = ? LIMIT 1', [$personIdMaster]);
    check($dir !== null && (int) $dir['family_person_id'] === $personId, 'person_directory 应可见新建家族人物');

    FamilyPersonService::update($owner, $familyId, $personId, [
        'name' => '同步人物改',
        'biography' => '同步生平已改',
        'birth_date' => '1941-02-03',
    ]);
    $person = Db::fetch('SELECT * FROM persons WHERE id = ?', [$personIdMaster]);
    check($person['full_name'] === '同步人物改', '更新应同步 persons.full_name');
    check($person['bio'] === '同步生平已改', '更新应同步 persons.bio');
    check($person['birth_date'] === '1941-02-03', '更新应同步 persons.birth_date');
});

test('v3.2 阶段1 共享人物删除/恢复规则与转移保留 person_id', function (): void {
    $owner = make_family_user('v32-share');
    $familyA = v320_family($owner, 'share-a');
    $familyB = v320_family($owner, 'share-b');
    $fpA = FamilyPersonService::create($owner, $familyA, [
        'name' => '共享人物', 'is_deceased' => 1, 'privacy' => 'family',
    ]);
    $personId = (int) Db::value('SELECT person_id FROM family_persons WHERE id = ?', [$fpA]);
    check($personId > 0, '主表 person_id 应存在');
    $fpB = (int) Db::insert('family_persons', [
        'family_id' => $familyB,
        'person_id' => $personId,
        'name' => '共享人物',
        'privacy' => 'family',
        'verification_status' => 'none',
        'is_deceased' => 1,
        'created_by' => (int) $owner['id'],
    ]);
    FamilyPersonService::delete($owner, $familyA, $fpA);
    check(Db::value('SELECT deleted_at FROM persons WHERE id = ?', [$personId]) === null, '仍有活跃家族引用时不得软删 persons');
    FamilyPersonService::delete($owner, $familyB, $fpB);
    check(Db::value('SELECT deleted_at FROM persons WHERE id = ?', [$personId]) !== null, '无活跃家族引用时应软删 persons');
    check(FamilyPersonService::restore($owner, $familyB, $fpB) === true, '恢复共享人物应成功');
    check(Db::value('SELECT deleted_at FROM persons WHERE id = ?', [$personId]) === null, '恢复时应清除 persons.deleted_at');

    $fpC = FamilyPersonService::create($owner, $familyA, [
        'name' => '转移人物', 'is_deceased' => 1, 'privacy' => 'family',
    ]);
    $personC = (int) Db::value('SELECT person_id FROM family_persons WHERE id = ?', [$fpC]);
    FamilyPersonService::transfer($owner, $familyA, $fpC, $familyB);
    check((int) Db::value('SELECT family_id FROM family_persons WHERE id = ?', [$fpC]) === $familyB, '转移应更新 family_id');
    check((int) Db::value('SELECT person_id FROM family_persons WHERE id = ?', [$fpC]) === $personC, '转移应保留 person_id');
    check(Db::value('SELECT id FROM persons WHERE id = ?', [$personC]) !== null, '转移后 persons 主表仍存在');
});

test('v3.2 阶段1 人物合并保存快照并支持完整撤销', function (): void {
    $owner = make_family_user('v32-merge');
    $familyId = v320_family($owner, 'merge');
    $primaryId = FamilyPersonService::create($owner, $familyId, [
        'name' => '合并主人物', 'is_deceased' => 1, 'privacy' => 'family',
    ]);
    $duplicateId = FamilyPersonService::create($owner, $familyId, [
        'name' => '合并重复人物', 'is_deceased' => 1, 'privacy' => 'family',
    ]);
    $branchId = GenealogyService::createBranch($owner, $familyId, '合并支系', null);
    GenealogyService::assignBranch($owner, $familyId, $duplicateId, $branchId);
    $eventId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '合并事件', 'event_date' => '2020-01-01', 'privacy' => 'family', 'person_ids' => [$duplicateId],
    ]);
    $relationId = GenealogyService::submit($owner, $familyId, $primaryId, $duplicateId, 'sibling');

    check((int) Db::value('SELECT COUNT(*) FROM person_branch_members WHERE person_id = ? AND branch_id = ?', [$duplicateId, $branchId]) === 1, '合并前支系关系应存在');
    check((int) Db::value('SELECT COUNT(*) FROM family_event_persons WHERE event_id = ? AND person_id = ?', [$eventId, $duplicateId]) === 1, '合并前事件人物应存在');

    GenealogyService::mergePersons($owner, $familyId, $primaryId, $duplicateId);
    $log = Db::fetch('SELECT * FROM person_merge_log WHERE duplicate_id = ? ORDER BY id DESC LIMIT 1', [$duplicateId]);
    check($log !== null && (string) $log['status'] === 'merged', '合并日志应标记 merged');
    check(trim((string) ($log['snapshot_json'] ?? '')) !== '', '合并日志应保存快照');
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$duplicateId]) !== null, '被合并人物应软删除');
    check((int) Db::value('SELECT COUNT(*) FROM person_branch_members WHERE person_id = ? AND branch_id = ?', [$primaryId, $branchId]) === 1, '支系关系应迁移到主人物');
    check((int) Db::value('SELECT COUNT(*) FROM family_event_persons WHERE event_id = ? AND person_id = ?', [$eventId, $primaryId]) === 1, '事件人物应迁移到主人物');
    check(Db::value('SELECT id FROM person_relationships WHERE id = ?', [$relationId]) === null, '合并后指向自身的关系应被去重删除');

    GenealogyService::restoreMerge($owner, $familyId, (int) $log['id']);
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$duplicateId]) === null, '撤销后重复人物应恢复为活跃');
    check((int) Db::value('SELECT COUNT(*) FROM person_branch_members WHERE person_id = ? AND branch_id = ?', [$duplicateId, $branchId]) === 1, '撤销后支系关系应回到重复人物');
    check((int) Db::value('SELECT COUNT(*) FROM family_event_persons WHERE event_id = ? AND person_id = ?', [$eventId, $duplicateId]) === 1, '撤销后事件人物应回到重复人物');
    check((int) Db::value('SELECT person_b_id FROM person_relationships WHERE id = ?', [$relationId]) === $duplicateId, '撤销后关系应回到重复人物');
    check((string) Db::value('SELECT status FROM person_merge_log WHERE id = ?', [$log['id']]) === 'reverted', '合并日志应标记 reverted');
    check((int) Db::value('SELECT COUNT(*) FROM person_branch_members WHERE person_id = ? AND branch_id = ?', [$primaryId, $branchId]) === 0, '撤销后主人物不应残留迁移关系');
});

test('v3.2 阶段1 合并后数据变更时拒绝自动撤销', function (): void {
    $owner = make_family_user('v32-merge-conflict');
    $familyId = v320_family($owner, 'merge-conflict');
    $primaryId = FamilyPersonService::create($owner, $familyId, ['name' => '冲突主人物', 'is_deceased' => 1, 'privacy' => 'family']);
    $duplicateId = FamilyPersonService::create($owner, $familyId, ['name' => '冲突重复人物', 'is_deceased' => 1, 'privacy' => 'family']);
    GenealogyService::mergePersons($owner, $familyId, $primaryId, $duplicateId);
    $logId = (int) Db::value('SELECT id FROM person_merge_log WHERE duplicate_id = ? ORDER BY id DESC LIMIT 1', [$duplicateId]);
    FamilyPersonService::update($owner, $familyId, $primaryId, ['name' => '合并后被修改']);
    $blocked = false;
    try {
        GenealogyService::restoreMerge($owner, $familyId, $logId);
    } catch (HttpException $e) {
        $blocked = $e->getStatusCode() === 409;
    }
    check($blocked, '合并后主人物被修改时应 409 拒绝自动撤销');
    check((string) Db::value('SELECT status FROM person_merge_log WHERE id = ?', [$logId]) === 'merged', '冲突拒绝后日志仍应为 merged');
});

test('v3.2 阶段1 重复人物候选可审核合并或忽略', function (): void {
    $owner = make_family_user('v32-candidate');
    $familyId = v320_family($owner, 'candidate');
    $a = FamilyPersonService::create($owner, $familyId, ['name' => '候选甲', 'is_deceased' => 1, 'privacy' => 'family']);
    $b = FamilyPersonService::create($owner, $familyId, ['name' => '候选乙', 'is_deceased' => 1, 'privacy' => 'family']);
    $c = FamilyPersonService::create($owner, $familyId, ['name' => '候选丙', 'is_deceased' => 1, 'privacy' => 'family']);
    $d = FamilyPersonService::create($owner, $familyId, ['name' => '候选丁', 'is_deceased' => 1, 'privacy' => 'family']);
    $personA = (int) Db::value('SELECT person_id FROM family_persons WHERE id = ?', [$a]);
    $personB = (int) Db::value('SELECT person_id FROM family_persons WHERE id = ?', [$b]);
    $personC = (int) Db::value('SELECT person_id FROM family_persons WHERE id = ?', [$c]);
    $personD = (int) Db::value('SELECT person_id FROM family_persons WHERE id = ?', [$d]);
    $candReject = (int) Db::insert('person_merge_candidates', [
        'family_id' => $familyId, 'person_id' => $personA, 'candidate_person_id' => $personB, 'reason' => '测试同名',
    ]);
    $candMerge = (int) Db::insert('person_merge_candidates', [
        'family_id' => $familyId, 'person_id' => $personC, 'candidate_person_id' => $personD, 'reason' => '测试同名',
    ]);
    $list = GenealogyService::mergeCandidates($owner, $familyId);
    check(v320_has_row($list, $candReject) && v320_has_row($list, $candMerge), '候选列表应包含待审核记录');

    GenealogyService::reviewMergeCandidate($owner, $familyId, $candReject, 'reject');
    check((string) Db::value('SELECT status FROM person_merge_candidates WHERE id = ?', [$candReject]) === 'rejected', '忽略候选应标记 rejected');
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$b]) === null, '忽略候选不得合并人物');

    GenealogyService::reviewMergeCandidate($owner, $familyId, $candMerge, 'merge');
    check((string) Db::value('SELECT status FROM person_merge_candidates WHERE id = ?', [$candMerge]) === 'merged', '接受候选应标记 merged');
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$d]) !== null, '接受候选后重复人物应软删除');
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$c]) === null, '接受候选后主人物仍活跃');
});

test('v3.2 阶段1 年份过滤同列成对区间与边界校验', function (): void {
    $owner = make_family_user('v32-year');
    $familyId = v320_family($owner, 'year');
    $spanning = FamilyPersonService::create($owner, $familyId, [
        'name' => '跨寿命人物', 'birth_date' => '1932-04-10', 'death_date' => '2008-10-01',
        'is_deceased' => 1, 'privacy' => 'family',
    ]);
    $bornIn = FamilyPersonService::create($owner, $familyId, [
        'name' => '出生于区间', 'birth_date' => '1955-05-05', 'is_deceased' => 1, 'privacy' => 'family',
    ]);
    $diedIn = FamilyPersonService::create($owner, $familyId, [
        'name' => '去世于区间', 'death_date' => '1957-03-03', 'is_deceased' => 1, 'privacy' => 'family',
    ]);
    $leap = FamilyPersonService::create($owner, $familyId, [
        'name' => '闰年人物', 'birth_date' => '2000-02-29', 'is_deceased' => 1, 'privacy' => 'family',
    ]);

    $range = FamilySearchService::search($owner, $familyId, [
        'scope' => 'persons', 'year_from' => 1950, 'year_to' => 1960,
    ]);
    check(!v320_has_row($range['persons'], $spanning), '1932-2008 不应命中 1950-1960 区间');
    check(v320_has_row($range['persons'], $bornIn), '出生在区间应命中');
    check(v320_has_row($range['persons'], $diedIn), '去世在区间应命中（即使出生为空）');

    $fromOnly = FamilySearchService::search($owner, $familyId, ['scope' => 'persons', 'year_from' => 2005]);
    check(v320_has_row($fromOnly['persons'], $spanning), '仅起始年份应命中 2008 去世人物');
    $toOnly = FamilySearchService::search($owner, $familyId, ['scope' => 'persons', 'year_to' => 1935]);
    check(v320_has_row($toOnly['persons'], $spanning), '仅结束年份应命中 1932 出生人物');

    $equal = FamilySearchService::search($owner, $familyId, ['scope' => 'persons', 'year_from' => 1955, 'year_to' => 1955]);
    check(v320_has_row($equal['persons'], $bornIn), '起止相等年份应命中');
    $leapRes = FamilySearchService::search($owner, $familyId, ['scope' => 'persons', 'year_from' => 2000, 'year_to' => 2000]);
    check(v320_has_row($leapRes['persons'], $leap), '闰年日期应可命中');

    $inverted = FamilySearchService::search($owner, $familyId, ['scope' => 'persons', 'year_from' => 1960, 'year_to' => 1950]);
    check($inverted['total'] === 0 && $inverted['persons'] === [], '起始大于结束应返回空结果');
    $bad = FamilySearchService::search($owner, $familyId, ['scope' => 'persons', 'year_from' => 99]);
    check($bad['total'] === 0, '非法年份应返回空结果');
});

test('v3.2 阶段1 家族问答语料仅使用已授权口述内容', function (): void {
    $owner = make_family_user('v32-qa');
    $familyId = v320_family($owner, 'qa');
    $personId = FamilyPersonService::create($owner, $familyId, ['name' => '问答人物', 'is_deceased' => 1, 'privacy' => 'family']);
    $sessionId = (int) Db::insert('oral_history_sessions', [
        'family_id' => $familyId,
        'title' => '口述测试',
        'interviewee_person_id' => $personId,
        'consent_status' => 'revoked',
        'created_by' => (int) $owner['id'],
    ]);
    Db::insert('oral_history_segments', [
        'session_id' => $sessionId,
        'speaker' => '讲述人',
        'transcript' => '星河秘密往事记录',
        'review_status' => 'confirmed',
    ]);
    $blocked = FamilyQaService::ask($owner, $familyId, '星河秘密');
    check($blocked['citations'] === [], '未授权口述内容不得进入家族问答语料');
    Db::update('oral_history_sessions', ['consent_status' => 'granted'], 'id = ?', [$sessionId]);
    $allowed = FamilyQaService::ask($owner, $familyId, '星河秘密');
    check(count($allowed['citations']) === 1 && $allowed['citations'][0]['source_type'] === 'oral', '授权有效后已审核口述片段应可命中');
});

test('v3.2 阶段1 统一搜索权限角色矩阵（人物/档案/事件/传家宝）', function (): void {
    $owner = make_family_user('v32-search-owner');
    $familyId = v320_family($owner, 'search-private');
    $admin = v320_member($owner, $familyId, 'admin');
    $genealogy = v320_member($owner, $familyId, 'genealogy_editor');
    $archiveEditor = v320_member($owner, $familyId, 'archive_editor');
    $member = v320_member($owner, $familyId, 'member');
    $guest = v320_member($owner, $familyId, 'guest');
    $outsider = make_family_user('v32-search-out');

    $pPrivate = FamilyPersonService::create($owner, $familyId, ['name' => '私密逝者', 'is_deceased' => 1, 'privacy' => 'private']);
    $pDisputed = FamilyPersonService::create($owner, $familyId, ['name' => '争议逝者', 'is_deceased' => 1, 'privacy' => 'family']);
    Db::update('family_persons', ['verification_status' => 'disputed'], 'id = ?', [$pDisputed]);
    $pLiving = FamilyPersonService::create($owner, $familyId, ['name' => '在世人物', 'is_deceased' => 0, 'privacy' => 'private']);
    $pFamily = FamilyPersonService::create($owner, $familyId, ['name' => '家族逝者', 'is_deceased' => 1, 'privacy' => 'family']);
    $pPublicUnverified = FamilyPersonService::create($owner, $familyId, ['name' => '未核验公开', 'is_deceased' => 1, 'privacy' => 'public']);
    $pPublicVerified = FamilyPersonService::create($owner, $familyId, ['name' => '已核验公开', 'is_deceased' => 1, 'privacy' => 'public']);
    Db::update('family_persons', ['verification_status' => 'verified'], 'id = ?', [$pPublicVerified]);

    $ownerRows = v320_search_rows($owner, $familyId, 'persons')['persons'];
    check(v320_has_row($ownerRows, $pPrivate) && v320_has_row($ownerRows, $pDisputed) && v320_has_row($ownerRows, $pLiving) && v320_has_row($ownerRows, $pPublicVerified), 'owner 应看到私密/争议/在世/已核验公开人物');
    check(!v320_has_row($ownerRows, $pPublicUnverified), 'owner 不应看到未核验公开人物');
    $adminRows = v320_search_rows($admin, $familyId, 'persons')['persons'];
    check(v320_has_row($adminRows, $pPrivate) && v320_has_row($adminRows, $pDisputed), 'admin 应看到私密/争议人物');
    $genealogyRows = v320_search_rows($genealogy, $familyId, 'persons')['persons'];
    check(v320_has_row($genealogyRows, $pPrivate) && v320_has_row($genealogyRows, $pLiving), 'genealogy_editor 应看到私密/在世人物');
    check(!v320_has_row($genealogyRows, $pDisputed), 'genealogy_editor 不应看到争议人物');
    $archiveRows = v320_search_rows($archiveEditor, $familyId, 'persons')['persons'];
    check(!v320_has_row($archiveRows, $pPrivate) && !v320_has_row($archiveRows, $pLiving) && !v320_has_row($archiveRows, $pDisputed), 'archive_editor 不应看到私密/在世/争议人物');
    check(v320_has_row($archiveRows, $pFamily) && v320_has_row($archiveRows, $pPublicVerified), 'archive_editor 应看到家族/已核验公开人物');
    $memberRows = v320_search_rows($member, $familyId, 'persons')['persons'];
    $guestRows = v320_search_rows($guest, $familyId, 'persons')['persons'];
    check(!v320_has_row($memberRows, $pPrivate) && !v320_has_row($memberRows, $pLiving), 'member 不应看到私密/在世人物（无创建者例外）');
    check(v320_has_row($memberRows, $pFamily) && v320_has_row($memberRows, $pPublicVerified), 'member 应看到家族/已核验公开人物');
    check($guestRows === $memberRows || (v320_has_row($guestRows, $pFamily) && !v320_has_row($guestRows, $pPrivate)), 'guest 应与 member 相同隐私边界');

    // 档案：私密档案仅 owner/admin/archive_editor 可见
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '私密档案', 'privacy' => 'private', 'archive_type' => 'document',
    ]);
    foreach ([[$owner, true], [$admin, true], [$archiveEditor, true], [$genealogy, false], [$member, false], [$guest, false]] as [$u, $expected]) {
        $rows = v320_search_rows($u, $familyId, 'archives')['archives'];
        check(v320_has_row($rows, $archiveId) === $expected, '私密档案搜索可见性与 Policy 不一致');
    }

    // 事件：私密事件仅 owner/admin 可见
    $eventId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '私密事件', 'event_date' => '2020-02-02', 'privacy' => 'private',
    ]);
    check(v320_has_row(v320_search_rows($owner, $familyId, 'events')['events'], $eventId), 'owner 应看到私密事件');
    check(v320_has_row(v320_search_rows($admin, $familyId, 'events')['events'], $eventId), 'admin 应看到私密事件');
    check(!v320_has_row(v320_search_rows($genealogy, $familyId, 'events')['events'], $eventId), 'genealogy_editor 不应看到私密事件');
    check(!v320_has_row(v320_search_rows($archiveEditor, $familyId, 'events')['events'], $eventId), 'archive_editor 不应看到私密事件');
    check(!v320_has_row(v320_search_rows($member, $familyId, 'events')['events'], $eventId), 'member 不应看到私密事件');

    // 传家宝：私密器物仅 owner/admin/archive_editor 可见
    $heirloomId = HeirloomService::create($owner, $familyId, [
        'name' => '私密传家宝', 'privacy' => 'private',
    ]);
    check(v320_has_row(v320_search_rows($owner, $familyId, 'heirlooms')['heirlooms'], $heirloomId), 'owner 应看到私密传家宝');
    check(v320_has_row(v320_search_rows($admin, $familyId, 'heirlooms')['heirlooms'], $heirloomId), 'admin 应看到私密传家宝');
    check(v320_has_row(v320_search_rows($archiveEditor, $familyId, 'heirlooms')['heirlooms'], $heirloomId), 'archive_editor 应看到私密传家宝');
    check(!v320_has_row(v320_search_rows($genealogy, $familyId, 'heirlooms')['heirlooms'], $heirloomId), 'genealogy_editor 不应看到私密传家宝');
    check(!v320_has_row(v320_search_rows($member, $familyId, 'heirlooms')['heirlooms'], $heirloomId), 'member 不应看到私密传家宝');

    $blockedOutsider = false;
    try {
        FamilySearchService::search($outsider, $familyId, ['scope' => 'all']);
    } catch (HttpException $e) {
        $blockedOutsider = $e->getStatusCode() === 404;
    }
    check($blockedOutsider, '非成员搜索私密家族应 404');

    // 公开家族：非成员仅见已核验公开逝者人物与公开 active/archived 档案
    $owner2 = make_family_user('v32-search-public');
    $publicFamily = v320_family($owner2, 'search-public', 'public');
    $pubVerified = FamilyPersonService::create($owner2, $publicFamily, ['name' => '公开已核验', 'is_deceased' => 1, 'privacy' => 'public']);
    Db::update('family_persons', ['verification_status' => 'verified'], 'id = ?', [$pubVerified]);
    $pubUnverified = FamilyPersonService::create($owner2, $publicFamily, ['name' => '公开未核验', 'is_deceased' => 1, 'privacy' => 'public']);
    $pubFamilyPerson = FamilyPersonService::create($owner2, $publicFamily, ['name' => '公开家族可见', 'is_deceased' => 1, 'privacy' => 'family']);
    $pubLivingPublic = FamilyPersonService::create($owner2, $publicFamily, ['name' => '公开在世', 'is_deceased' => 0, 'privacy' => 'private']);
    $outRows = v320_search_rows($outsider, $publicFamily, 'persons')['persons'];
    check(v320_has_row($outRows, $pubVerified), '非成员应看到公开已核验逝者');
    check(!v320_has_row($outRows, $pubUnverified), '非成员不应看到未核验公开人物');
    check(!v320_has_row($outRows, $pubFamilyPerson), '非成员不应看到 family 人物');
    check(!v320_has_row($outRows, $pubLivingPublic), '非成员不应看到在世人物');

    $pubArchive = ArchiveService::create($owner2, $publicFamily, [
        'title' => '公开待删除档案', 'privacy' => 'public', 'archive_type' => 'document',
    ]);
    Db::update('archives', ['status' => 'delete_requested'], 'id = ?', [$pubArchive]);
    check(!v320_has_row(v320_search_rows($outsider, $publicFamily, 'archives')['archives'], $pubArchive), '非成员不应看到 delete_requested 档案');
    check(v320_has_row(v320_search_rows($owner2, $publicFamily, 'archives')['archives'], $pubArchive), '成员应看到家族 delete_requested 档案');
});

test('v3.2 阶段1 禁用账号与退出成员搜索权限即时失效', function (): void {
    $owner = make_family_user('v32-status-owner');
    $privateFamily = v320_family($owner, 'status-private');
    $member = v320_member($owner, $privateFamily, 'member');
    $personId = FamilyPersonService::create($owner, $privateFamily, ['name' => '状态人物', 'is_deceased' => 1, 'privacy' => 'family']);
    check(v320_has_row(v320_search_rows($member, $privateFamily, 'persons')['persons'], $personId), '活跃成员应可搜索家族人物');

    Db::update('users', ['status' => 'disabled'], 'id = ?', [(int) $member['id']]);
    Policy::clearCache();
    $disabledBlocked = false;
    try {
        FamilySearchService::search($member, $privateFamily, ['scope' => 'persons']);
    } catch (HttpException $e) {
        $disabledBlocked = $e->getStatusCode() === 404;
    }
    check($disabledBlocked, '被禁用账号搜索私密家族应 404');
    Db::update('users', ['status' => 'active'], 'id = ?', [(int) $member['id']]);
    Policy::clearCache();

    Db::update('family_members', ['status' => 'left'], 'family_id = ? AND user_id = ?', [$privateFamily, (int) $member['id']]);
    Policy::clearCache();
    $leftBlocked = false;
    try {
        FamilySearchService::search($member, $privateFamily, ['scope' => 'persons']);
    } catch (HttpException $e) {
        $leftBlocked = $e->getStatusCode() === 404;
    }
    check($leftBlocked, '退出成员搜索私密家族应 404');

    $publicFamily = v320_family($owner, 'status-public', 'public');
    $publicMember = v320_member($owner, $publicFamily, 'member');
    $familyPerson = FamilyPersonService::create($owner, $publicFamily, ['name' => '公开家族内人物', 'is_deceased' => 1, 'privacy' => 'family']);
    check(v320_has_row(v320_search_rows($publicMember, $publicFamily, 'persons')['persons'], $familyPerson), '公开家族成员应可搜索家族人物');
    Db::update('family_members', ['status' => 'left'], 'family_id = ? AND user_id = ?', [$publicFamily, (int) $publicMember['id']]);
    Policy::clearCache();
    $afterLeave = v320_search_rows($publicMember, $publicFamily, 'persons')['persons'];
    check(!v320_has_row($afterLeave, $familyPerson), '退出成员在公开家族中不应再看到 family 人物');
});
