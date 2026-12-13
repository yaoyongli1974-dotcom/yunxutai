<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\ArchiveService;
use App\Services\FamilyTimelineService;

/**
 * v2.9.0 Batch 6 · E6 小程序核心编辑对等。
 *
 * 覆盖 API 层（Web / 小程序共用同一批 Service 与 Policy）：
 * - E6-1 家族事件更新 / 归档；
 * - E6-2 档案更新 / 恢复；
 * - E6-3 订阅授权接口调用。
 *
 * 全部通过 Bearer token + /api/v1 断言真实 HTTP 行为，确保端侧对等可用。
 */

/** 通过邮箱密码登录 API，返回 token。 */
function v29_api_login(string $email, string $password = 'Demo@123456'): string
{
    $res = api('POST', '/api/v1/auth/token', ['email' => $email, 'password' => $password]);
    return api_token_of($res);
}

test('v2.9 E6-1 API 更新事件', function (): void {
    $owner = make_family_user('v29-e61-upd');
    $familyId = v29_make_family($owner, 'e61u');
    $eventId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '原始事件',
        'event_date' => '2020-01-01',
        'event_type' => 'other',
        'privacy' => 'family',
        'source_type' => 'user_input',
    ]);

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    check($token !== '', '应获取 API token');

    $res = api('POST', '/api/v1/family-events/' . $eventId . '/edit', [
        'title' => '编辑后事件',
        'event_date' => '2021-05-20',
        'location' => '杭州',
        'event_type' => 'migration',
        'privacy' => 'family',
        'source_type' => 'user_input',
    ], $token);
    check($res['status'] === 200, '更新事件应返回 200');

    $row = Db::fetch('SELECT title, event_date, location, event_type FROM family_events WHERE id = ?', [$eventId]);
    check(($row['title'] ?? '') === '编辑后事件', '标题应更新');
    check(($row['event_date'] ?? '') === '2021-05-20', '日期应更新');
    check(($row['location'] ?? '') === '杭州', '地点应更新');
    check(($row['event_type'] ?? '') === 'migration', '类型应更新');
});

test('v2.9 E6-1 API 删除事件', function (): void {
    $owner = make_family_user('v29-e61-del');
    $familyId = v29_make_family($owner, 'e61d');
    $eventId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '待归档事件',
        'event_date' => '2019-03-03',
        'event_type' => 'other',
        'privacy' => 'family',
        'source_type' => 'user_input',
    ]);

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('POST', '/api/v1/family-events/' . $eventId . '/archive', null, $token);
    check($res['status'] === 200, '归档事件应返回 200');

    $status = (string) Db::value('SELECT status FROM family_events WHERE id = ?', [$eventId]);
    check($status === 'archived', '事件状态应为 archived');

    // 归档后不应出现在可见事件列表
    $list = api('GET', '/api/v1/families/' . $familyId . '/events', null, $token);
    $ids = array_map(static fn ($e) => (int) ($e['id'] ?? 0), $list['data']['data']['items'] ?? []);
    check(!in_array((int) $eventId, $ids, true), '已归档事件不出现在列表');
});

test('v2.9 E6-2 API 更新档案', function (): void {
    $owner = make_family_user('v29-e62-upd');
    $familyId = v29_make_family($owner, 'e62u');
    $archiveId = v29_make_archive($owner, $familyId, '原始档案', 'family');

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('POST', '/api/v1/archives/' . $archiveId . '/edit', [
        'title' => '编辑后档案',
        'description' => '移动端补充说明',
        'archive_type' => 'photo',
        'event_date' => '2022-08-08',
        'privacy' => 'family',
    ], $token);
    check($res['status'] === 200, '更新档案应返回 200');

    $row = Db::fetch('SELECT title, description, archive_type, event_date FROM archives WHERE id = ?', [$archiveId]);
    check(($row['title'] ?? '') === '编辑后档案', '档案标题应更新');
    check(($row['archive_type'] ?? '') === 'photo', '档案类型应更新');
    check(($row['event_date'] ?? '') === '2022-08-08', '档案日期应更新');

    // 版本链应新增快照
    $versions = (int) Db::value('SELECT COUNT(*) FROM archive_versions WHERE archive_id = ?', [$archiveId]);
    check($versions >= 1, '编辑应写入版本快照');
});

test('v2.9 E6-2 API 恢复归档档案', function (): void {
    $owner = make_family_user('v29-e62-res');
    $familyId = v29_make_family($owner, 'e62r');
    $archiveId = v29_make_archive($owner, $familyId, '待恢复档案', 'family');
    Db::update('archives', ['status' => 'archived'], 'id = ?', [$archiveId]);

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('POST', '/api/v1/archives/' . $archiveId . '/restore', null, $token);
    check($res['status'] === 200, '恢复档案应返回 200');
    check(($res['data']['data']['changed'] ?? false) === true, '恢复应报告状态已变更');

    $status = (string) Db::value('SELECT status FROM archives WHERE id = ?', [$archiveId]);
    check($status === 'active', '档案应恢复为 active');
});

test('v2.9 E6-3 订阅授权接口调用', function (): void {
    $user = make_family_user('v29-e63-sub');
    $token = v29_api_login((string) $user['email'], 'FamilyTest@123');
    check($token !== '', '应获取 API token');

    $res = api('POST', '/api/v1/notifications/wechat/subscribe', ['scene' => 'anniversary', 'delta' => 2], $token);
    check($res['status'] === 200, '订阅授权应返回 200');
    $quota = (int) ($res['data']['data']['remaining_quota'] ?? 0);
    check($quota >= 2, '应返回已授予的订阅额度');
    check(($res['data']['data']['scene'] ?? '') === 'anniversary', '应回显 scene');

    // 日历订阅列表可读
    $list = api('GET', '/api/v1/calendar/subscriptions', null, $token);
    check($list['status'] === 200, '日历订阅列表应返回 200');
    check(is_array($list['data']['data']['items'] ?? null), '应返回订阅数组');
});
