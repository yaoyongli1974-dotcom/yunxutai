<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\CalendarSubscriptionService;
use App\Services\GenealogyService;
use App\Services\MemorialService;

/**
 * v3.0.0 Batch E · 事务中心与提醒。
 *
 * 覆盖：
 * - E-1 GET /me/todos 聚合待审关系、待接受邀请、草稿纪念馆；
 * - E-2 日历订阅创建与撤销；
 * - E-3 通知列表（类型标签数据齐备）。
 *
 * 复用 Batch 1 的 v29_make_family / v29_make_person 与 Batch 6 的 v29_api_login 助手。
 */

test('v3.0 E-1 待办聚合含待审关系与家族邀请', function (): void {
    $owner = make_family_user('v30-e1');
    $familyId = v29_make_family($owner, 'e1todo', 'private');
    $a = v29_make_person($owner, $familyId, '甲', 'family', 1, 'verified');
    $b = v29_make_person($owner, $familyId, '乙', 'family', 1, 'verified');
    // 制造一条待审关系
    GenealogyService::submit($owner, $familyId, $a, $b, 'spouse', '测试关系');

    // 制造一条指向 owner 邮箱的待接受邀请（另一个家族）
    $otherOwner = make_family_user('v30-e1-inv');
    $otherFamily = v29_make_family($otherOwner, 'e1inv');
    Db::insert('family_invitations', [
        'family_id' => $otherFamily,
        'email' => (string) $owner['email'],
        'role' => 'member',
        'token_hash' => bin2hex(random_bytes(32)),
        'status' => 'pending',
        'expires_at' => date('Y-m-d H:i:s', time() + 86400),
        'invited_by' => (int) $otherOwner['id'],
    ]);

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('GET', '/api/v1/me/todos', null, $token);
    check($res['status'] === 200, '待办接口应返回 200，实际 ' . $res['status']);
    $data = $res['data']['data'] ?? [];
    $counts = $data['counts'] ?? [];
    check(($counts['pending_relationships'] ?? 0) >= 1, '应至少有一条待审关系');
    check(($counts['pending_invitations'] ?? 0) >= 1, '应至少有一条待接受邀请');
    check(($counts['total'] ?? 0) >= 2, '待办总数应不小于 2');
    $rel = $data['pending_relationships'][0] ?? [];
    check(($rel['family_name'] ?? '') !== '', '待审关系应带家族名');
});

test('v3.0 E-1 草稿纪念馆进入待办', function (): void {
    $owner = make_family_user('v30-e1draft');
    $data = MemorialService::validate([
        'full_name' => '草稿者', 'gender' => 'male', 'visibility' => 'private',
        'slug' => 'v30-draft-' . bin2hex(random_bytes(3)), 'declaration' => true,
    ]);
    MemorialService::create($data['data'], (int) $owner['id']);

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('GET', '/api/v1/me/todos', null, $token);
    $data = $res['data']['data'] ?? [];
    check(($data['counts']['draft_memorials'] ?? 0) >= 1, '草稿纪念馆应计入待办');
    $draft = $data['draft_memorials'][0] ?? [];
    check(($draft['slug'] ?? '') !== '', '草稿条目应带 slug');
});

test('v3.0 E-2 日历订阅创建与撤销', function (): void {
    $owner = make_family_user('v30-e2');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $create = api('POST', '/api/v1/calendar/subscriptions', ['label' => '我的纪念日日历'], $token);
    check($create['status'] === 201, '创建订阅应返回 201，实际 ' . $create['status']);
    $subId = (int) ($create['data']['data']['id'] ?? 0);
    check($subId > 0, '应返回订阅编号');
    check(($create['data']['data']['feed_url'] ?? '') !== '', '应返回 feed_url');

    $list = api('GET', '/api/v1/calendar/subscriptions', null, $token);
    $items = $list['data']['data']['items'] ?? [];
    check(count($items) >= 1, '订阅列表应至少有一条');

    $revoke = api('POST', '/api/v1/calendar/subscriptions/' . $subId . '/revoke', [], $token);
    check($revoke['status'] === 200, '撤销订阅应返回 200，实际 ' . $revoke['status']);
    $status = (string) Db::value('SELECT status FROM calendar_subscriptions WHERE id = ?', [$subId]);
    check($status === 'revoked', '订阅状态应为 revoked，实际 ' . $status);

    // 重复撤销应 404
    $again = api('POST', '/api/v1/calendar/subscriptions/' . $subId . '/revoke', [], $token);
    check($again['status'] === 404, '重复撤销应返回 404，实际 ' . $again['status']);
});

test('v3.0 E-3 通知列表可带类型返回', function (): void {
    $owner = make_family_user('v30-e3');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('GET', '/api/v1/notifications', null, $token);
    check($res['status'] === 200, '通知列表应返回 200，实际 ' . $res['status']);
    check(is_array($res['data']['data']['items'] ?? null), '应返回通知数组');
    check(array_key_exists('unread_count', $res['data']['data'] ?? []), '应返回未读计数');
});

test('v3.0 E-2 撤销他人订阅被拒', function (): void {
    $owner = make_family_user('v30-e2own');
    $other = make_family_user('v30-e2other');
    $created = CalendarSubscriptionService::create((int) $owner['id'], null, '归属他人订阅');

    $token = v29_api_login((string) $other['email'], 'FamilyTest@123');
    $res = api('POST', '/api/v1/calendar/subscriptions/' . (int) $created['id'] . '/revoke', [], $token);
    check($res['status'] === 404, '撤销他人订阅应返回 404，实际 ' . $res['status']);
});

test('v3.0 纪念馆详情返回所属家族', function (): void {
    $owner = make_family_user('v30-famlink');
    $familyId = v29_make_family($owner, 'famlink', 'public');
    $memorialId = MemorialService::create(
        MemorialService::validate(['full_name' => '家族关联者', 'gender' => 'male', 'visibility' => 'public', 'slug' => 'v30-famlink-' . bin2hex(random_bytes(3)), 'declaration' => true])['data'],
        (int) $owner['id']
    );
    \App\Core\Db::update('memorials', ['family_id' => $familyId, 'status' => 'active', 'visibility' => 'public', 'verification_status' => 'verified'], 'id = ?', [$memorialId]);
    $slug = (string) \App\Core\Db::value('SELECT slug FROM memorials WHERE id = ?', [$memorialId]);

    // 游客可见并返回归属家族
    $res = api('GET', '/api/v1/memorials/' . $slug);
    check($res['status'] === 200, '纪念馆详情应返回 200，实际 ' . $res['status']);
    check((int) ($res['data']['data']['summary']['family_id'] ?? 0) === $familyId, '应返回归属家族 id');
    check((string) ($res['data']['data']['summary']['family_name'] ?? '') !== '', '应返回归属家族名');
});

test('v3.0 私密草稿馆 owner 可读详情并得到管理角色', function (): void {
    $owner = make_family_user('v30-privowner');
    $memorialId = MemorialService::create(
        MemorialService::validate(['full_name' => '私密草稿者', 'gender' => 'male', 'visibility' => 'private', 'slug' => 'v30-priv-' . bin2hex(random_bytes(3)), 'declaration' => true])['data'],
        (int) $owner['id']
    );
    $slug = (string) \App\Core\Db::value('SELECT slug FROM memorials WHERE id = ?', [$memorialId]);

    // 游客不可见
    $guest = api('GET', '/api/v1/memorials/' . $slug);
    check($guest['status'] === 404, '游客读私密草稿应 404，实际 ' . $guest['status']);

    // owner 带 token 可见，并返回 role=owner（前端据 canManage 显示馆内管理）
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('GET', '/api/v1/memorials/' . $slug, null, $token);
    check($res['status'] === 200, 'owner 读私密草稿应 200，实际 ' . $res['status']);
    check(($res['data']['data']['summary']['role'] ?? '') === 'owner', 'owner 详情应返回 role=owner');
});
