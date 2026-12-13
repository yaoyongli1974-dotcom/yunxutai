<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\User;
use App\Services\ExhibitionService;
use App\Services\FamilyService;

/**
 * v2.9.0 Batch 5 · E5 展馆与后台运营管理域。
 *
 * 覆盖：
 * - E5-1 展品说明/排序保存 + 删除展品不影响原档案；
 * - E5-2 展览基本信息编辑；
 * - E5-3 后台家族/档案/展馆/配额管理 + 处置 + 非 admin 403；
 * - E5-4 祭奠记录后台审核。
 */

/** 创建一个 admin 用户并返回其行。 */
function v29_make_admin(string $label): array
{
    $user = make_family_user($label);
    Db::query("UPDATE users SET role = 'admin' WHERE id = ?", [(int) $user['id']]);
    return User::find((int) $user['id']);
}

test('v2.9 E5-2 展览信息编辑保存', function (): void {
    $owner = make_family_user('v29-e52-owner');
    $familyId = v29_make_family($owner, 'e52');
    $exhibitionId = ExhibitionService::create($owner, $familyId, [
        'title' => '原始展览标题',
        'description' => '旧简介',
        'privacy' => 'private',
    ]);

    ExhibitionService::update($owner, $exhibitionId, [
        'title' => '修订后的展览标题',
        'description' => '新简介内容',
        'privacy' => 'family',
    ]);

    $fresh = ExhibitionService::find($exhibitionId);
    check($fresh !== null, '展览应存在');
    check(($fresh['title'] ?? '') === '修订后的展览标题', '标题应更新，实际：' . ($fresh['title'] ?? ''));
    check(($fresh['description'] ?? '') === '新简介内容', '简介应更新');
    check(($fresh['privacy'] ?? '') === 'family', '隐私应更新为 family');
});

test('v2.9 E5 展品排序与说明保存', function (): void {
    $owner = make_family_user('v29-e51-owner');
    $familyId = v29_make_family($owner, 'e51');
    $archiveId = v29_make_archive($owner, $familyId, '展品档案一');
    $exhibitionId = ExhibitionService::create($owner, $familyId, ['title' => '排序测试展', 'privacy' => 'private']);
    $itemId = ExhibitionService::addItem($owner, $exhibitionId, 'archive', $archiveId, ['section' => 'default']);

    ExhibitionService::updateItem($owner, $itemId, ['caption' => '这是一段展品说明', 'sort_order' => 42, 'section' => '序厅']);

    $items = ExhibitionService::items($exhibitionId);
    $found = null;
    foreach ($items as $item) {
        if ((int) $item['id'] === $itemId) {
            $found = $item;
        }
    }
    check($found !== null, '展品应仍在展馆中');
    check((string) $found['caption'] === '这是一段展品说明', '说明应保存，实际：' . (string) ($found['caption'] ?? ''));
    check((int) $found['sort_order'] === 42, '排序应保存，实际：' . (int) ($found['sort_order'] ?? -1));
    check((string) $found['section'] === '序厅', '栏目应保存');
});

test('v2.9 E5 删除展品后展览不含该展品', function (): void {
    $owner = make_family_user('v29-e51-del-owner');
    $familyId = v29_make_family($owner, 'e51del');
    $archiveId = v29_make_archive($owner, $familyId, '待移除档案');
    $exhibitionId = ExhibitionService::create($owner, $familyId, ['title' => '删除测试展', 'privacy' => 'private']);
    $itemId = ExhibitionService::addItem($owner, $exhibitionId, 'archive', $archiveId, []);

    ExhibitionService::removeItem($owner, $itemId);

    $stillThere = false;
    foreach (ExhibitionService::items($exhibitionId) as $item) {
        if ((int) $item['id'] === $itemId) {
            $stillThere = true;
        }
    }
    check($stillThere === false, '删除后的展品不应出现在展馆内容中');

    // 原始档案不受影响
    $archive = Db::fetch('SELECT status FROM archives WHERE id = ?', [$archiveId]);
    check($archive !== null && (string) $archive['status'] === 'active', '原档案应保持 active');
});

test('v2.9 E5 后台可检索家族', function (): void {
    $admin = v29_make_admin('v29-e53-admin');
    $owner = make_family_user('v29-e53-owner');
    $familyId = v29_make_family($owner, 'e53fam');
    $family = FamilyService::find($familyId);

    reset_session();
    login($admin['email'], 'FamilyTest@123');
    $res = http('GET', '/admin/families?q=e53fam');
    check($res['status'] === 200, '后台家族列表应可访问，实际：' . $res['status']);
    check_contains($res['body'], (string) $family['name'], '应检索到目标家族');
    // 暂停家族
    $token = csrf_token('/admin/families/' . $familyId);
    $suspend = http('POST', '/admin/families/' . $familyId . '/suspend', ['_token' => $token, 'reason' => '测试暂停家族空间'], [], false);
    check($suspend['status'] === 302, '暂停应重定向，实际：' . $suspend['status']);
    check((string) Db::value('SELECT status FROM families WHERE id = ?', [$familyId]) === 'suspended', '家族状态应为 suspended');
    logout();
});

test('v2.9 E5 后台可处置档案删除申请', function (): void {
    $admin = v29_make_admin('v29-e53-admin2');
    $owner = make_family_user('v29-e53-arcowner');
    $familyId = v29_make_family($owner, 'e53arc');
    $archiveId = v29_make_archive($owner, $familyId, '待删档案');
    Db::query("UPDATE archives SET status = 'delete_requested' WHERE id = ?", [$archiveId]);

    reset_session();
    login($admin['email'], 'FamilyTest@123');
    $token = csrf_token('/admin/archives/' . $archiveId);
    $res = http('POST', '/admin/archives/' . $archiveId . '/delete-decision', ['_token' => $token, 'approve' => '0'], [], false);
    check($res['status'] === 302, '处置应重定向，实际：' . $res['status']);
    check((string) Db::value('SELECT status FROM archives WHERE id = ?', [$archiveId]) === 'active', '驳回后档案应恢复 active');
    logout();
});

test('v2.9 E5 非 admin 403', function (): void {
    $user = make_family_user('v29-e53-plain');
    reset_session();
    login($user['email'], 'FamilyTest@123');
    foreach (['/admin/families', '/admin/archives', '/admin/exhibitions', '/admin/quotas'] as $path) {
        $res = http('GET', $path);
        check($res['status'] === 403, '非 admin 访问 ' . $path . ' 应为 403，实际：' . $res['status']);
    }
    logout();
});

test('v2.9 E5 祭奠记录可审核', function (): void {
    $admin = v29_make_admin('v29-e54-admin');
    $memorialId = 1; // demo memorial 存在
    $tributeId = (int) Db::insert('tributes', [
        'memorial_id' => $memorialId,
        'user_id' => null,
        'type' => 'flower',
        'note' => '待审祭奠记录',
        'is_anonymous' => 0,
        'status' => 'pending',
    ]);

    reset_session();
    login($admin['email'], 'FamilyTest@123');
    $token = csrf_token('/admin/moderation');
    $res = http('POST', '/admin/moderation/tributes/' . $tributeId, ['_token' => $token, 'status' => 'hidden'], [], false);
    check($res['status'] === 302, '审核祭奠记录应重定向，实际：' . $res['status']);
    check((string) Db::value('SELECT status FROM tributes WHERE id = ?', [$tributeId]) === 'hidden', '祭奠记录应变为 hidden');
    logout();
});
