<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\GenealogyService;

/**
 * v2.9.0 Batch 3 · E3 家族/人物/关系/支系/时间线全生命周期 CRUD。
 *
 * 覆盖：
 * - E3-1 家族归档 / 停用 / 恢复；
 * - E3-2 人物软删除 / 恢复 / 跨家族转移；
 * - E3-3 支系更新 / 删除（不删除人物）；
 * - E3-4 时间线事件编辑 / 恢复。
 *
 * 复用 Batch 1 定义的 v29_make_family / v29_make_person 助手。
 */

test('v2.9 E3-1 家族归档后不可见且可恢复', function (): void {
    $owner = make_family_user('v29-e31-owner');
    $familyId = v29_make_family($owner, 'e31');

    FamilyService::archive($owner, $familyId);
    check(FamilyService::find($familyId) === null, '归档后 find() 应返回 null（对成员不可见）');
    $status = (string) Db::value('SELECT status FROM families WHERE id = ?', [$familyId]);
    check($status === 'archived', '数据库状态应为 archived，实际 ' . $status);

    // 归档家族出现在可恢复列表。
    $restorable = array_column(FamilyService::restorableForUser($owner), 'id');
    check(in_array($familyId, array_map('intval', $restorable), true), '归档家族应出现在可恢复列表');

    check(FamilyService::restore($owner, $familyId) === true, '恢复应返回 true');
    check(FamilyService::find($familyId) !== null, '恢复后家族应重新可见');
    // 幂等。
    check(FamilyService::restore($owner, $familyId) === false, '已启用家族再恢复应返回 false');
});

test('v2.9 E3-1 停用家族可由管理员恢复', function (): void {
    $owner = make_family_user('v29-e31b-owner');
    $familyId = v29_make_family($owner, 'e31b');
    FamilyService::suspend($owner, $familyId);
    check(FamilyService::find($familyId) === null, '停用后家族不可见');
    check(FamilyService::restore($owner, $familyId) === true, '停用家族应可恢复');
    check(FamilyService::find($familyId) !== null, '恢复后应可见');
});

test('v2.9 E3-2 人物软删除后从谱系隐藏并可恢复', function (): void {
    $owner = make_family_user('v29-e32-owner');
    $familyId = v29_make_family($owner, 'e32');
    $personId = v29_make_person($owner, $familyId, '张三', 'family', 1, 'verified');

    check(FamilyPersonService::getVisible($owner, $personId) !== null, '删除前人物应可见');
    FamilyPersonService::delete($owner, $familyId, $personId);
    check(FamilyPersonService::getVisible($owner, $personId) === null, '删除后人物不应可见');
    $row = Db::fetch('SELECT deleted_at, privacy, verification_status FROM family_persons WHERE id = ?', [$personId]);
    check($row !== null && $row['deleted_at'] !== null, '应写入 deleted_at');
    check((string) $row['privacy'] === 'private', '删除后隐私应回退为 private');

    check(FamilyPersonService::restore($owner, $familyId, $personId) === true, '恢复应返回 true');
    check(FamilyPersonService::getVisible($owner, $personId) !== null, '恢复后人物应可见');
    check(FamilyPersonService::restore($owner, $familyId, $personId) === false, '未删除人物再恢复应返回 false');
});

test('v2.9 E3-2 人物可转移到另一个家族', function (): void {
    $owner = make_family_user('v29-e32b-owner');
    $familyA = v29_make_family($owner, 'e32b-a');
    $familyB = v29_make_family($owner, 'e32b-b');
    $personId = v29_make_person($owner, $familyA, '李四', 'family', 1, 'verified');

    FamilyPersonService::transfer($owner, $familyA, $personId, $familyB);
    $row = Db::fetch('SELECT family_id FROM family_persons WHERE id = ?', [$personId]);
    check((int) $row['family_id'] === $familyB, '人物应归属目标家族，实际 ' . (int) $row['family_id']);
    // 原家族不再能通过家族内查询看到（deleted_at 为空但 family_id 已变）。
    check((int) Db::value('SELECT COUNT(*) FROM family_persons WHERE family_id = ? AND id = ?', [$familyA, $personId]) === 0,
        '原家族列表不应再包含该人物');
});

test('v2.9 E3-3 支系可更新与删除且不删人物', function (): void {
    $owner = make_family_user('v29-e33-owner');
    $familyId = v29_make_family($owner, 'e33');
    $branchId = GenealogyService::createBranch($owner, $familyId, '长房', null);
    $personId = v29_make_person($owner, $familyId, '王五', 'family', 1, 'verified');
    GenealogyService::assignBranch($owner, $familyId, $personId, $branchId);

    GenealogyService::updateBranch($owner, $familyId, $branchId, '长房（修订）', null);
    check((string) Db::value('SELECT name FROM family_branches WHERE id = ?', [$branchId]) === '长房（修订）', '支系名称应更新');

    GenealogyService::deleteBranch($owner, $familyId, $branchId);
    check((int) Db::value('SELECT COUNT(*) FROM family_branches WHERE id = ?', [$branchId]) === 0, '支系应被删除');
    check((int) Db::value('SELECT COUNT(*) FROM person_branch_members WHERE branch_id = ?', [$branchId]) === 0, '支系成员关联应清除');
    // 人物本身保留。
    check(FamilyPersonService::getVisible($owner, $personId) !== null, '删除支系不应删除人物');
});

test('v2.9 E3-4 时间线事件可编辑并恢复', function (): void {
    $owner = make_family_user('v29-e34-owner');
    $familyId = v29_make_family($owner, 'e34');
    $eventId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '原始事件', 'event_date' => '2000-01-01', 'privacy' => 'family', 'source_type' => 'user_input',
    ]);

    FamilyTimelineService::update($owner, $eventId, [
        'title' => '修订事件', 'event_date' => '2001-02-03', 'privacy' => 'family', 'source_type' => 'user_input',
        'description' => '补充说明',
    ]);
    $event = Db::fetch('SELECT title, event_date, description FROM family_events WHERE id = ?', [$eventId]);
    check((string) $event['title'] === '修订事件', '事件标题应更新');
    check((string) $event['event_date'] === '2001-02-03', '事件日期应更新');

    FamilyTimelineService::archive($owner, $eventId);
    check(FamilyTimelineService::event($owner, $eventId) === null, '归档后 event() 应返回 null');
    check(FamilyTimelineService::restore($owner, $eventId) === true, '恢复应返回 true');
    check(FamilyTimelineService::event($owner, $eventId) !== null, '恢复后事件应可见');
    check(FamilyTimelineService::restore($owner, $eventId) === false, '未归档事件再恢复应返回 false');
});
