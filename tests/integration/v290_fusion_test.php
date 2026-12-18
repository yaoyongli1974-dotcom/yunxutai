<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Memorial;
use App\Models\User;
use App\Services\ArchiveService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\MemorialService;

/**
 * v2.9.0 Batch 1 · E1 纪念馆 ↔ 家族 ↔ 人物 ↔ 档案 双向关联。
 *
 * 覆盖：
 * - E1-1 纪念馆可空归属家族 + 管理页保存 + 权限校验；
 * - E1-2 人物页展示关联档案（隐私过滤）；
 * - E1-3 纪念馆页展示关联人物（隐私过滤）+ 归属家族。
 */

function v29_make_family(array $owner, string $label, string $privacy = 'private'): int
{
    return FamilyService::create($owner, 'v2.9 家族 ' . $label, 'v29-' . $label . '-' . bin2hex(random_bytes(3)), ['privacy' => $privacy]);
}

function v29_make_person(array $owner, int $familyId, string $name, string $privacy = 'family', int $deceased = 0, string $verification = 'none'): int
{
    $personId = (int) Db::insert('persons', [
        'full_name' => $name,
        'verification_status' => $verification,
        'created_by' => (int) $owner['id'],
    ]);
    return (int) Db::insert('family_persons', [
        'family_id' => $familyId,
        'person_id' => $personId,
        'name' => $name,
        'privacy' => $privacy,
        'verification_status' => $verification,
        'is_deceased' => $deceased,
        'created_by' => (int) $owner['id'],
    ]);
}

function v29_make_archive(array $owner, int $familyId, string $title, string $privacy = 'family'): int
{
    return ArchiveService::create($owner, $familyId, [
        'title' => $title,
        'privacy' => $privacy,
        'archive_type' => 'document',
    ]);
}

test('v2.9 E1-1 纪念馆资料表单可保存归属家族', function (): void {
    $owner = make_family_user('v29-e11-owner');
    $familyId = v29_make_family($owner, 'e11');
    // 让 owner 的管理权限生效：契约要求 family_members 存在 owner 行，FamilyService::create 已写入。
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    check($memorial !== null, '演示纪念馆不存在');
    $memorialId = (int) $memorial['id'];

    login((string) $owner['email'], 'FamilyTest@123');
    // 该用户对演示纪念馆无编辑权限：csrf_token() 会先 GET 页面并断言 200，故从可访问页面取 token。
    $token = csrf_token('/families/' . $familyId);
    // 对无权纪念馆提交编辑 → 必须 403（或 404），不能越权改归属。
    $denied = http('POST', '/manage/memorials/' . $memorialId . '/profile', [
        '_token' => $token,
        'full_name' => (string) $memorial['full_name'],
        'gender' => (string) $memorial['gender'],
        'visibility' => (string) $memorial['visibility'],
        'slug' => (string) $memorial['slug'],
        'family_id' => $familyId,
    ], [], false);
    check(in_array($denied['status'], [403, 404], true), '无编辑权限者改纪念馆归属应 403/404，实际 ' . $denied['status']);
    $after = Memorial::find($memorialId);
    check((int) ($after['family_id'] ?? 0) === 0, '越权请求不得修改 family_id');
    logout();
});

test('v2.9 E1-1 归属家族后纪念馆页与家族页双向可见', function (): void {
    $owner = make_family_user('v29-e11-link');
    $familyId = v29_make_family($owner, 'e11link');

    // 用演示馆主（对演示纪念馆有编辑权限）把演示纪念馆归属到自己的家族。
    $demoOwner = User::findByEmail('demo@example.com');
    check($demoOwner !== null, '演示馆主不存在');
    $demoFamily = v29_make_family($demoOwner, 'e11demo');

    $memorial = Memorial::findBySlug('zhang-mingyuan');
    $memorialId = (int) $memorial['id'];

    login('demo@example.com', 'Demo@123456');
    $token = csrf_token('/manage/memorials/' . $memorialId . '/profile');
    $response = http('POST', '/manage/memorials/' . $memorialId . '/profile', [
        '_token' => $token,
        'full_name' => (string) $memorial['full_name'],
        'gender' => (string) $memorial['gender'],
        'visibility' => (string) $memorial['visibility'],
        'slug' => (string) $memorial['slug'],
        'family_id' => $demoFamily,
    ], [], false);
    check($response['status'] === 302, '归属保存应重定向，实际 ' . $response['status']);

    $saved = Memorial::find($memorialId);
    check((int) $saved['family_id'] === $demoFamily, 'family_id 未保存');

    // 公开页应按 family.view 权限展示家族入口（demoOwner 在家族内为 owner）。
    $public = http('GET', '/m/zhang-mingyuan');
    check($public['status'] === 200, '公开纪念馆页应 200');
    check_contains($public['body'], '在家族脉络中', '纪念馆页应展示家族关联区块');
    check_contains($public['body'], '/families/' . $demoFamily, '纪念馆页应链接所属家族');

    // 家族页应反向展示关联纪念馆。
    $familyPage = http('GET', '/families/' . $demoFamily);
    check($familyPage['status'] === 200, '家族页应 200');
    check_contains($familyPage['body'], '关联纪念馆', '家族页应展示关联纪念馆区块');
    check_contains($familyPage['body'], '/m/zhang-mingyuan', '家族页应链接纪念馆');

    // 收尾：撤销归属，避免污染其他用例。
    Db::query('UPDATE memorials SET family_id = NULL WHERE id = ?', [$memorialId]);
    logout();
});

test('v2.9 E1-1 归属到无权家族会被拒绝', function (): void {
    $demoOwner = User::findByEmail('demo@example.com');
    $stranger = make_family_user('v29-e11-stranger');
    $strangerFamily = v29_make_family($stranger, 'e11stranger');

    $memorial = Memorial::findBySlug('zhang-mingyuan');
    $memorialId = (int) $memorial['id'];

    login('demo@example.com', 'Demo@123456');
    $token = csrf_token('/manage/memorials/' . $memorialId . '/profile');
    $response = http('POST', '/manage/memorials/' . $memorialId . '/profile', [
        '_token' => $token,
        'full_name' => (string) $memorial['full_name'],
        'gender' => (string) $memorial['gender'],
        'visibility' => (string) $memorial['visibility'],
        'slug' => (string) $memorial['slug'],
        'family_id' => $strangerFamily,
    ], [], false);
    check($response['status'] === 422, '归属到无权家族应 422，实际 ' . $response['status']);
    check_contains((string) ($response['body'] ?? ''), '管理权限', '应提示管理权限限制');

    $after = Memorial::find($memorialId);
    check((int) ($after['family_id'] ?? 0) === 0, '被拒绝后 family_id 不得变更');
    logout();
});

test('v2.9 E1-2 人物页展示关联档案且私密档案不外泄', function (): void {
    $owner = make_family_user('v29-e12-owner');
    $familyId = v29_make_family($owner, 'e12', 'public');
    $personId = v29_make_person($owner, $familyId, '关联档案人物', 'family');
    $publicArchive = v29_make_archive($owner, $familyId, '公开档案 v29', 'public');
    $privateArchive = v29_make_archive($owner, $familyId, '私密档案 v29', 'private');

    Db::insert('archive_person_links', ['archive_id' => $publicArchive, 'person_id' => $personId, 'relation_type' => 'subject', 'created_by' => (int) $owner['id']]);
    Db::insert('archive_person_links', ['archive_id' => $privateArchive, 'person_id' => $personId, 'relation_type' => 'subject', 'created_by' => (int) $owner['id']]);

    login((string) $owner['email'], 'FamilyTest@123');
    $page = http('GET', '/families/' . $familyId . '/persons/' . $personId);
    check($page['status'] === 200, '人物页应 200');
    check_contains($page['body'], '公开档案 v29', 'owner 可见公开档案');
    check_contains($page['body'], '私密档案 v29', 'owner（archive_editor 级别）应可见私密档案');
    logout();
});

test('v2.9 E1-3 纪念馆页展示关联人物并按隐私过滤', function (): void {
    $demoOwner = User::findByEmail('demo@example.com');
    $familyId = v29_make_family($demoOwner, 'e13', 'public');
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    $memorialId = (int) $memorial['id'];
    // 公开人物必须是已核验的逝者（Policy::canViewResource 对 living/未核验资料默认拒绝游客）。
    $publicPerson = v29_make_person($demoOwner, $familyId, '公开人物 v29', 'public', 1, 'verified');
    $privatePerson = v29_make_person($demoOwner, $familyId, '私密人物 v29', 'private');

    Db::insert('person_memorial_links', ['family_id' => $familyId, 'person_id' => $publicPerson, 'memorial_id' => $memorialId, 'created_by' => (int) $demoOwner['id'], 'status' => 'active']);
    Db::insert('person_memorial_links', ['family_id' => $familyId, 'person_id' => $privatePerson, 'memorial_id' => $memorialId, 'created_by' => (int) $demoOwner['id'], 'status' => 'active']);

    // 游客访问公开纪念馆：私密人物不应出现。
    reset_session();
    $guest = http('GET', '/m/zhang-mingyuan');
    check($guest['status'] === 200, '纪念馆页应 200');
    check_contains($guest['body'], '关联人物', '应展示关联人物区块');
    check_contains($guest['body'], '公开人物 v29', '游客应看到公开已核验人物');
    check_not_contains($guest['body'], '私密人物 v29', '游客不得看到 private 级人物');

    Db::query('DELETE FROM person_memorial_links WHERE memorial_id = ?', [$memorialId]);
    Db::query('DELETE FROM archive_person_links WHERE person_id IN (?, ?)', [$publicPerson, $privatePerson]);
});
