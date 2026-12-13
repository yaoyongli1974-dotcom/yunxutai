<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Memorial;
use App\Models\User;
use App\Services\FamilyPersonService;
use App\Services\FamilyTimelineService;
use App\Services\MemorialService;

/**
 * v2.9.0 Batch 4 · E4 时间线聚合展示。
 *
 * 覆盖：
 * - E4-1 人物页聚合「家族事件 + 关联纪念馆生平」，按日期排序，隐私过滤；
 * - E4-1 私密纪念馆生平不在公开人物页出现；
 * - E4-2 纪念馆页展示关联家族大事记。
 *
 * 复用 Batch 1 助手的 v29_make_family / v29_make_person。
 */

test('v2.9 E4-1 人物页聚合家族事件与纪念馆生平并按日期排序', function (): void {
    $owner = make_family_user('v29-e41');
    $familyId = v29_make_family($owner, 'e41', 'public');
    // 已故 + 已核验 → 访客可见（满足公有可见口径）。
    $personId = v29_make_person($owner, $familyId, '李四', 'public', 1, 'verified');

    // 家族事件：通过服务创建并关联人物。
    FamilyTimelineService::create($owner, $familyId, [
        'title' => '家族事件-2000',
        'event_date' => '2000-05-01',
        'privacy' => 'public',
        'source_type' => 'user_input',
        'person_ids' => [$personId],
    ]);
    // 纪念馆生平：直接写 life_events（该表无 service 隐私校验，模拟已存在生平）。
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    check($memorial !== null, '演示纪念馆不存在');
    Db::insert('life_events', [
        'memorial_id' => (int) $memorial['id'],
        'event_date' => '1990-01-15',
        'title' => '纪念馆生平-1990',
        'description' => '早期经历',
        'sort_order' => 0,
        'created_by' => (int) $owner['id'],
    ]);
    Db::insert('person_memorial_links', [
        'family_id' => $familyId,
        'person_id' => $personId,
        'memorial_id' => (int) $memorial['id'],
        'created_by' => (int) $owner['id'],
        'status' => 'active',
    ]);

    // 馆主视角：两类来源均可见，且按日期升序排列。
    $timeline = FamilyPersonService::timeline($owner, $familyId, $personId);
    $titles = array_column($timeline, 'title');
    check(in_array('家族事件-2000', $titles, true), '聚合应包含家族事件');
    check(in_array('纪念馆生平-1990', $titles, true), '聚合应包含纪念馆生平');
    $dates = array_column($timeline, 'event_date');
    $sorted = $dates;
    sort($sorted);
    check($dates === $sorted, '聚合结果应按事件日期升序排序，实际：' . json_encode($dates));

    // 清理：避免污染演示纪念馆的生平与关联。
    Db::query('DELETE FROM person_memorial_links WHERE person_id = ? AND memorial_id = ?', [$personId, (int) $memorial['id']]);
    Db::query('DELETE FROM life_events WHERE memorial_id = ? AND title = ?', [(int) $memorial['id'], '纪念馆生平-1990']);
});

test('v2.9 E4-1 私密纪念馆生平不在公开人物页出现', function (): void {
    $owner = make_family_user('v29-e41b');
    $familyId = v29_make_family($owner, 'e41b', 'public');
    $personId = v29_make_person($owner, $familyId, '王五', 'public', 1, 'verified');

    // 用 owner 建一个私密纪念馆（visibility=private 且无 visitors）。
    $memorialId = MemorialService::create(MemorialService::validate([
        'full_name' => '私密馆人物',
        'gender' => 'unknown',
        'visibility' => 'private',
        'slug' => 'v29-e41b-private-' . bin2hex(random_bytes(3)),
    ])['data'], (int) $owner['id']);
    Db::insert('life_events', [
        'memorial_id' => $memorialId,
        'event_date' => '1985-03-03',
        'title' => '私密馆生平',
        'sort_order' => 0,
        'created_by' => (int) $owner['id'],
    ]);
    Db::insert('person_memorial_links', [
        'family_id' => $familyId,
        'person_id' => $personId,
        'memorial_id' => $memorialId,
        'created_by' => (int) $owner['id'],
        'status' => 'active',
    ]);

    // 访客视角：私密纪念馆的生平不应出现。
    $guestTimeline = FamilyPersonService::timeline(null, $familyId, $personId);
    check(!in_array('私密馆生平', array_column($guestTimeline, 'title'), true), '访客不应看到私密纪念馆的生平');

    // 馆主视角：可见。
    $ownerTimeline = FamilyPersonService::timeline($owner, $familyId, $personId);
    check(in_array('私密馆生平', array_column($ownerTimeline, 'title'), true), '馆主应能看到自己纪念馆的生平');
});

test('v2.9 E4-2 纪念馆页展示关联家族大事记', function (): void {
    $owner = make_family_user('v29-e42');
    $familyId = v29_make_family($owner, 'e42', 'public');
    FamilyTimelineService::create($owner, $familyId, [
        'title' => '纪念馆应展示的家族大事',
        'event_date' => '2010-09-09',
        'privacy' => 'public',
        'source_type' => 'user_input',
    ]);

    // 把演示纪念馆归属到该公开家族（馆主对演示纪念馆有编辑权限）。
    $demoOwner = User::findByEmail('demo@example.com');
    check($demoOwner !== null, '演示馆主不存在');
    $demoMemorial = Memorial::findBySlug('zhang-mingyuan');
    check($demoMemorial !== null, '演示纪念馆不存在');
    $demoMemorialId = (int) $demoMemorial['id'];
    Db::update('memorials', ['family_id' => $familyId], 'id = ?', [$demoMemorialId]);

    try {
        // 访客访问纪念馆公开页：应出现家族大事记标题与该家族入口。
        $resp = http('GET', '/m/zhang-mingyuan');
        check($resp['status'] === 200, '纪念馆公开页应返回 200，实际 ' . $resp['status']);
        check_contains($resp['body'], '纪念馆应展示的家族大事');
        check_contains($resp['body'], '家族大事记');
    } finally {
        Db::update('memorials', ['family_id' => null], 'id = ?', [$demoMemorialId]);
        Db::query('DELETE FROM family_event_persons WHERE event_id IN (SELECT id FROM family_events WHERE family_id = ?)', [$familyId]);
        Db::query('DELETE FROM family_events WHERE family_id = ?', [$familyId]);
    }
});
