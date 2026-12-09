<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Policy;
use App\Models\Memorial;
use App\Models\User;
use App\Services\ArchiveService;
use App\Services\FamilyService;
use App\Services\MemoryCollectionService;

test('v2.5 A1 征集审核为留言时写入正确的审核字段', function (): void {
    $owner = User::findByEmail('demo@example.com');
    check($owner !== null, '演示馆主不存在');
    $memorial = Memorial::find(1);
    check($memorial !== null, '演示纪念馆不存在');

    $link = MemoryCollectionService::createLink($memorial, (int) $owner['id'], [
        'title' => 'v2.5 留言入库征集',
        'allow_voice' => 0,
        'allow_photo' => 0,
    ]);
    $submissionId = MemoryCollectionService::submitByToken($link['token'], [
        'contributor_name' => '征集亲友',
        'relation' => '邻居',
        'content' => '这是一段用于验证征集审核为留言的回忆。',
    ], null, '127.0.0.1');

    login('demo@example.com', 'Demo@123456');
    $token = csrf_token('/manage/memorials/1/submissions');
    $response = http('POST', '/manage/memorials/1/submissions/' . $submissionId . '/review', [
        '_token' => $token,
        'decision' => 'approve',
        'publish_as' => 'message',
        'review_note' => '内容真实，收录为公开留言。',
    ], [], false);
    check($response['status'] === 302, '审核通过应重定向，实际 ' . $response['status']);

    $message = Db::fetch(
        "SELECT * FROM messages WHERE memorial_id = 1 AND content LIKE ? ORDER BY id DESC LIMIT 1",
        ['%用于验证征集审核为留言%']
    );
    check($message !== null, '审核通过后未生成留言');
    check((int) $message['audited_by'] === (int) $owner['id'], '留言审核人未写入 audited_by');
    check($message['audited_at'] !== null && $message['audited_at'] !== '', '留言审核时间未写入 audited_at');
    check((string) $message['visibility'] === 'public', '征集留言应为公开可见');
    check((string) $message['status'] === 'visible', '征集留言应为 visible');
    check_contains((string) $message['author_name'], '征集亲友');
});

test('v2.5 A2 删除申请后家族成员仍可查看并完成审批', function (): void {
    $owner = make_family_user('v250-del-owner');
    $member = make_family_user('v250-del-member');
    $outsider = make_family_user('v250-del-outsider');
    $familyId = FamilyService::create($owner, '删除闭环家族', 'v250-del-' . bin2hex(random_bytes(3)), ['privacy' => 'private']);
    Db::insert('family_members', [
        'family_id' => $familyId,
        'user_id' => (int) $member['id'],
        'role' => 'archive_editor',
        'status' => 'active',
        'joined_at' => date('Y-m-d H:i:s'),
        'invited_by' => (int) $owner['id'],
    ]);
    Policy::clearCache();

    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '待删除档案',
        'description' => '删除闭环测试档案',
        'privacy' => 'private',
    ]);

    login((string) $member['email'], 'FamilyTest@123');
    $token = csrf_token('/archives/' . $archiveId);
    $requested = http('POST', '/archives/' . $archiveId . '/delete-request', ['_token' => $token], [], false);
    check($requested['status'] === 302, '提交删除申请应重定向，实际 ' . $requested['status']);
    check((string) Db::value('SELECT status FROM archives WHERE id = ?', [$archiveId]) === 'delete_requested', '删除申请未落库');

    $memberView = http('GET', '/archives/' . $archiveId);
    check($memberView['status'] === 200, '家族成员提交删除申请后仍应看到详情，实际 ' . $memberView['status']);
    check_contains($memberView['body'], '待审核的删除申请');
    $memberList = http('GET', '/families/' . $familyId . '/archives');
    check_contains($memberList['body'], '待删除档案', '删除申请后档案应仍在家族档案列表中');

    reset_session();
    login((string) $outsider['email'], 'FamilyTest@123');
    check(http('GET', '/archives/' . $archiveId)['status'] === 404, '非成员不应看到待删除档案');

    login((string) $owner['email'], 'FamilyTest@123');
    $approverView = http('GET', '/archives/' . $archiveId);
    check($approverView['status'] === 200, '管理员应能进入删除审核页');
    check_contains($approverView['body'], '确认删除（软删除）');

    // 先驳回，恢复 active。
    $token = csrf_token('/archives/' . $archiveId);
    $rejected = http('POST', '/archives/' . $archiveId . '/delete-decision', [
        '_token' => $token,
        'family_id' => $familyId,
        'approve' => '0',
    ], [], false);
    check($rejected['status'] === 302, '驳回删除申请应重定向');
    check((string) Db::value('SELECT status FROM archives WHERE id = ?', [$archiveId]) === 'active', '驳回后档案应恢复 active');
    check(http('GET', '/archives/' . $archiveId)['status'] === 200, '驳回后档案详情应可访问');

    // 再次申请并由馆主批准软删除。
    login((string) $member['email'], 'FamilyTest@123');
    $token = csrf_token('/archives/' . $archiveId);
    http('POST', '/archives/' . $archiveId . '/delete-request', ['_token' => $token], [], false);
    check((string) Db::value('SELECT status FROM archives WHERE id = ?', [$archiveId]) === 'delete_requested', '第二次删除申请未落库');

    login((string) $owner['email'], 'FamilyTest@123');
    $token = csrf_token('/archives/' . $archiveId);
    $approved = http('POST', '/archives/' . $archiveId . '/delete-decision', [
        '_token' => $token,
        'family_id' => $familyId,
        'approve' => '1',
    ], [], false);
    check($approved['status'] === 302, '批准删除申请应重定向');
    $row = Db::fetch('SELECT status, deleted_at FROM archives WHERE id = ?', [$archiveId]);
    check((string) $row['status'] === 'deleted', '批准后档案应为 deleted');
    check($row['deleted_at'] !== null && $row['deleted_at'] !== '', '批准后应写入 deleted_at');
    check(http('GET', '/archives/' . $archiveId)['status'] === 404, '软删除后详情应 404');
});

test('v2.5 A3 档案编辑只更新提交字段且表单包含完整字段', function (): void {
    $owner = make_family_user('v250-edit-owner');
    $familyId = FamilyService::create($owner, '编辑字段家族', 'v250-edit-' . bin2hex(random_bytes(3)), ['privacy' => 'private']);
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '原始档案',
        'description' => '原始说明',
        'archive_type' => 'photo',
        'event_date' => '1950-01-02',
        'location' => '苏州',
        'source_type' => 'oral_history',
        'source_description' => '祖母口述',
        'privacy' => 'private',
    ]);

    login((string) $owner['email'], 'FamilyTest@123');
    $show = http('GET', '/archives/' . $archiveId);
    check($show['status'] === 200, '档案详情不可访问');
    foreach (['archive_type', 'event_date', 'location', 'source_type', 'source_description'] as $field) {
        check_contains($show['body'], 'name="' . $field . '"', '编辑表单缺少字段：' . $field);
    }

    // 模拟旧表单/部分客户端只提交标题：未提交字段必须保留。
    $token = csrf_token('/archives/' . $archiveId);
    $partial = http('POST', '/archives/' . $archiveId . '/edit', [
        '_token' => $token,
        'title' => '只改标题',
        'change_note' => '仅修改标题',
    ], [], false);
    check($partial['status'] === 302, '部分更新应重定向');
    $row = Db::fetch('SELECT * FROM archives WHERE id = ?', [$archiveId]);
    check((string) $row['title'] === '只改标题', '标题未更新');
    check((string) $row['description'] === '原始说明', '未提交的说明被清空');
    check((string) $row['archive_type'] === 'photo', '未提交的档案类型被覆盖');
    check((string) $row['event_date'] === '1950-01-02', '未提交的事件日期被清空');
    check((string) $row['location'] === '苏州', '未提交的地点被清空');
    check((string) $row['source_type'] === 'oral_history', '未提交的来源类型被覆盖');
    check((string) $row['source_description'] === '祖母口述', '未提交的来源说明被清空');
    check((string) $row['privacy'] === 'private', '未提交的隐私设置被覆盖');

    // 完整表单更新后所有字段应按提交值生效。
    $token = csrf_token('/archives/' . $archiveId);
    $full = http('POST', '/archives/' . $archiveId . '/edit', [
        '_token' => $token,
        'title' => '完整更新',
        'description' => '新说明',
        'archive_type' => 'letter',
        'event_date' => '1951-02-03',
        'location' => '杭州',
        'source_type' => 'imported',
        'source_description' => '旧信整理',
        'privacy' => 'family',
        'change_note' => '补全字段',
    ], [], false);
    check($full['status'] === 302, '完整更新应重定向');
    $row = Db::fetch('SELECT * FROM archives WHERE id = ?', [$archiveId]);
    check((string) $row['title'] === '完整更新', '完整更新标题失败');
    check((string) $row['description'] === '新说明', '完整更新说明失败');
    check((string) $row['archive_type'] === 'letter', '完整更新类型失败');
    check((string) $row['event_date'] === '1951-02-03', '完整更新日期失败');
    check((string) $row['location'] === '杭州', '完整更新地点失败');
    check((string) $row['source_type'] === 'imported', '完整更新来源类型失败');
    check((string) $row['source_description'] === '旧信整理', '完整更新来源说明失败');
    check((string) $row['privacy'] === 'family', '完整更新隐私设置失败');
    check(db_count('archive_versions', 'archive_id = ?', [$archiveId]) === 2, '两次编辑应各保留一个历史版本');
});
