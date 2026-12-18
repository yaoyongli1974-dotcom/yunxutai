<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Models\Memorial;
use App\Models\ServiceRequest;
use App\Services\AnniversaryReminderService;
use App\Services\CalendarSubscriptionService;
use App\Services\FamilyService;
use App\Services\InstitutionService;
use App\Services\MemorialService;
use App\Services\NotificationService;
use App\Services\PaymentGatewayService;
use App\Services\StewardshipService;

/**
 * v2.5.0 闭环修复 Batch 4a（A15–A19）回归测试。
 * 覆盖：机构暂停枚举、服务申请支付闭环、机构代管馆主移交、家庭日历先过滤后截断、
 * 通知中心站内口径与安全链接。
 */

test('v2.5 A15 机构状态支持 suspended 且仅平台管理员可操作', function (): void {
    $column = Db::fetch(
        'SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
        ['institutions', 'status']
    );
    check($column !== null && str_contains((string) $column['COLUMN_TYPE'], "'suspended'"), '迁移后 institutions.status 应包含 suspended');

    $admin = Db::fetch("SELECT * FROM users WHERE email = 'admin@example.com' LIMIT 1");
    check(is_array($admin), '测试管理员不存在');
    $instId = InstitutionService::create($admin, '暂停状态机构', 'v250-inst-' . bin2hex(random_bytes(4)));

    InstitutionService::updateStatus($admin, $instId, 'suspended');
    check((string) Db::value('SELECT status FROM institutions WHERE id = ?', [$instId]) === 'suspended', '机构应写入 suspended 而非被截断');
    InstitutionService::updateStatus($admin, $instId, 'disabled');
    check((string) Db::value('SELECT status FROM institutions WHERE id = ?', [$instId]) === 'disabled', '机构应支持 disabled');

    $invalid = false;
    try {
        InstitutionService::updateStatus($admin, $instId, 'archived');
    } catch (HttpException $e) {
        $invalid = $e->getStatusCode() === 422;
    }
    check($invalid, '非法机构状态应返回 422');

    $member = make_family_user('v250-inst-member');
    $denied = false;
    try {
        InstitutionService::updateStatus($member, $instId, 'active');
    } catch (HttpException $e) {
        $denied = $e->getStatusCode() === 403;
    }
    check($denied, '非平台管理员变更机构状态应返回 403');
});

test('v2.5 A16 服务申请支付成功后关闭申请且金额取后台报价', function (): void {
    $owner = make_family_user('v250-service-owner');
    $other = make_family_user('v250-service-other');
    $requestId = ServiceRequest::create(
        (int) $owner['id'],
        null,
        '服务申请人',
        '13800000000',
        'photo_restore',
        '测试书面报价支付'
    );
    Db::update('service_requests', ['quoted_price_cents' => 19900], 'id = ?', [$requestId]);

    login((string) $owner['email'], 'FamilyTest@123');
    $token = csrf_token('/billing');
    $response = http('POST', '/billing/checkout', [
        '_token' => $token,
        'biz_type' => 'service_request',
        'request_id' => (string) $requestId,
        'provider' => 'demo',
        'amount_cents' => '1',
    ], [], false);
    check($response['status'] === 302 && str_contains((string) $response['location'], '/billing/pay/'), '服务申请应创建支付单并跳转收银台');

    $tx = Db::fetch("SELECT * FROM payment_transactions WHERE biz_type = 'service_request' AND biz_id = ? ORDER BY id DESC LIMIT 1", [$requestId]);
    check($tx !== null && (int) $tx['amount_cents'] === 19900, '支付金额必须取后台书面报价，不能被客户端篡改');

    PaymentGatewayService::markPaid((string) $tx['trade_no'], 'TEST-SERVICE-' . $requestId, ['source' => 'v250-test']);
    $request = ServiceRequest::find($requestId);
    check($request !== null && (string) $request['status'] === 'closed', '支付成功后服务申请状态应为 closed');
    check(!empty($request['handled_at']), '支付成功后应写入 handled_at');

    $again = PaymentGatewayService::markPaid((string) $tx['trade_no'], 'TEST-SERVICE-' . $requestId, []);
    check((string) $again['status'] === 'paid', '重复核销应保持幂等');

    $foreignRequest = ServiceRequest::create((int) $other['id'], null, '他人申请', '13900000000', 'photo_restore', '');
    Db::update('service_requests', ['quoted_price_cents' => 9900], 'id = ?', [$foreignRequest]);
    $foreign = http('POST', '/billing/checkout', [
        '_token' => $token,
        'biz_type' => 'service_request',
        'request_id' => (string) $foreignRequest,
    ], [], false);
    check($foreign['status'] === 404, '他人服务申请不可下单，实际 ' . $foreign['status']);
});

test('v2.5 A17 机构代管纪念馆移交后更新 handover_status 且馆主唯一', function (): void {
    $admin = Db::fetch("SELECT * FROM users WHERE email = 'admin@example.com' LIMIT 1");
    check(is_array($admin), '测试管理员不存在');
    $institutionId = InstitutionService::create($admin, '移交测试机构', 'v250-handover-' . bin2hex(random_bytes(4)));

    $owner = make_family_user('v250-handover-owner');
    $target = make_family_user('v250-handover-target');
    $memorialId = MemorialService::create([
        'full_name' => '机构移交先人',
        'gender' => 'male',
        'birth_date' => '1940-01-01',
        'death_date' => '2020-01-01',
        'birth_place' => '',
        'death_place' => '',
        'bio' => '机构代管移交测试',
        'title' => '机构代管纪念馆',
        'summary' => '',
        'visibility' => 'private',
        'slug' => 'v250-handover-' . bin2hex(random_bytes(4)),
    ], (int) $owner['id']);
    Memorial::update($memorialId, ['status' => 'active']);
    Db::insert('memorial_members', [
        'memorial_id' => $memorialId,
        'user_id' => (int) $target['id'],
        'role' => 'editor',
        'status' => 'active',
        'invited_by' => (int) $owner['id'],
    ]);
    Db::insert('institution_memorials', [
        'institution_id' => $institutionId,
        'memorial_id' => $memorialId,
        'managed_by_user_id' => (int) $admin['id'],
        'handover_status' => 'transfer_pending',
    ]);
    \App\Core\Policy::clearCache();

    $memorial = Memorial::find($memorialId);
    check($memorial !== null, '纪念馆不存在');
    $issued = StewardshipService::initiateTransfer($memorial, (int) $owner['id'], (int) $target['id']);
    $result = StewardshipService::acceptTransfer($issued['token'], $target);

    check((int) $result['memorial_id'] === $memorialId, '接任结果纪念馆错误');
    check((string) Db::value('SELECT handover_status FROM institution_memorials WHERE institution_id = ? AND memorial_id = ?', [$institutionId, $memorialId]) === 'handed_over', '机构代管状态应更新为 handed_over');
    check((int) Db::value("SELECT COUNT(*) FROM memorial_members WHERE memorial_id = ? AND role = 'owner' AND status = 'active'", [$memorialId]) === 1, '纪念馆应只有一个有效馆主');
    check(\App\Core\Policy::memberRole($memorialId, (int) $target['id']) === 'owner', '受让人应成为馆主');
    check(\App\Core\Policy::memberRole($memorialId, (int) $owner['id']) === 'editor', '原馆主应降为协作者');
    check((int) Db::value('SELECT created_by FROM memorials WHERE id = ?', [$memorialId]) === (int) $owner['id'], 'created_by 应保留历史创建人语义');
});

test('v2.5 A18 家庭 ICS 先过滤再截断且仪表盘仍限量 12 条', function (): void {
    $user = make_family_user('v250-calendar');
    $familyA = FamilyService::create($user, '日历家族A', 'v250-cal-a-' . bin2hex(random_bytes(3)));
    $familyB = FamilyService::create($user, '日历家族B', 'v250-cal-b-' . bin2hex(random_bytes(3)));

    $now = time();
    $insertPerson = static function (int $familyId, int $userId, string $name, int $offsetDays): void {
        $personId = Db::insert('persons', [
            'full_name' => $name,
            'gender' => 'male',
            'death_date' => date('Y-m-d', time() + $offsetDays * 86400),
            'verification_status' => 'none',
            'created_by' => $userId,
        ]);
        Db::insert('family_persons', [
            'family_id' => $familyId,
            'person_id' => $personId,
            'name' => $name,
            'gender' => 'male',
            'death_date' => date('Y-m-d', time() + $offsetDays * 86400),
            'privacy' => 'family',
            'is_deceased' => 1,
            'created_by' => $userId,
        ]);
    };
    for ($i = 1; $i <= 20; $i++) {
        $insertPerson($familyB, (int) $user['id'], 'B族先人' . $i, $i);
    }
    for ($i = 1; $i <= 20; $i++) {
        $insertPerson($familyA, (int) $user['id'], 'A族先人' . $i, 40 + $i);
    }

    $dashboard = AnniversaryReminderService::upcomingForUser((int) $user['id'], 365);
    check(count($dashboard) === 12, '仪表盘默认仍应只返回 12 条');

    $subscription = CalendarSubscriptionService::create((int) $user['id'], $familyA);
    $ics = CalendarSubscriptionService::renderIcsByToken($subscription['token']);
    check(is_string($ics), '家庭日历应成功渲染');
    check(substr_count((string) $ics, 'BEGIN:VEVENT') >= 20, '家庭 ICS 应包含该家族至少 20 条纪念日，实际 ' . substr_count((string) $ics, 'BEGIN:VEVENT'));
    check_contains((string) $ics, 'A族先人1');
    check_contains((string) $ics, 'A族先人20');
    check(!str_contains((string) $ics, 'B族先人1'), '其它家族事件不得混入家庭 ICS');
    check_contains((string) $ics, 'BEGIN:VCALENDAR');
});

test('v2.5 A19 通知中心只展示站内成功通知并安全渲染链接', function (): void {
    $user = make_family_user('v250-notify');
    $userId = (int) $user['id'];
    $suffix = bin2hex(random_bytes(4));
    $insert = static function (string $title, string $channel, string $status, ?string $link = null) use ($userId): int {
        return Db::insert('notifications', [
            'user_id' => $userId,
            'type' => 'family_invitation',
            'title' => $title,
            'body' => '通知正文',
            'link' => $link,
            'channel' => $channel,
            'status' => $status,
        ]);
    };
    $safeId = $insert('站内成功-' . $suffix, 'in_app', 'sent', '/notifications');
    $insert('站内失败-' . $suffix, 'in_app', 'failed', '/notifications');
    $insert('邮件成功-' . $suffix, 'email', 'sent', '/notifications');
    $insert('危险链接-' . $suffix, 'in_app', 'sent', 'javascript:alert(1)');

    check(NotificationService::unreadCount($userId) === 2, '未读数只应统计站内成功通知');
    $list = NotificationService::forUser($userId);
    check(count($list) === 2, '通知列表只应返回站内成功通知');
    foreach ($list as $row) {
        check((string) $row['channel'] === 'in_app' && (string) $row['status'] === 'sent', '列表混入非站内成功通知');
    }

    login((string) $user['email'], 'FamilyTest@123');
    $page = http('GET', '/notifications');
    check_contains($page['body'], '站内成功-' . $suffix);
    check(!str_contains($page['body'], '站内失败-' . $suffix), '站内失败通知不应展示');
    check(!str_contains($page['body'], '邮件成功-' . $suffix), '邮件通知不应混入站内列表');
    check_contains($page['body'], 'href="' . url('/notifications') . '"');
    check(!str_contains($page['body'], 'javascript:alert'), '危险链接必须被过滤');

    $token = csrf_token('/notifications');
    http('POST', '/notifications/' . $safeId . '/read', ['_token' => $token]);
    check(NotificationService::unreadCount($userId) === 1, '标记已读后未读数应减少');
});
