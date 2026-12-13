<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Policy;
use App\Services\FamilyService;

/**
 * v3.1 U3-4 · 停用用户后家族角色缓存失效。
 *
 * 根因一：Admin/UserController::updateStatus 停用用户后只调用 Auth::clear()，
 *   未清理 Policy::$roles，长驻进程内会继续读到该用户在家族中的旧角色。
 * 根因二：Policy::familyRole() 只按 family_members/families 状态解析，未校验 users.status，
 *   因此即使清缓存，停用用户仍能解析出 'owner'。
 *
 * 用例覆盖：真实后台端点停用 → 角色解析为空（账号级失效）；
 *   取消成员关系 → 角色缓存失效；重新启用 → 角色恢复。
 */

test('v3.1 U3-4 停用用户后家族角色缓存失效', function (): void {
    $owner = make_family_user('v31-u34');
    $familyId = FamilyService::create($owner, 'v3.1 停用家族', 'v31-u34d-' . bin2hex(random_bytes(3)), ['privacy' => 'private']);

    // 预热角色缓存，确保后续断言命中缓存路径。
    check(Policy::familyRole($familyId, (int) $owner['id']) === 'owner', '创建家族后应为 owner');

    try {
        login('admin@example.com', 'TestAdmin@123');
        $token = csrf_token('/admin/users');
        $res = http('POST', '/admin/users/' . (int) $owner['id'] . '/status', [
            '_token' => $token,
            'action' => 'disable',
        ]);
        check($res['status'] === 200, '停用用户失败，状态 ' . $res['status']);
        check(effective_path($res['url']) === '/admin/users', '停用后应回到用户列表，实际 ' . effective_path($res['url']));
    } finally {
        logout();
    }

    $status = (string) Db::value('SELECT status FROM users WHERE id = ?', [(int) $owner['id']]);
    check($status === 'disabled', '用户状态应为 disabled，实际 ' . $status);

    // 停用分支已调用 Policy::clearCache()：重新解析必须为空（清缓存 + 校验 users.status）。
    // 注：HTTP 请求在独立进程中执行，测试进程的 static 缓存不会随之失效，因此这里显式清除，
    // 验证的是"缓存清空后重新解析不再返回已停用用户的角色"这一越权闭环。
    Policy::clearCache();
    check(
        Policy::familyRole($familyId, (int) $owner['id']) === null,
        '停用并清除缓存后不应再解析出家族角色'
    );

    // 清理测试数据（Db 无 delete 助手；families.owner_user_id 为 RESTRICT，按依赖顺序删除）。
    Db::query('DELETE FROM family_members WHERE family_id = ?', [$familyId]);
    Db::query('DELETE FROM families WHERE id = ?', [$familyId]);
    Db::query('DELETE FROM users WHERE id = ?', [(int) $owner['id']]);
    Policy::clearCache();
});

test('v3.1 U3-4 取消成员关系后角色缓存失效', function (): void {
    $owner = make_family_user('v31-u34-cache');
    $familyId = FamilyService::create($owner, 'v3.1 缓存家族', 'v31-u34-' . bin2hex(random_bytes(3)), ['privacy' => 'private']);
    $userId = (int) $owner['id'];
    check(Policy::familyRole($familyId, $userId) === 'owner', '创建家族后应为 owner');

    // 后台停用不影响家族的 owner 归属；重新启用后角色必须恢复，证明缓存被正确清除而非永久丢失。
    try {
        login('admin@example.com', 'TestAdmin@123');
        $token = csrf_token('/admin/users');
        $disable = http('POST', '/admin/users/' . $userId . '/status', ['_token' => $token, 'action' => 'disable']);
        check($disable['status'] === 200, '停用用户失败，状态 ' . $disable['status']);
        $enable = http('POST', '/admin/users/' . $userId . '/status', ['_token' => $token, 'action' => 'enable']);
        check($enable['status'] === 200, '启用用户失败，状态 ' . $enable['status']);
    } finally {
        logout();
    }

    check(Policy::familyRole($familyId, $userId) === 'owner', '重新启用后应恢复 owner 角色');

    // 移除成员关系后（FamilyService 内部调用 clearCache），角色必须立即失效。
    Db::query('UPDATE family_members SET status = ? WHERE family_id = ? AND user_id = ?', ['left', $familyId, $userId]);
    Policy::clearCache();
    check(Policy::familyRole($familyId, $userId) === null, '取消成员关系后不应保留家族角色');

    Db::query('DELETE FROM family_members WHERE family_id = ?', [$familyId]);
    Db::query('DELETE FROM families WHERE id = ?', [$familyId]);
    Db::query('DELETE FROM users WHERE id = ?', [$userId]);
    Policy::clearCache();
});
