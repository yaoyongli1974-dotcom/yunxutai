<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\ArchiveService;

/**
 * v2.9.0 Batch 2 · E2 档案全生命周期维护。
 *
 * 覆盖：
 * - E2-1 批量操作（归档 / 恢复 / 打标签 / 申请删除，逐条校验 + 计数）；
 * - E2-2 历史版本回滚（生成新版本 + 版本链连续）；
 * - E2-3 归档 / 待删除档案恢复；
 * - E2-4 列表筛选与分页（隐私不越权）。
 *
 * 复用 Batch 1 定义的 v29_make_family / v29_make_archive 助手。
 */

test('v2.9 E2-2 回滚写入新版本并还原字段', function (): void {
    $owner = make_family_user('v29-e22-owner');
    $familyId = v29_make_family($owner, 'e22');
    $archiveId = v29_make_archive($owner, $familyId, '原始标题', 'family');
    // v1 是创建时的快照。做一次编辑 → 生成 v2（旧值）。
    ArchiveService::update($owner, $archiveId, ['title' => '第一次修改', 'description' => '新描述']);
    $current = ArchiveService::getVisible($owner, $archiveId);
    check($current !== null && (string) $current['title'] === '第一次修改', '编辑后标题应为第一次修改');

    $versionsBefore = ArchiveService::versions($owner, $archiveId);
    $maxBefore = 0;
    foreach ($versionsBefore as $v) {
        $maxBefore = max($maxBefore, (int) $v['version']);
    }
    // 回滚到 v1（原始标题）。
    ArchiveService::rollback($owner, $archiveId, 1);
    $after = ArchiveService::getVisible($owner, $archiveId);
    check($after !== null && (string) $after['title'] === '原始标题', '回滚后标题应还原为原始标题，实际 ' . (string) ($after['title'] ?? ''));

    $versionsAfter = ArchiveService::versions($owner, $archiveId);
    $maxAfter = 0;
    foreach ($versionsAfter as $v) {
        $maxAfter = max($maxAfter, (int) $v['version']);
    }
    check($maxAfter === $maxBefore + 1, '回滚应新增一个版本号（' . $maxBefore . ' → ' . $maxAfter . '）');
    $latest = $versionsAfter[0];
    check((string) $latest['change_note'] === '回滚到版本 v1', '最新版本变更说明应记录回滚，实际 ' . (string) $latest['change_note']);
});

test('v2.9 E2-3 归档档案恢复为在用状态并可逆', function (): void {
    $owner = make_family_user('v29-e23-owner');
    $familyId = v29_make_family($owner, 'e23');
    $archiveId = v29_make_archive($owner, $familyId, '待归档档案', 'family');
    ArchiveService::update($owner, $archiveId, ['status' => 'archived']);
    $archived = ArchiveService::getVisible($owner, $archiveId);
    check($archived !== null && (string) $archived['status'] === 'archived', '编辑表单应能把档案置为归档');

    $changed = ArchiveService::restore($owner, $archiveId);
    check($changed === true, '恢复应返回 true（状态确实变化）');
    $restored = ArchiveService::getVisible($owner, $archiveId);
    check($restored !== null && (string) $restored['status'] === 'active', '恢复后状态应为 active');
    // 幂等：再次恢复不应重复变更。
    check(ArchiveService::restore($owner, $archiveId) === false, '已在使用中再恢复应返回 false');
});

test('v2.9 E2-3 待删除申请可被撤回恢复为在用', function (): void {
    $owner = make_family_user('v29-e23b-owner');
    $familyId = v29_make_family($owner, 'e23b');
    $archiveId = v29_make_archive($owner, $familyId, '待删除档案', 'family');
    ArchiveService::requestDelete($owner, $archiveId);
    $pending = ArchiveService::getVisible($owner, $archiveId);
    check($pending !== null && (string) $pending['status'] === 'delete_requested', '申请删除后状态应为 delete_requested');

    check(ArchiveService::restore($owner, $archiveId) === true, '待删除档案应可恢复');
    $back = ArchiveService::getVisible($owner, $archiveId);
    check($back !== null && (string) $back['status'] === 'active', '撤回删除申请后应回到 active');
});

test('v2.9 E2-1 批量操作逐条计数并跳过无权档案', function (): void {
    $owner = make_family_user('v29-e21-owner');
    $familyId = v29_make_family($owner, 'e21');
    $a1 = v29_make_archive($owner, $familyId, '批量档案一', 'family');
    $a2 = v29_make_archive($owner, $familyId, '批量档案二', 'family');

    // 另一个家族的档案：当前用户无访问权，应被跳过。
    $other = make_family_user('v29-e21-other');
    $otherFamily = v29_make_family($other, 'e21-other');
    $foreign = v29_make_archive($other, $otherFamily, '他人家族档案', 'family');

    $res = ArchiveService::bulk($owner, $familyId, [
        'action' => 'archive',
        'ids' => [$a1, $a2, $foreign],
    ]);
    check($res['done'] === 2, '应成功归档 2 条，实际 ' . $res['done']);
    check($res['skipped'] === 1, '应跳过 1 条越权档案，实际 ' . $res['skipped']);
    check(isset($res['reasons'][$foreign]), '越权档案应记录跳过原因');

    check((string) ArchiveService::getVisible($owner, $a1)['status'] === 'archived', '档案一应已归档');
    // 他人档案状态不受影响。
    check((string) Db::value('SELECT status FROM archives WHERE id = ?', [$foreign]) === 'active', '越权档案状态不得被修改');

    // 批量打标签。
    $tagRes = ArchiveService::bulk($owner, $familyId, ['action' => 'tag', 'ids' => [$a1, $a2], 'tag' => '批量标签']);
    check($tagRes['done'] === 2, '批量打标签应成功 2 条');
    $tagCount = (int) Db::value(
        'SELECT COUNT(*) FROM archive_tag_links l JOIN archive_tags t ON t.id = l.tag_id WHERE t.name = ? AND l.archive_id = ?',
        ['批量标签', $a1]
    );
    check($tagCount === 1, '标签应关联到档案一');
});

test('v2.9 E2-4 列表按类型/状态筛选并分页', function (): void {
    $owner = make_family_user('v29-e24-owner');
    $familyId = v29_make_family($owner, 'e24');
    // 3 条文档 + 1 张照片。
    v29_make_archive($owner, $familyId, '文档A', 'family');
    v29_make_archive($owner, $familyId, '文档B', 'family');
    v29_make_archive($owner, $familyId, '文档C', 'family');
    ArchiveService::create($owner, $familyId, ['title' => '照片X', 'privacy' => 'family', 'archive_type' => 'photo']);

    $photo = ArchiveService::listArchives($owner, $familyId, ['archive_type' => 'photo']);
    check($photo['total'] === 1, '照片筛选应只返回 1 条，实际 ' . $photo['total']);
    check((string) $photo['rows'][0]['title'] === '照片X', '照片筛选结果应为照片X');

    $docs = ArchiveService::listArchives($owner, $familyId, ['archive_type' => 'document', 'per_page' => 2, 'page' => 1]);
    check($docs['total'] === 3, '文档应有 3 条，实际 ' . $docs['total']);
    check(count($docs['rows']) === 2, '分页每页 2 条，第一页应返回 2 条');
    check($docs['pages'] === 2, '文档应分 2 页，实际 ' . $docs['pages']);
    $docsPage2 = ArchiveService::listArchives($owner, $familyId, ['archive_type' => 'document', 'per_page' => 2, 'page' => 2]);
    check(count($docsPage2['rows']) === 1, '第二页应返回剩余 1 条');
});

test('v2.9 E2-4 隐私筛选不得越权放宽可见范围', function (): void {
    $owner = make_family_user('v29-e24b-owner');
    $familyId = v29_make_family($owner, 'e24b', 'public');
    v29_make_archive($owner, $familyId, '私密档案', 'private');
    v29_make_archive($owner, $familyId, '公开档案', 'public');

    // 访客只能看到 public；即便请求 privacy=private 也不能看到私密档案。
    $guest = ArchiveService::listArchives(null, $familyId, ['privacy' => 'private']);
    check($guest['total'] === 0, '访客请求私密筛选应返回 0 条，实际 ' . $guest['total']);
    $guestAll = ArchiveService::listArchives(null, $familyId, []);
    check($guestAll['total'] === 1, '访客公开可见应只有 1 条，实际 ' . $guestAll['total']);

    // 属主可见全部。
    $ownerView = ArchiveService::listArchives($owner, $familyId, []);
    check($ownerView['total'] === 2, '属主应看到 2 条档案');
});
