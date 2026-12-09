<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;
use App\Services\AiWorkflowService;
use App\Services\ArchiveService;
use App\Services\DualApprovalService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\GenealogyService;

/**
 * v2.5.0 闭环修复 Batch 4b（A20–A26）回归测试。
 * 覆盖：失败工作流人工重试、无邮箱链接邀请、照片标注延迟初始化、
 * 人物合并关联迁移、双人共审写路径、负责人提升单 owner、小程序静态契约。
 */

test('v2.5 A20 失败工作流可人工重新排队并重置步骤', function (): void {
    $owner = make_family_user('v250-retry-owner');
    $familyId = FamilyService::create($owner, '重试测试家族', 'v250-retry-' . bin2hex(random_bytes(3)));
    $workflowId = AiWorkflowService::create($owner, $familyId, 'extract_facts', [
        'text' => '祖父于1950年迁居上海，母亲是一名教师。',
    ]);

    Db::update('ai_workflows', [
        'status' => 'failed',
        'retry_count' => 3,
        'failure_class' => 'timeout',
        'error_message' => '模拟自动重试耗尽',
    ], 'id = ?', [$workflowId]);
    $failedStepId = (int) Db::value(
        'SELECT id FROM ai_workflow_steps WHERE workflow_id = ? ORDER BY step_no DESC LIMIT 1',
        [$workflowId]
    );
    Db::update('ai_workflow_steps', [
        'status' => 'failed',
        'error_message' => '模拟步骤失败',
    ], 'id = ?', [$failedStepId]);

    login((string) $owner['email'], 'FamilyTest@123');
    $detail = http('GET', '/families/' . $familyId . '/ai/workflows/' . $workflowId);
    check($detail['status'] === 200, '失败任务详情应可访问，实际 ' . $detail['status']);
    check_contains($detail['body'], '重新执行', '自动重试耗尽后应显示“重新执行”按钮');

    $csrf = csrf_token('/families/' . $familyId . '/ai/workflows/' . $workflowId);
    $response = http('POST', '/families/' . $familyId . '/ai/workflows/' . $workflowId . '/retry', [
        '_token' => $csrf,
    ], [], false);
    check($response['status'] === 302, '人工重试应重定向，实际 ' . $response['status']);

    $workflow = Db::fetch('SELECT * FROM ai_workflows WHERE id = ?', [$workflowId]);
    check((string) $workflow['status'] === 'queued', '人工重试后工作流应回到 queued');
    check((int) $workflow['retry_count'] === 0, '人工重试应重置自动重试计数');
    check($workflow['finished_at'] === null, '人工重试应清除完成时间');
    $step = Db::fetch('SELECT status FROM ai_workflow_steps WHERE id = ?', [$failedStepId]);
    check((string) $step['status'] === 'queued', '失败步骤应退回 queued 以便 process() 继续执行');

    $again = false;
    try {
        AiWorkflowService::retry($owner, $workflowId);
    } catch (HttpException $e) {
        $again = $e->getStatusCode() === 409;
    }
    check($again, '非 failed 状态重复重试应返回 409');
});

test('v2.5 A21 无邮箱链接邀请允许任意登录用户接受', function (): void {
    $owner = make_family_user('v250-link-owner');
    $invitee = make_family_user('v250-link-invitee');
    $familyId = FamilyService::create($owner, '链接邀请家族', 'v250-link-' . bin2hex(random_bytes(3)));

    $invite = FamilyService::invite($owner, $familyId, '', 'member');
    check($invite['token'] !== '', '应返回邀请令牌');
    $row = Db::fetch('SELECT email, status FROM family_invitations WHERE family_id = ? ORDER BY id DESC LIMIT 1', [$familyId]);
    check($row !== null && $row['email'] === null, '无邮箱邀请应把 email 写为 NULL');

    login((string) $invitee['email'], 'FamilyTest@123');
    $page = http('GET', '/invitations/' . $invite['token']);
    check($page['status'] === 200, '公开邀请页应可访问，实际 ' . $page['status']);
    check_contains($page['body'], '公开链接邀请', '页面应标识这是公开链接邀请');
    check_not_contains($page['body'], '当前登录邮箱与受邀邮箱不一致', '无邮箱邀请不应阻止其他登录用户');

    $csrf = csrf_token('/invitations/' . $invite['token']);
    $accepted = http('POST', '/invitations/' . $invite['token'], ['_token' => $csrf], [], false);
    check($accepted['status'] === 302, '接受公开邀请应重定向，实际 ' . $accepted['status']);
    check((string) Db::value(
        'SELECT role FROM family_members WHERE family_id = ? AND user_id = ? AND status = ?',
        [$familyId, (int) $invitee['id'], 'active']
    ) === 'member', '接受公开邀请后应加入家族');

    $replay = false;
    try {
        FamilyService::acceptInvitation($invitee, $invite['token']);
    } catch (HttpException $e) {
        $replay = $e->getStatusCode() === 404;
    }
    check($replay, '已使用的邀请令牌不可重放');
});

test('v2.5 A22 照片标注脚本支持图片延迟加载', function (): void {
    $js = (string) file_get_contents(BASE_PATH . '/public/assets/js/photo-tags.js');
    check_not_contains($js, 'if (!form || !img.complete || !img.naturalWidth) return;', '不应在图片未加载时直接放弃初始化');
    check_contains($js, "addEventListener('load', init", '应在 load 事件后初始化标注');
    check_contains($js, 'initialized', '初始化应具备幂等保护');
    check_contains($js, '图片加载失败，暂时无法标注', '加载失败应给出可理解提示');
    check_contains($js, "form.querySelector('[name=x]')", '标注坐标仍应写回表单字段');
});

test('v2.5 A23 人物合并迁移档案、照片、事件、事实与口述关联', function (): void {
    $owner = make_family_user('v250-merge-owner');
    $familyId = FamilyService::create($owner, '人物合并家族', 'v250-merge-' . bin2hex(random_bytes(3)));
    $primaryId = FamilyPersonService::create($owner, $familyId, ['name' => '主人物', 'is_deceased' => 1]);
    $duplicateId = FamilyPersonService::create($owner, $familyId, ['name' => '重复人物', 'is_deceased' => 1]);

    $archiveId = ArchiveService::create($owner, $familyId, ['title' => '合并关联档案', 'privacy' => 'private']);
    $storageKey = 'v250-merge/' . bin2hex(random_bytes(8)) . '.jpg';
    $storedPath = BASE_PATH . '/storage/uploads/' . $storageKey;
    if (!is_dir(dirname($storedPath))) {
        mkdir(dirname($storedPath), 0775, true);
    }
    $storedBytes = str_repeat('A', 128);
    file_put_contents($storedPath, $storedBytes);
    $fileId = Db::insert('archive_files', [
        'archive_id' => $archiveId,
        'storage_key' => $storageKey,
        'original_filename' => 'merge.jpg',
        'mime_type' => 'image/jpeg',
        'file_size' => strlen($storedBytes),
        'sha256' => hash('sha256', $storedBytes),
    ]);
    Db::insert('archive_person_links', [
        'archive_id' => $archiveId,
        'person_id' => $duplicateId,
        'relation_type' => 'subject',
        'created_by' => (int) $owner['id'],
    ]);
    Db::insert('archive_photo_tags', [
        'family_id' => $familyId,
        'archive_id' => $archiveId,
        'archive_file_id' => $fileId,
        'person_id' => $duplicateId,
        'x' => 10,
        'y' => 10,
        'width' => 20,
        'height' => 20,
        'tagged_by' => (int) $owner['id'],
    ]);
    $eventId = Db::insert('family_events', [
        'family_id' => $familyId,
        'title' => '合并关联事件',
        'event_date' => '2020-01-01',
        'created_by' => (int) $owner['id'],
    ]);
    Db::insert('family_event_persons', [
        'event_id' => $eventId,
        'person_id' => $duplicateId,
        'created_by' => (int) $owner['id'],
    ]);
    Db::insert('memory_facts', [
        'family_id' => $familyId,
        'person_id' => $duplicateId,
        'fact_type' => 'birth',
        'fact_content' => '合并关联事实',
        'source_type' => 'user_input',
        'submitted_by' => (int) $owner['id'],
    ]);
    Db::insert('oral_history_sessions', [
        'family_id' => $familyId,
        'title' => '合并关联口述',
        'interviewee_person_id' => $duplicateId,
        'created_by' => (int) $owner['id'],
    ]);

    GenealogyService::mergePersons($owner, $familyId, $primaryId, $duplicateId);

    check((int) Db::value('SELECT person_id FROM archive_person_links WHERE archive_id = ?', [$archiveId]) === $primaryId, '档案人物关联未迁移');
    check((int) Db::value('SELECT person_id FROM archive_photo_tags WHERE archive_file_id = ?', [$fileId]) === $primaryId, '照片标注未迁移');
    check((int) Db::value('SELECT person_id FROM family_event_persons WHERE event_id = ?', [$eventId]) === $primaryId, '事件人物关联未迁移');
    check((int) Db::value('SELECT person_id FROM memory_facts WHERE family_id = ?', [$familyId]) === $primaryId, '记忆事实人物未迁移');
    check((int) Db::value('SELECT interviewee_person_id FROM oral_history_sessions WHERE family_id = ?', [$familyId]) === $primaryId, '口述采访人物未迁移');
    check(Db::value('SELECT deleted_at FROM family_persons WHERE id = ?', [$duplicateId]) !== null, '重复人物应软删除');

    Db::query('DELETE FROM archive_photo_tags WHERE archive_file_id = ?', [$fileId]);
    Db::query('DELETE FROM archive_files WHERE id = ?', [$fileId]);
    @unlink($storedPath);
});

test('v2.5 A24 开启双人共审后敏感写路径转为提案', function (): void {
    $owner = make_family_user('v250-approval-owner');
    $reviewer = make_family_user('v250-approval-reviewer');
    $target = make_family_user('v250-approval-target');
    $familyId = FamilyService::create($owner, '共审拦截家族', 'v250-approval-' . bin2hex(random_bytes(3)), ['privacy' => 'private']);
    Db::insert('family_members', [
        'family_id' => $familyId,
        'user_id' => (int) $reviewer['id'],
        'role' => 'admin',
        'status' => 'active',
        'joined_at' => date('Y-m-d H:i:s'),
        'invited_by' => (int) $owner['id'],
    ]);
    Db::insert('family_members', [
        'family_id' => $familyId,
        'user_id' => (int) $target['id'],
        'role' => 'member',
        'status' => 'active',
        'joined_at' => date('Y-m-d H:i:s'),
        'invited_by' => (int) $owner['id'],
    ]);
    DualApprovalService::setEnabled($owner, $familyId, true);
    Policy::clearCache();

    $privacyProposal = FamilyService::update($owner, $familyId, ['name' => '共审拦截家族（改名）', 'privacy' => 'public']);
    check($privacyProposal !== null, '可见范围变更应生成共审提案');
    check((string) Db::value('SELECT privacy FROM families WHERE id = ?', [$familyId]) === 'private', '审批前隐私不得直接变更');
    check((string) Db::value('SELECT name FROM families WHERE id = ?', [$familyId]) === '共审拦截家族（改名）', '非敏感字段应正常保存');

    $archiveId = ArchiveService::create($owner, $familyId, ['title' => '共审归档档案', 'privacy' => 'private']);
    $archiveProposal = ArchiveService::update($owner, $archiveId, ['title' => '共审归档档案（改名）', 'status' => 'archived']);
    check($archiveProposal !== null, '归档应生成共审提案');
    $archive = Db::fetch('SELECT title, status FROM archives WHERE id = ?', [$archiveId]);
    check((string) $archive['status'] === 'active', '审批前档案不得直接归档');
    check((string) $archive['title'] === '共审归档档案（改名）', '档案其他字段应正常保存');

    $roleProposal = FamilyService::updateRole($owner, $familyId, (int) $target['id'], 'owner');
    check($roleProposal !== null, '负责人提升应生成共审提案');
    check((string) Db::value('SELECT role FROM family_members WHERE family_id = ? AND user_id = ?', [$familyId, (int) $target['id']]) === 'member', '审批前目标成员不得直接成为 owner');

    DualApprovalService::review($reviewer, $familyId, $privacyProposal, true, '同意公开');
    check((string) Db::value('SELECT privacy FROM families WHERE id = ?', [$familyId]) === 'public', '审批通过后隐私应生效');

    DualApprovalService::review($reviewer, $familyId, $archiveProposal, true, '同意归档');
    check((string) Db::value('SELECT status FROM archives WHERE id = ?', [$archiveId]) === 'archived', '审批通过后档案应归档');

    $noDualOwner = make_family_user('v250-approval-nodual');
    $noDualTarget = make_family_user('v250-approval-nodual-target');
    $noDualFamily = FamilyService::create($noDualOwner, '未开启共审家族', 'v250-nodual-' . bin2hex(random_bytes(3)));
    Db::insert('family_members', [
        'family_id' => $noDualFamily,
        'user_id' => (int) $noDualTarget['id'],
        'role' => 'member',
        'status' => 'active',
        'joined_at' => date('Y-m-d H:i:s'),
        'invited_by' => (int) $noDualOwner['id'],
    ]);
    $blocked = false;
    try {
        FamilyService::updateRole($noDualOwner, $noDualFamily, (int) $noDualTarget['id'], 'owner');
    } catch (HttpException $e) {
        $blocked = $e->getStatusCode() === 422;
    }
    check($blocked, '未开启共审时直接提升负责人应被拒绝，改走共审流程');
});

test('v2.5 A25 负责人提升后全家族仅保留一个 owner', function (): void {
    $owner = make_family_user('v250-owner-old');
    $reviewer = make_family_user('v250-owner-reviewer');
    $target = make_family_user('v250-owner-new');
    $familyId = FamilyService::create($owner, '负责人移交家族', 'v250-owner-' . bin2hex(random_bytes(3)));
    foreach ([[$reviewer, 'admin'], [$target, 'member']] as [$member, $role]) {
        Db::insert('family_members', [
            'family_id' => $familyId,
            'user_id' => (int) $member['id'],
            'role' => $role,
            'status' => 'active',
            'joined_at' => date('Y-m-d H:i:s'),
            'invited_by' => (int) $owner['id'],
        ]);
    }
    DualApprovalService::setEnabled($owner, $familyId, true);
    Policy::clearCache();

    $proposalId = FamilyService::updateRole($owner, $familyId, (int) $target['id'], 'owner');
    check($proposalId !== null, '负责人提升应生成提案');
    DualApprovalService::review($reviewer, $familyId, $proposalId, true, '同意接任');

    check((int) Db::value('SELECT owner_user_id FROM families WHERE id = ?', [$familyId]) === (int) $target['id'], 'families.owner_user_id 应更新为新负责人');
    check((string) Db::value('SELECT role FROM family_members WHERE family_id = ? AND user_id = ?', [$familyId, (int) $target['id']]) === 'owner', '目标成员应升为 owner');
    check((string) Db::value('SELECT role FROM family_members WHERE family_id = ? AND user_id = ?', [$familyId, (int) $owner['id']]) === 'admin', '原负责人应降为 admin');
    check((int) Db::value("SELECT COUNT(*) FROM family_members WHERE family_id = ? AND role = 'owner' AND status = 'active'", [$familyId]) === 1, '家族只能有一个 active owner');
    check(Policy::familyRole($familyId, (int) $target['id']) === 'owner', 'Policy 应立即识别新负责人');
});

test('v2.5 A26 小程序成员接口、上传地址与模板语法修复', function (): void {
    $api = (string) file_get_contents(BASE_PATH . '/miniprogram/utils/api.js');
    check_contains($api, 'function listMemorialMembers(memorialId)', '纪念馆成员接口应使用独立名称');
    check_contains($api, 'function listFamilyMembers(id)', '家族成员接口应使用独立名称');
    check_contains($api, 'listMemorialMembers: listMemorialMembers', '导出应暴露 listMemorialMembers');
    check_not_contains($api, 'function listMembers(', '不应再保留同名 listMembers 覆盖');

    $manage = (string) file_get_contents(BASE_PATH . '/miniprogram/pages/manage/members.js');
    check_contains($manage, 'api.listMemorialMembers', '纪念馆成员页应调用新接口名');

    $record = (string) file_get_contents(BASE_PATH . '/miniprogram/pages/voice-note/record.js');
    check_contains($record, 'config.BASE_URL', '语音上传应使用实际存在的 config.BASE_URL');
    check_contains($record, 'config.API_PREFIX', '语音上传应拼接实际 API 前缀');

    foreach ([
        '/miniprogram/pages/families/detail.wxml',
        '/miniprogram/pages/persons/list.wxml',
    ] as $file) {
        $wxml = (string) file_get_contents(BASE_PATH . $file);
        check(!preg_match("/\\|\\s*'\\?'\\s*\\}(?!\\})/", $wxml), $file . ' 仍存在缺少右花括号的绑定');
    }

    $controller = (string) file_get_contents(BASE_PATH . '/app/Api/Controllers/FamilyV2Controller.php');
    check_contains($controller, "'is_deceased'", '人物 API 应接受 is_deceased 字段');
});
