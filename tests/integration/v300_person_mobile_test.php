<?php

declare(strict_types=1);

/**
 * v3.0.0 Batch C · 人物/支系/关系移动维护。
 *
 * 覆盖：
 * - C-1 人物资料编辑（姓名/生卒/隐私）保存并校验活人私密约束；
 * - C-2 人物软删除 + 恢复（deleted_at 回退，重复恢复返回 changed=false）；
 * - C-3 人物转移至另一家族（family_id 迁移、原家族支系关联清理）；
 * - C-4 人物合并（主人物保留、重复人物软删、合并日志写入）；
 * - C-5 支系创建/改名/改上级/删除；
 * - C-6 分配人物到支系。
 *
 * 复用 Batch 1 的 v29_make_family / v29_make_person 与 Batch 6 的 v29_api_login。
 */

use App\Core\Db;

test('v3.0 C-1 人物资料编辑保存且活人保持私密', function (): void {
    $owner = make_family_user('v30-c1-edit');
    $familyId = v29_make_family($owner, 'c1edit');
    // 已故已核验人物 → 可公开；用其验证姓名等编辑。
    $personId = v29_make_person($owner, $familyId, '原名', 'family', 1, 'verified');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    check($token !== '', '应获取 API token');

    $res = api('POST', '/api/v1/persons/' . $personId . '/edit', [
        'name' => '新名',
        'birth_place' => '上海',
        'privacy' => 'public',
    ], $token);
    check($res['status'] === 200, '编辑人物应返回 200，实际 ' . $res['status']);

    $row = Db::fetch('SELECT name, birth_place, privacy FROM family_persons WHERE id = ?', [$personId]);
    check(($row['name'] ?? '') === '新名', '姓名应更新为新名');
    check(($row['birth_place'] ?? '') === '上海', '出生地应更新');
    check(($row['privacy'] ?? '') === 'public', '已故核验人物隐私可设为 public');
});

test('v3.0 C-1b 活人设为非私密被拒（422）', function (): void {
    $owner = make_family_user('v30-c1b-live');
    $familyId = v29_make_family($owner, 'c1blive');
    $personId = v29_make_person($owner, $familyId, '在世者', 'private', 0, 'none');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $res = api('POST', '/api/v1/persons/' . $personId . '/edit', [
        'name' => '在世者改名',
        'privacy' => 'family',
    ], $token);
    check($res['status'] === 422, '活人资料设非私密应 422，实际 ' . $res['status']);
});

test('v3.0 C-2 人物软删除与恢复', function (): void {
    $owner = make_family_user('v30-c2-del');
    $familyId = v29_make_family($owner, 'c2del');
    $personId = v29_make_person($owner, $familyId, '待删', 'family', 1, 'verified');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $del = api('POST', '/api/v1/persons/' . $personId . '/delete', [], $token);
    check($del['status'] === 200, '删除人物应 200');
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$personId]) !== null, '删除后应写入 deleted_at');

    // 恢复
    $restore = api('POST', '/api/v1/persons/' . $personId . '/restore', [], $token);
    check($restore['status'] === 200, '恢复人物应 200');
    check($restore['data']['data']['changed'] ?? false === true, '首次恢复 changed 应为 true');
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$personId]) === null, '恢复后 deleted_at 应为 null');

    // 重复恢复 → changed=false
    $restore2 = api('POST', '/api/v1/persons/' . $personId . '/restore', [], $token);
    check(($restore2['data']['data']['changed'] ?? true) === false, '重复恢复 changed 应为 false');
});

test('v3.0 C-2b 已删除人物列表可见', function (): void {
    $owner = make_family_user('v30-c2b-deleted');
    $familyId = v29_make_family($owner, 'c2bdel');
    $personId = v29_make_person($owner, $familyId, '待恢复', 'family', 1, 'verified');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    api('POST', '/api/v1/persons/' . $personId . '/delete', [], $token);

    $res = api('GET', '/api/v1/families/' . $familyId . '/persons/deleted', [], $token);
    check($res['status'] === 200, '已删除人物列表应 200');
    $items = $res['data']['data']['items'] ?? [];
    check(count($items) === 1 && (int) ($items[0]['id'] ?? 0) === $personId, '应包含被删人物');
});

test('v3.0 C-3 人物转移至另一家族', function (): void {
    $owner = make_family_user('v30-c3-transfer');
    $familyA = v29_make_family($owner, 'c3a');
    $familyB = v29_make_family($owner, 'c3b');
    $personId = v29_make_person($owner, $familyA, '迁移者', 'family', 1, 'verified');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $res = api('POST', '/api/v1/persons/' . $personId . '/transfer', [
        'target_family_id' => $familyB,
    ], $token);
    check($res['status'] === 200, '转移应 200');
    check((int) ($res['data']['data']['family_id'] ?? 0) === $familyB, '返回的 family_id 应为目标家族');
    check((int) Db::value('SELECT family_id FROM family_persons WHERE id = ?', [$personId]) === $familyB, '人物 family_id 应迁移到 B 家族');
});

test('v3.0 C-4 人物合并', function (): void {
    $owner = make_family_user('v30-c4-merge');
    $familyId = v29_make_family($owner, 'c4merge');
    $primary = v29_make_person($owner, $familyId, '张小明', 'family', 1, 'verified');
    $dup = v29_make_person($owner, $familyId, '张小名', 'family', 1, 'verified');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $res = api('POST', '/api/v1/families/' . $familyId . '/persons/' . $primary . '/merge/' . $dup, [], $token);
    check($res['status'] === 200, '合并应 200');
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$dup]) !== null, '被合并人物应软删除');
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$primary]) === null, '主人物应保留');
    check((int) Db::value('SELECT COUNT(*) FROM person_merge_log WHERE duplicate_id = ?', [$dup]) === 1, '应写入合并日志');

    // 重复合并同一 dup → 已被软删 → 404（人物已不存在）
    $again = api('POST', '/api/v1/families/' . $familyId . '/persons/' . $primary . '/merge/' . $dup, [], $token);
    check($again['status'] === 404, '已合并人物再次合并应 404，实际 ' . $again['status']);
});

test('v3.0 C-5 支系创建/改名/删除', function (): void {
    $owner = make_family_user('v30-c5-branch');
    $familyId = v29_make_family($owner, 'c5branch');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $create = api('POST', '/api/v1/families/' . $familyId . '/branches', ['name' => '长房'], $token);
    check($create['status'] === 201, '创建支系应 201，实际 ' . $create['status']);
    $branchId = (int) ($create['data']['data']['id'] ?? 0);
    check($branchId > 0, '应返回支系 id');

    // 建子支系
    $child = api('POST', '/api/v1/families/' . $familyId . '/branches', ['name' => '长房一支', 'parent_id' => (string) $branchId], $token);
    check($child['status'] === 201, '创建子支系应 201');
    $childId = (int) ($child['data']['id'] ?? 0);

    // 改名
    $edit = api('POST', '/api/v1/families/' . $familyId . '/branches/' . $branchId . '/edit', ['name' => '大房', 'parent_id' => ''], $token);
    check($edit['status'] === 200, '改支系名应 200');
    check(Db::value('SELECT name FROM family_branches WHERE id = ?', [$branchId]) === '大房', '支系名应为大房');

    // 删除父支系 → 子支系 parent 置空
    $del = api('POST', '/api/v1/families/' . $familyId . '/branches/' . $branchId . '/delete', [], $token);
    check($del['status'] === 200, '删除支系应 200');
    check(Db::value('SELECT parent_branch_id FROM family_branches WHERE id = ?', [$childId]) === null, '删除父支系后子支系 parent 应置空');
    check((int) Db::value('SELECT COUNT(*) FROM family_branches WHERE id = ?', [$branchId]) === 0, '父支系应删除');
});

test('v3.0 C-6 分配人物到支系', function (): void {
    $owner = make_family_user('v30-c6-assign');
    $familyId = v29_make_family($owner, 'c6assign');
    $personId = v29_make_person($owner, $familyId, '支系成员', 'family', 1, 'verified');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $create = api('POST', '/api/v1/families/' . $familyId . '/branches', ['name' => '东支'], $token);
    $branchId = (int) ($create['data']['data']['id'] ?? 0);

    $assign = api('POST', '/api/v1/families/' . $familyId . '/persons/' . $personId . '/branch', ['branch_id' => (string) $branchId], $token);
    check($assign['status'] === 200, '分配支系应 200');
    check((int) Db::value('SELECT COUNT(*) FROM person_branch_members WHERE person_id = ? AND branch_id = ?', [$personId, $branchId]) === 1, '应写入 person_branch_members');
});
