<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\ArchiveService;

/**
 * v3.0.0 Batch B · 档案移动维护。
 *
 * 覆盖：
 * - B-1 移动端提交删除申请（status → delete_requested）；
 * - B-2 版本历史 + 回滚（生成新版本并还原字段）；
 * - B-3 添加标签、关联人物；
 * - B-4 批量操作（归档 / 恢复 / 打标签，逐条计数并跳过无权项）；
 * - B-5 非成员请求版本/回滚被拒（404）。
 *
 * 复用 Batch 1 的 v29_make_family / v29_make_archive 与 Batch 6 的 v29_api_login 助手。
 */

test('v3.0 B-1 移动端提交删除申请', function (): void {
    $owner = make_family_user('v30-b1-del');
    $familyId = v29_make_family($owner, 'b1del');
    $archiveId = v29_make_archive($owner, $familyId, '待删档案', 'family');

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    check($token !== '', '应获取 API token');

    $res = api('POST', '/api/v1/archives/' . $archiveId . '/delete-request', [], $token);
    check($res['status'] === 200, '提交删除申请应返回 200');

    $status = Db::value('SELECT status FROM archives WHERE id = ?', [$archiveId]);
    check((string) $status === 'delete_requested', '状态应为 delete_requested，实际 ' . (string) $status);
});

test('v3.0 B-2 版本历史与回滚', function (): void {
    $owner = make_family_user('v30-b2-roll');
    $familyId = v29_make_family($owner, 'b2roll');
    $archiveId = v29_make_archive($owner, $familyId, '原始标题', 'family');
    // 编辑一次 → 生成 v2 快照（旧值：原始标题）。
    ArchiveService::update($owner, $archiveId, ['title' => '修改后标题', 'description' => '新描述']);

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('GET', '/api/v1/archives/' . $archiveId . '/versions', null, $token);
    check($res['status'] === 200, '版本列表应返回 200');
    $versions = $res['data']['data']['versions'] ?? [];
    check(count($versions) >= 1, '回滚前应至少有 1 个历史版本，实际 ' . count($versions));

    $rollback = api('POST', '/api/v1/archives/' . $archiveId . '/rollback', ['version' => 1], $token);
    check($rollback['status'] === 200, '回滚应返回 200');
    $title = Db::value('SELECT title FROM archives WHERE id = ?', [$archiveId]);
    check((string) $title === '原始标题', '回滚后标题应还原为原始标题，实际 ' . (string) $title);
});

test('v3.0 B-3 添加标签与关联人物', function (): void {
    $owner = make_family_user('v30-b3-tag');
    $familyId = v29_make_family($owner, 'b3tag');
    $archiveId = v29_make_archive($owner, $familyId, '可打标签档案', 'family');
    $personId = v29_make_person($owner, $familyId, '关联人物', 'family', 1, 'verified');

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');

    $tagRes = api('POST', '/api/v1/archives/' . $archiveId . '/tags', ['name' => '家书'], $token);
    check($tagRes['status'] === 200, '添加标签应返回 200');
    $tagCount = (int) Db::value(
        'SELECT COUNT(*) FROM archive_tag_links l JOIN archive_tags t ON t.id = l.tag_id WHERE l.archive_id = ? AND t.name = ?',
        [$archiveId, '家书']
    );
    check($tagCount >= 1, '档案应存在「家书」标签');

    $personRes = api('POST', '/api/v1/archives/' . $archiveId . '/persons', [
        'person_id' => $personId, 'relation_type' => 'subject',
    ], $token);
    check($personRes['status'] === 200, '关联人物应返回 200');
    $linkCount = (int) Db::value('SELECT COUNT(*) FROM archive_person_links WHERE archive_id = ? AND person_id = ?', [$archiveId, $personId]);
    check($linkCount >= 1, '档案应关联到该人物');
});

test('v3.0 B-4 批量归档并跳过无权档案', function (): void {
    $owner = make_family_user('v30-b4-bulk');
    $familyId = v29_make_family($owner, 'b4bulk');
    $a1 = v29_make_archive($owner, $familyId, '批量一', 'family');
    $a2 = v29_make_archive($owner, $familyId, '批量二', 'family');

    // 另一位用户家族的档案（应被跳过）。
    $other = make_family_user('v30-b4-other');
    $otherFamily = v29_make_family($other, 'b4other');
    $foreign = v29_make_archive($other, $otherFamily, '外部档案', 'family');

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    $res = api('POST', '/api/v1/families/' . $familyId . '/archives/bulk', [
        'action' => 'archive',
        'ids' => [$a1, $a2, $foreign],
    ], $token);
    check($res['status'] === 200, '批量操作应返回 200');
    $done = (int) ($res['data']['data']['done'] ?? -1);
    $skipped = (int) ($res['data']['data']['skipped'] ?? -1);
    check($done === 2, '应完成 2 条，实际 ' . $done);
    check($skipped === 1, '应跳过 1 条（外部档案），实际 ' . $skipped);

    $s1 = Db::value('SELECT status FROM archives WHERE id = ?', [$a1]);
    $s2 = Db::value('SELECT status FROM archives WHERE id = ?', [$a2]);
    $sf = Db::value('SELECT status FROM archives WHERE id = ?', [$foreign]);
    check((string) $s1 === 'archived', '档案一应已归档，实际 ' . (string) $s1);
    check((string) $s2 === 'archived', '档案二应已归档，实际 ' . (string) $s2);
    check((string) $sf === 'active', '外部档案不应被归档，实际 ' . (string) $sf);
});

test('v3.0 B-5 非成员请求版本被拒 404', function (): void {
    $owner = make_family_user('v30-b5-owner');
    $familyId = v29_make_family($owner, 'b5own');
    $archiveId = v29_make_archive($owner, $familyId, '私密档案', 'private');

    $stranger = make_family_user('v30-b5-stranger');
    $token = v29_api_login((string) $stranger['email'], 'FamilyTest@123');
    $res = api('GET', '/api/v1/archives/' . $archiveId . '/versions', null, $token);
    check($res['status'] === 404, '非成员请求版本应 404，实际 ' . $res['status']);
});

test('v3.0 B-6 签名直传：签发令牌后上传并写入档案文件', function (): void {
    global $baseUrl;

    $owner = make_family_user('v30-b6-upload');
    $familyId = v29_make_family($owner, 'b6up');
    $archiveId = v29_make_archive($owner, $familyId, '可上传档案', 'family');

    $token = v29_api_login((string) $owner['email'], 'FamilyTest@123');
    check($token !== '', '应获取 API token');

    // 2) 构造临时 PNG 并 multipart 上传（Bearer）。文本类型不在白名单，用 1x1 PNG。
    $tmp = sys_get_temp_dir() . '/v30-b6-' . bin2hex(random_bytes(4)) . '.png';
    $content = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        true
    );
    file_put_contents($tmp, $content);

    // 1) 签发令牌（JSON），须与实际字节数一致（容量预留幂等键校验）。
    $tokenRes = api('POST', '/api/v1/archives/' . $archiveId . '/upload-token', ['size' => strlen($content)], $token);
    check($tokenRes['status'] === 200, '签发上传令牌应返回 200');
    $uploadKey = (string) ($tokenRes['data']['data']['upload_key'] ?? '');
    check($uploadKey !== '', '应返回 upload_key');

    $cmd = ['curl', '-sS', '--max-time', '25', '-H', 'Accept: application/json',
        '-H', 'Authorization: Bearer ' . $token,
        '-F', 'file=@' . $tmp,
        '-F', 'upload_key=' . $uploadKey,
        '-w', '\n__STATUS__%{http_code}',
    ];
    $cmd[] = $baseUrl . '/api/v1/archives/' . $archiveId . '/files';
    $out = []; $code = 0;
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $code);
    $raw = implode("\n", $out);
    preg_match('/__STATUS__(\d+)\s*$/', $raw, $m);
    $status = (int) ($m[1] ?? 0);
    check($status === 201, '上传应返回 201，实际 ' . $status . ' ' . $raw);

    // 3) 档案应已有 1 个文件。
    $fileCount = (int) Db::value('SELECT COUNT(*) FROM archive_files WHERE archive_id = ? AND deletion_status = ?', [$archiveId, 'active']);
    check($fileCount === 1, '档案应有 1 个文件，实际 ' . $fileCount);
    $mime = (string) Db::value('SELECT mime_type FROM archive_files WHERE archive_id = ? AND deletion_status = ? LIMIT 1', [$archiveId, 'active']);
    check($mime === 'image/png', 'MIME 应为 image/png，实际 ' . $mime);

    @unlink($tmp);
});
