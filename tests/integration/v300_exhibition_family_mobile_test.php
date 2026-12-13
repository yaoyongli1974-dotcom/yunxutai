<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\ExhibitionService;

/**
 * v3.0.0 Batch D · 展馆 / 家族移动管理。
 *
 * 覆盖：
 * - D-1 展馆编辑信息、添加展品、删除展品、新增章节、下线；
 * - D-2 家族编辑信息、状态管理（停用 / 恢复）。
 *
 * 复用 Batch 1 的 v29_make_family / v29_make_archive 与 Batch 6 的 v29_api_login 助手。
 */

test('v3.0 D-1 展馆编辑信息与展品维护', function (): void {
    $owner = make_family_user('v30-d1-exh');
    $familyId = v29_make_family($owner, 'd1exh');
    $exhibitionId = ExhibitionService::create($owner, $familyId, ['title' => '旧标题', 'privacy' => 'family']);
    $archiveId = v29_make_archive($owner, $familyId, '展品档案', 'family');

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    check($token !== '', '应获取 API token');

    // 编辑展馆信息
    $edit = api('POST', '/api/v1/exhibitions/' . $exhibitionId . '/edit', [
        'title' => '新标题', 'description' => '新简介', 'privacy' => 'family',
    ], $token);
    check($edit['status'] === 200, '编辑展馆应返回 200，实际 ' . $edit['status']);
    check((string) Db::value('SELECT title FROM exhibitions WHERE id = ?', [$exhibitionId]) === '新标题', '标题应更新为新标题');

    // 添加展品
    $add = api('POST', '/api/v1/exhibitions/' . $exhibitionId . '/items', [
        'item_type' => 'archive', 'item_id' => $archiveId, 'caption' => '说明文字', 'sort_order' => 2,
    ], $token);
    check($add['status'] === 201, '添加展品应返回 201，实际 ' . $add['status']);
    $itemId = (int) ($add['data']['data']['id'] ?? 0);
    check($itemId > 0, '应返回展品编号');

    // 编辑展品排序与说明
    $upItem = api('POST', '/api/v1/exhibition-items/' . $itemId . '/edit', [
        'caption' => '改后说明', 'sort_order' => 9,
    ], $token);
    check($upItem['status'] === 200, '编辑展品应返回 200');
    $row = Db::fetch('SELECT caption, sort_order FROM exhibition_items WHERE id = ?', [$itemId]);
    check((string) $row['caption'] === '改后说明', '展品说明应更新');
    check((int) $row['sort_order'] === 9, '展品排序应更新为 9');

    // 展馆详情应包含该展品
    $detail = api('GET', '/api/v1/exhibitions/' . $exhibitionId, null, $token);
    check($detail['status'] === 200, '展馆详情应返回 200');
    $items = $detail['data']['data']['items'] ?? [];
    check(count($items) === 1, '详情应含 1 件展品，实际 ' . count($items));

    // 移除展品
    $del = api('POST', '/api/v1/exhibition-items/' . $itemId . '/delete', [], $token);
    check($del['status'] === 200, '移除展品应返回 200');
    check(count(ExhibitionService::items($exhibitionId)) === 0, '移除后展馆不应再含该展品');
});

test('v3.0 D-1 展馆新增章节与下线', function (): void {
    $owner = make_family_user('v30-d1-chap');
    $familyId = v29_make_family($owner, 'd1chap');
    $exhibitionId = ExhibitionService::create($owner, $familyId, ['title' => '章节馆', 'privacy' => 'public']);

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $chapter = api('POST', '/api/v1/exhibitions/' . $exhibitionId . '/chapters', [
        'title' => '序章', 'subtitle' => '开场', 'body' => '正文',
    ], $token);
    check($chapter['status'] === 201, '新增章节应返回 201，实际 ' . $chapter['status']);
    $saved = ExhibitionService::chapters(ExhibitionService::find($exhibitionId));
    check(count($saved) === 1 && $saved[0]['title'] === '序章', '章节应写入并标题为序章');

    // 直接置为 published 以便测试下线（publish 需要访客可见的展品，这里不依赖）
    Db::update('exhibitions', ['status' => 'published'], 'id = ?', [$exhibitionId]);
    $offline = api('POST', '/api/v1/exhibitions/' . $exhibitionId . '/offline', [], $token);
    check($offline['status'] === 200, '下线应返回 200');
    check((string) Db::value('SELECT status FROM exhibitions WHERE id = ?', [$exhibitionId]) === 'offline', '状态应变为 offline');
});

test('v3.0 D-1 非成员编辑展馆被拒', function (): void {
    $owner = make_family_user('v30-d1-own');
    $other = make_family_user('v30-d1-other');
    $familyId = v29_make_family($owner, 'd1own', 'public');
    $exhibitionId = ExhibitionService::create($owner, $familyId, ['title' => '他人馆', 'privacy' => 'public']);

    $token = v29_api_login((string) $other['email'], 'FamilyTest@123');
    $res = api('POST', '/api/v1/exhibitions/' . $exhibitionId . '/edit', ['title' => '篡改'], $token);
    check($res['status'] === 404 || $res['status'] === 403, '非成员编辑应被拒，实际 ' . $res['status']);
});

test('v3.0 D-2 家族信息编辑保存', function (): void {
    $owner = make_family_user('v30-d2-edit');
    $familyId = v29_make_family($owner, 'd2edit');

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('POST', '/api/v1/families/' . $familyId . '/edit', [
        'name' => '新家族名', 'surname' => '新姓', 'description' => '新简介', 'origin_place' => '新发源地',
    ], $token);
    check($res['status'] === 200, '编辑家族应返回 200，实际 ' . $res['status']);
    $row = Db::fetch('SELECT name, surname, origin_place FROM families WHERE id = ?', [$familyId]);
    check((string) $row['name'] === '新家族名', '家族名称应更新');
    check((string) $row['surname'] === '新姓', '姓氏应更新');
    check((string) $row['origin_place'] === '新发源地', '发源地应更新');
});

test('v3.0 D-2 家族详情私密馆 owner 可读', function (): void {
    $owner = make_family_user('v30-d2-detail');
    $familyId = v29_make_family($owner, 'd2detail', 'private');
    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $res = api('GET', '/api/v1/families/' . $familyId, null, $token);
    check($res['status'] === 200, '私密家族 owner 读取详情应返回 200，实际 ' . $res['status']);
    check((int) ($res['data']['data']['family']['id'] ?? 0) === $familyId, '应返回对应家族');

    // 非成员读取私密家族应 404
    $other = make_family_user('v30-d2-detail-x');
    $otherToken = v29_api_login((string) $other['email'], 'FamilyTest@123');
    $denied = api('GET', '/api/v1/families/' . $familyId, null, $otherToken);
    check($denied['status'] === 404, '非成员读取私密家族应 404，实际 ' . $denied['status']);
});

test('v3.0 D-2 家族停用与恢复', function (): void {
    $owner = make_family_user('v30-d2-status');
    $familyId = v29_make_family($owner, 'd2status');

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $suspend = api('POST', '/api/v1/families/' . $familyId . '/status/suspend', [], $token);
    check($suspend['status'] === 200, '停用家族应返回 200');
    check((string) Db::value('SELECT status FROM families WHERE id = ?', [$familyId]) === 'suspended', '状态应为 suspended');

    $restore = api('POST', '/api/v1/families/' . $familyId . '/status/restore', [], $token);
    check($restore['status'] === 200, '恢复家族应返回 200');
    check((string) Db::value('SELECT status FROM families WHERE id = ?', [$familyId]) === 'active', '状态应为 active');
});
