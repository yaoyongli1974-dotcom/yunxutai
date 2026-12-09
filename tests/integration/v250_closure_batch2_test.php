<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Policy;
use App\Models\Article;
use App\Models\Media;
use App\Models\Memorial;
use App\Models\Message;
use App\Models\User;
use App\Services\FamilyAnnualChronicleService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\MemorialService;

test('v2.5 A10 公开画廊展示照片、视频、音频与文献', function (): void {
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    $owner = User::findByEmail('demo@example.com');
    check($memorial !== null && $owner !== null, '演示纪念馆或馆主不存在');

    $memorialId = (int) $memorial['id'];
    $suffix = bin2hex(random_bytes(4));
    $ids = [];
    try {
        $ids[] = Media::create($memorialId, (int) $owner['id'], [
            'disk_path' => 'media/v250-photo-' . $suffix . '.jpg',
            'original_name' => '公开照片-' . $suffix . '.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => 1024,
        ], 'photo', 'visitors', '公开照片-' . $suffix);
        $ids[] = Media::create($memorialId, (int) $owner['id'], [
            'disk_path' => 'media/v250-video-' . $suffix . '.mp4',
            'original_name' => '公开视频-' . $suffix . '.mp4',
            'mime' => 'video/mp4',
            'size_bytes' => 2048,
        ], 'video', 'visitors', '公开视频-' . $suffix);
        $ids[] = Media::create($memorialId, (int) $owner['id'], [
            'disk_path' => 'media/v250-audio-' . $suffix . '.mp3',
            'original_name' => '公开音频-' . $suffix . '.mp3',
            'mime' => 'audio/mpeg',
            'size_bytes' => 2048,
        ], 'audio', 'visitors', '公开音频-' . $suffix);
        $ids[] = Media::create($memorialId, (int) $owner['id'], [
            'disk_path' => 'media/v250-doc-' . $suffix . '.pdf',
            'original_name' => '家族文献-' . $suffix . '.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 4096,
        ], 'document', 'visitors', '公开文献-' . $suffix);
        $memberOnlyId = Media::create($memorialId, (int) $owner['id'], [
            'disk_path' => 'media/v250-private-' . $suffix . '.jpg',
            'original_name' => '仅成员照片-' . $suffix . '.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => 1024,
        ], 'photo', 'members', '仅成员照片-' . $suffix);
        $ids[] = $memberOnlyId;

        reset_session();
        $guest = http('GET', '/m/zhang-mingyuan/gallery');
        check($guest['status'] === 200, '访客画廊应 200');
        check_contains($guest['body'], '<img', '画廊应渲染照片');
        check_contains($guest['body'], '<video', '画廊应渲染视频');
        check_contains($guest['body'], '<audio', '画廊应渲染音频');
        check_contains($guest['body'], '家族文献-' . $suffix . '.pdf', '画廊应显示文献名称');
        check_contains($guest['body'], '/media/' . $ids[3], '画廊应提供文献访问链接');
        check_not_contains($guest['body'], '仅成员照片-' . $suffix, '访客不应看到仅成员媒体');
        check(http('GET', '/media/' . $memberOnlyId, null, [], false)['status'] === 404, '访客直链访问仅成员媒体应 404');

        login('demo@example.com', 'Demo@123456');
        $member = http('GET', '/m/zhang-mingyuan/gallery');
        check_contains($member['body'], '仅成员照片-' . $suffix, '家族成员应看到仅成员媒体');
    } finally {
        foreach ($ids as $id) {
            Db::query('DELETE FROM media WHERE id = ?', [$id]);
        }
    }
});

test('v2.5 A11 馆主可见全部私密留言，普通成员仅见自己的私密留言', function (): void {
    $memorialId = (int) Db::value('SELECT id FROM memorials WHERE slug = ?', ['zhang-mingyuan']);
    $owner = User::findByEmail('demo@example.com');
    $editor = User::findByEmail('family@example.com');
    check($memorialId > 0 && $owner !== null && $editor !== null, '前置纪念馆或账号不存在');

    $third = make_family_user('v250-msg-third');
    $membershipId = Db::insert('memorial_members', [
        'memorial_id' => $memorialId,
        'user_id' => (int) $third['id'],
        'role' => 'viewer',
        'status' => 'active',
    ]);
    Policy::clearCache();

    $suffix = bin2hex(random_bytes(4));
    $editorPrivate = '编辑私密留言-' . $suffix;
    $thirdPrivate = '成员私密留言-' . $suffix;
    $publicContent = '公开留言-' . $suffix;
    $messageIds = [];
    try {
        $messageIds[] = Message::create($memorialId, (int) $editor['id'], '编辑', $editorPrivate, null, 'visible', 'private');
        $messageIds[] = Message::create($memorialId, (int) $third['id'], '成员', $thirdPrivate, null, 'visible', 'private');
        $messageIds[] = Message::create($memorialId, (int) $editor['id'], '编辑', $publicContent, null, 'visible', 'public');

        $ownerToken = api_token_of(api('POST', '/api/v1/auth/token', ['email' => 'demo@example.com', 'password' => 'Demo@123456']));
        $editorToken = api_token_of(api('POST', '/api/v1/auth/token', ['email' => 'family@example.com', 'password' => 'Demo@123456']));
        $thirdToken = api_token_of(api('POST', '/api/v1/auth/token', ['email' => (string) $third['email'], 'password' => 'FamilyTest@123']));

        $ownerView = api('GET', '/api/v1/memorials/zhang-mingyuan/messages', null, $ownerToken);
        check($ownerView['status'] === 200, '馆主读取留言应 200');
        $ownerContents = array_column($ownerView['data']['data']['items'] ?? [], 'content');
        check(in_array($editorPrivate, $ownerContents, true), '馆主应看到编辑的私密留言');
        check(in_array($thirdPrivate, $ownerContents, true), '馆主应看到其他成员的私密留言');

        $editorView = api('GET', '/api/v1/memorials/zhang-mingyuan/messages', null, $editorToken);
        check($editorView['status'] === 200, '普通成员读取留言应 200');
        $editorContents = array_column($editorView['data']['data']['items'] ?? [], 'content');
        check(in_array($editorPrivate, $editorContents, true), '成员应看到自己的私密留言');
        check(!in_array($thirdPrivate, $editorContents, true), '成员不应看到他人的私密留言');
        check(in_array($publicContent, $editorContents, true), '成员应看到公开留言');

        $thirdView = api('GET', '/api/v1/memorials/zhang-mingyuan/messages', null, $thirdToken);
        $thirdContents = array_column($thirdView['data']['data']['items'] ?? [], 'content');
        check(in_array($thirdPrivate, $thirdContents, true), '另一成员应看到自己的私密留言');
        check(!in_array($editorPrivate, $thirdContents, true), '另一成员不应看到编辑的私密留言');

        $guestView = api('GET', '/api/v1/memorials/zhang-mingyuan/messages');
        check($guestView['status'] === 200, '访客读取留言应 200');
        $guestContents = array_column($guestView['data']['data']['items'] ?? [], 'content');
        check(!in_array($editorPrivate, $guestContents, true), '访客不应看到私密留言');
        check(!in_array($thirdPrivate, $guestContents, true), '访客不应看到成员私密留言');
        check(in_array($publicContent, $guestContents, true), '访客应看到公开留言');

        login('family@example.com', 'Demo@123456');
        $editorPage = http('GET', '/manage/memorials/' . $memorialId . '/moderation', null, [], false);
        check($editorPage['status'] === 403, '协作者不应进入留言审核页，实际 ' . $editorPage['status']);
        reset_session();
        login('demo@example.com', 'Demo@123456');
        $ownerPage = http('GET', '/manage/memorials/' . $memorialId . '/moderation', null, [], false);
        check($ownerPage['status'] === 200, '馆主应能进入留言审核页，实际 ' . $ownerPage['status']);
        check_contains($ownerPage['body'], $editorPrivate, '馆主审核页应显示私密留言用于审核');
    } finally {
        foreach ($messageIds as $id) {
            Db::query('DELETE FROM messages WHERE id = ?', [$id]);
        }
        Db::query('DELETE FROM memorial_members WHERE id = ?', [$membershipId]);
        Policy::clearCache();
    }
});

test('v2.5 A12 人物页只显示关联且有权查看的纪念馆', function (): void {
    $ownerA = make_family_user('v250-person-a');
    $ownerB = make_family_user('v250-person-b');
    $familyA = FamilyService::create($ownerA, '人物页家族 A', 'v250-pa-' . bin2hex(random_bytes(3)), ['privacy' => 'public']);
    $familyB = FamilyService::create($ownerB, '人物页家族 B', 'v250-pb-' . bin2hex(random_bytes(3)), ['privacy' => 'private']);
    $suffix = bin2hex(random_bytes(4));

    $personId = FamilyPersonService::create($ownerA, $familyA, [
        'name' => '人物页测试先人',
        'gender' => 'male',
        'birth_date' => '1930-01-01',
        'death_date' => '2000-01-01',
        'privacy' => 'private',
        'is_deceased' => true,
    ]);

    $memorialA = MemorialService::create([
        'full_name' => '关联纪念馆人物-' . $suffix,
        'gender' => 'male',
        'birth_date' => '1930-01-01',
        'death_date' => '2000-01-01',
        'birth_place' => '',
        'death_place' => '',
        'bio' => '',
        'title' => '关联可见纪念馆-' . $suffix,
        'summary' => '',
        'visibility' => 'private',
        'slug' => 'v250-linked-' . $suffix,
    ], (int) $ownerA['id']);
    Db::update('memorials', [
        'status' => 'active',
        'visibility' => 'private',
        'verification_status' => 'verified',
    ], 'id = ?', [$memorialA]);

    $memorialB = MemorialService::create([
        'full_name' => '越权纪念馆人物-' . $suffix,
        'gender' => 'female',
        'birth_date' => '1940-01-01',
        'death_date' => '2010-01-01',
        'birth_place' => '',
        'death_place' => '',
        'bio' => '',
        'title' => '未授权纪念馆-' . $suffix,
        'summary' => '',
        'visibility' => 'private',
        'slug' => 'v250-leak-' . $suffix,
    ], (int) $ownerB['id']);
    Db::update('memorials', [
        'status' => 'active',
        'visibility' => 'private',
        'verification_status' => 'verified',
    ], 'id = ?', [$memorialB]);

    try {
        FamilyPersonService::linkMemorial($ownerA, $familyA, $personId, $memorialA, '测试关联');
        login((string) $ownerA['email'], 'FamilyTest@123');
        $page = http('GET', '/families/' . $familyA . '/persons/' . $personId);
        check($page['status'] === 200, '人物页应可访问');
        check_contains($page['body'], '关联可见纪念馆-' . $suffix, '关联且有权的纪念馆应显示');
        check_not_contains($page['body'], '未授权纪念馆-' . $suffix, '不应泄露未授权纪念馆标题');
    } finally {
        Db::query('DELETE FROM person_memorial_links WHERE person_id = ?', [$personId]);
        Db::query('DELETE FROM family_persons WHERE id = ?', [$personId]);
        foreach ([$memorialA, $memorialB] as $memorialId) {
            $deceasedId = (int) Db::value('SELECT deceased_id FROM memorials WHERE id = ?', [$memorialId]);
            Db::query('DELETE FROM memorials WHERE id = ?', [$memorialId]);
            Db::query('DELETE FROM deceased WHERE id = ?', [$deceasedId]);
        }
        Db::query('DELETE FROM family_members WHERE family_id IN (?, ?)', [$familyA, $familyB]);
        Db::query('DELETE FROM families WHERE id IN (?, ?)', [$familyA, $familyB]);
        Policy::clearCache();
    }
});

test('v2.5 A13 时间轴与年记按角色过滤私密事件和在世人物', function (): void {
    $owner = make_family_user('v250-privacy-owner');
    $member = make_family_user('v250-privacy-member');
    $familyId = FamilyService::create($owner, '隐私口径家族', 'v250-priv-' . bin2hex(random_bytes(3)), ['privacy' => 'public']);
    Db::insert('family_members', [
        'family_id' => $familyId,
        'user_id' => (int) $member['id'],
        'role' => 'member',
        'status' => 'active',
        'joined_at' => date('Y-m-d H:i:s'),
        'invited_by' => (int) $owner['id'],
    ]);
    Policy::clearCache();

    $suffix = bin2hex(random_bytes(4));
    $publicId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '公开事件-' . $suffix,
        'event_date' => date('Y-m-d'),
        'privacy' => 'public',
    ]);
    $familyEventId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '家族事件-' . $suffix,
        'event_date' => date('Y-m-d'),
        'privacy' => 'family',
    ]);
    $privateId = FamilyTimelineService::create($owner, $familyId, [
        'title' => '私密事件-' . $suffix,
        'event_date' => date('Y-m-d'),
        'privacy' => 'private',
    ]);
    $livingId = FamilyPersonService::create($owner, $familyId, [
        'name' => '在世人物-' . $suffix,
        'privacy' => 'private',
        'is_deceased' => false,
    ]);

    try {
        $memberEvents = FamilyTimelineService::events($member, $familyId);
        $memberTitles = array_column($memberEvents, 'title');
        check(in_array('公开事件-' . $suffix, $memberTitles, true), '普通成员应看到公开事件');
        check(in_array('家族事件-' . $suffix, $memberTitles, true), '普通成员应看到家族事件');
        check(!in_array('私密事件-' . $suffix, $memberTitles, true), '普通成员不应看到私密事件');
        check(FamilyTimelineService::event($member, $privateId) === null, '普通成员不应查看私密事件详情');

        $ownerTitles = array_column(FamilyTimelineService::events($owner, $familyId), 'title');
        check(in_array('私密事件-' . $suffix, $ownerTitles, true), '家族管理员应看到私密事件');

        $visitorTitles = array_column(FamilyTimelineService::events(null, $familyId), 'title');
        check(in_array('公开事件-' . $suffix, $visitorTitles, true), '访客应看到公开事件');
        check(!in_array('家族事件-' . $suffix, $visitorTitles, true), '访客不应看到家族内事件');
        check(!in_array('私密事件-' . $suffix, $visitorTitles, true), '访客不应看到私密事件');

        $report = FamilyAnnualChronicleService::build($member, $familyId, (int) date('Y'));
        $reportEventTitles = array_column($report['events'], 'title');
        check(!in_array('私密事件-' . $suffix, $reportEventTitles, true), '年记不应包含私密事件');
        $reportPersonNames = array_column($report['persons'], 'name');
        check(!in_array('在世人物-' . $suffix, $reportPersonNames, true), '年记不应包含未授权在世人物');
        check(!str_contains((string) $report['summary_text'], '私密事件-' . $suffix), '年记正文不应泄露私密事件');
        check(!str_contains((string) $report['summary_text'], '在世人物-' . $suffix), '年记正文不应泄露在世人物');
    } finally {
        Db::query('DELETE FROM family_event_persons WHERE event_id IN (?, ?, ?)', [$publicId, $familyEventId, $privateId]);
        Db::query('DELETE FROM family_events WHERE family_id = ?', [$familyId]);
        Db::query('DELETE FROM family_persons WHERE id = ?', [$livingId]);
        Db::query('DELETE FROM family_members WHERE family_id = ?', [$familyId]);
        Db::query('DELETE FROM families WHERE id = ?', [$familyId]);
        Policy::clearCache();
    }
});

test('v2.5 A14 纪念馆统计使用真实状态与一致键名', function (): void {
    $owner = make_family_user('v250-count-owner');
    $suffix = bin2hex(random_bytes(4));
    $memorialId = MemorialService::create([
        'full_name' => '统计测试-' . $suffix,
        'gender' => 'male',
        'birth_date' => '1930-01-01',
        'death_date' => '2000-01-01',
        'birth_place' => '',
        'death_place' => '',
        'bio' => '',
        'title' => '统计测试纪念馆-' . $suffix,
        'summary' => '',
        'visibility' => 'private',
        'slug' => 'v250-count-' . $suffix,
    ], (int) $owner['id']);
    Db::update('memorials', ['status' => 'active', 'verification_status' => 'verified'], 'id = ?', [$memorialId]);

    $mediaIds = [];
    $articleIds = [];
    try {
        foreach ([1, 2] as $i) {
            $mediaIds[] = Media::create($memorialId, (int) $owner['id'], [
                'disk_path' => 'media/v250-count-photo-' . $i . '-' . $suffix . '.jpg',
                'original_name' => '统计照片-' . $i . '.jpg',
                'mime' => 'image/jpeg',
                'size_bytes' => 1024,
            ], 'photo', 'visitors', '统计照片-' . $i);
        }
        $mediaIds[] = Media::create($memorialId, (int) $owner['id'], [
            'disk_path' => 'media/v250-count-video-' . $suffix . '.mp4',
            'original_name' => '统计视频.mp4',
            'mime' => 'video/mp4',
            'size_bytes' => 2048,
        ], 'video', 'visitors', '统计视频');
        $hiddenId = Media::create($memorialId, (int) $owner['id'], [
            'disk_path' => 'media/v250-count-hidden-' . $suffix . '.jpg',
            'original_name' => '隐藏照片.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => 1024,
        ], 'photo', 'visitors', '隐藏照片');
        Media::hide($hiddenId);
        $mediaIds[] = $hiddenId;

        foreach ([1, 2] as $i) {
            $articleIds[] = Article::create($memorialId, [
                'title' => '已发布文章-' . $i,
                'content' => '内容',
                'author_name' => '',
                'status' => 'published',
            ], (int) $owner['id']);
        }
        $articleIds[] = Article::create($memorialId, [
            'title' => '草稿文章',
            'content' => '内容',
            'author_name' => '',
            'status' => 'draft',
        ], (int) $owner['id']);

        $counts = Memorial::counts($memorialId);
        check(($counts['photos'] ?? null) === 2, '照片统计应为 2，实际 ' . var_export($counts['photos'] ?? null, true));
        check(($counts['videos'] ?? null) === 1, '视频统计应为 1');
        check(array_key_exists('audios', $counts) && array_key_exists('documents', $counts), '统计应包含音频与文献键');
        check(($counts['media'] ?? null) === 3, '有效媒体总数应为 3（隐藏媒体不计）');
        check(($counts['articles'] ?? null) === 2, '文章统计应只计 published');
    } finally {
        foreach ($articleIds as $id) {
            Db::query('DELETE FROM articles WHERE id = ?', [$id]);
        }
        foreach ($mediaIds as $id) {
            Db::query('DELETE FROM media WHERE id = ?', [$id]);
        }
        $deceasedId = (int) Db::value('SELECT deceased_id FROM memorials WHERE id = ?', [$memorialId]);
        Db::query('DELETE FROM memorials WHERE id = ?', [$memorialId]);
        Db::query('DELETE FROM deceased WHERE id = ?', [$deceasedId]);
        Policy::clearCache();
    }
});
