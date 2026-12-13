<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Article;
use App\Models\LifeEvent;
use App\Models\Memorial;
use App\Services\MemorialService;

/**
 * v3.0 Batch A：纪念馆移动编辑 API。
 *
 * - 资料编辑复用 MemorialService::validate + updateProfile（可见性不在此改，需过核验门槛）。
 * - 生平事件 / 纪念文章复用 LifeEvent / Article 模型，与 Web ContentController 同口径。
 * - 未授权资源 404、422 带逐字段 errors。
 */

/**
 * 用 API 创建逻辑建一个私有草稿馆，返回 memorial 行。
 */
function v30_make_memorial(array $owner, string $label): array
{
    $result = MemorialService::validate([
        'full_name' => '测试者' . $label,
        'gender' => 'male',
        'visibility' => 'private',
        'slug' => 'v30-' . $label . '-' . bin2hex(random_bytes(3)),
        'declaration' => true,
    ]);
    if ($result['errors'] !== []) {
        fwrite(STDERR, 'v30_make_memorial validate failed: ' . json_encode($result['errors'], JSON_UNESCAPED_UNICODE) . "\n");
        exit(1);
    }
    $id = MemorialService::create($result['data'], (int) $owner['id']);
    $memorial = Memorial::find($id);
    if ($memorial === null) {
        fwrite(STDERR, "v30_make_memorial 创建后读取失败\n");
        exit(1);
    }
    return $memorial;
}

function v30_token(array $owner): string
{
    return v29_api_login((string) $owner['email'], 'FamilyTest@123');
}

test('v3.0 A-1 馆主可编辑纪念馆资料', function (): void {
    $owner = make_family_user('v30-a1-edit');
    $memorial = v30_make_memorial($owner, 'a1');
    $token = v30_token($owner);

    $res = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/edit', [
        'full_name' => '更新姓名',
        'gender' => 'female',
        'birth_date' => '1920-01-02',
        'death_date' => '2000-03-04',
        'title' => '更新纪念馆名',
        'summary' => '一句话',
        'visibility' => 'private',
        'slug' => (string) $memorial['slug'],
    ], $token);
    check($res['status'] === 200, '馆主编辑资料应 200，实际 ' . $res['status']);

    $saved = Memorial::find((int) $memorial['id']);
    check($saved['title'] === '更新纪念馆名', '标题应更新');
    check($saved['summary'] === '一句话', '引言应更新');
    check($saved['full_name'] === '更新姓名', '逝者姓名应更新');
});

test('v3.0 A-1 编辑资料校验失败返回 422 字段错误', function (): void {
    $owner = make_family_user('v30-a1-bad');
    $memorial = v30_make_memorial($owner, 'a1bad');
    $token = v30_token($owner);

    $res = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/edit', [
        'full_name' => '',
        'gender' => 'unknown',
        'slug' => (string) $memorial['slug'],
    ], $token);
    check($res['status'] === 422, '缺姓名应 422，实际 ' . $res['status']);
    check(isset($res['data']['error']['fields']['full_name']), '应带 full_name 字段错误');
});

test('v3.0 A-1 非成员无法编辑（404）', function (): void {
    $owner = make_family_user('v30-a1-own');
    $stranger = make_family_user('v30-a1-str');
    $memorial = v30_make_memorial($owner, 'a1noperm');
    $token = v30_token($stranger);

    $res = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/edit', [
        'full_name' => '越权',
        'gender' => 'unknown',
        'slug' => (string) $memorial['slug'],
    ], $token);
    check($res['status'] === 404, '非成员编辑应 404，实际 ' . $res['status']);
});

test('v3.0 A-2 生平事件增删改', function (): void {
    $owner = make_family_user('v30-a2-life');
    $memorial = v30_make_memorial($owner, 'a2');
    $token = v30_token($owner);

    // 增
    $create = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/life-events', [
        'title' => '出生',
        'event_date' => '1920-05-06',
        'description' => '于杭州',
        'location' => '杭州',
    ], $token);
    check($create['status'] === 201, '新增生平事件应 201，实际 ' . $create['status']);
    $eventId = (int) ($create['data']['data']['id'] ?? 0);
    check($eventId > 0, '应返回事件 id');

    // 改
    $upd = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/life-events/' . $eventId . '/edit', [
        'title' => '改名',
        'event_date' => '1920-05-06',
    ], $token);
    check($upd['status'] === 200, '更新生平事件应 200，实际 ' . $upd['status']);
    $ev = LifeEvent::find($eventId);
    check($ev['title'] === '改名', '生平事件标题应更新');

    // 列
    $list = api('GET', '/api/v1/manage/memorials/' . $memorial['id'] . '/life', null, $token);
    check($list['status'] === 200, '生平列表应 200');
    check(count($list['data']['data']['items'] ?? []) === 1, '应列出 1 条生平事件');

    // 删
    $del = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/life-events/' . $eventId . '/delete', [], $token);
    check($del['status'] === 200, '删除生平事件应 200，实际 ' . $del['status']);
    check(LifeEvent::find($eventId) === null, '生平事件应已删除');
});

test('v3.0 A-3 纪念文章发布/草稿闭环', function (): void {
    $owner = make_family_user('v30-a3-art');
    $memorial = v30_make_memorial($owner, 'a3');
    $token = v30_token($owner);

    $body = '这是一段足够长的纪念文章正文内容，用于验证小程序端发布与草稿闭环。';

    // 草稿
    $draft = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/articles', [
        'title' => '草稿标题',
        'author_name' => '作者甲',
        'content' => $body,
        'action' => 'draft',
    ], $token);
    check($draft['status'] === 201, '新建草稿应 201，实际 ' . $draft['status']);
    $articleId = (int) ($draft['data']['data']['id'] ?? 0);
    check(Article::find($articleId)['status'] === 'draft', '应为草稿状态');

    // 改 → 发布
    $pub = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/articles/' . $articleId . '/edit', [
        'title' => '发布标题',
        'author_name' => '作者甲',
        'content' => $body,
        'action' => 'publish',
    ], $token);
    check($pub['status'] === 200, '发布文章应 200，实际 ' . $pub['status']);
    check(in_array(Article::find($articleId)['status'], ['published', 'pending'], true), '文章应为发布/待审状态');

    // 列
    $list = api('GET', '/api/v1/manage/memorials/' . $memorial['id'] . '/articles', null, $token);
    check($list['status'] === 200, '文章列表应 200');
    check(count($list['data']['data']['items'] ?? []) === 1, '应列出 1 篇文章');

    // 删
    $del = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/articles/' . $articleId . '/delete', [], $token);
    check($del['status'] === 200, '删除文章应 200，实际 ' . $del['status']);
    check(Article::find($articleId) === null, '文章应已删除');
});

test('v3.0 A-3 文章正文过短返回 422', function (): void {
    $owner = make_family_user('v30-a3-short');
    $memorial = v30_make_memorial($owner, 'a3s');
    $token = v30_token($owner);

    $res = api('POST', '/api/v1/manage/memorials/' . $memorial['id'] . '/articles', [
        'title' => '短文',
        'content' => '太短',
        'action' => 'publish',
    ], $token);
    check($res['status'] === 422, '正文过短应 422，实际 ' . $res['status']);
    check(isset($res['data']['error']['fields']['content']), '应带 content 字段错误');
});
