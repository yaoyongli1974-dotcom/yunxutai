<?php
declare(strict_types=1);

/**
 * v3.2.0 Phase 2.1.2：COS Multipart 业务上传闭环（本地 Fake S3 + 真实 Web/API 调用）。
 *
 * 覆盖认证、租户隔离、分片、进度、SHA-256、正式档案登记幂等、Abort、普通上传兼容。
 * 真实 COS 不在本测试中；Provider 状态保持未验证。
 */

use App\Core\Db;
use App\Models\User;
use App\Services\FamilyService;

if (!function_exists('v3212Setup')) {
    /** @return array<string,mixed> */
    function v3212Setup(string $label): array
    {
        $ownerEmail = 'mpbiz-' . bin2hex(random_bytes(5)) . '@example.test';
        $outsiderEmail = 'mpbiz-out-' . bin2hex(random_bytes(5)) . '@example.test';
        $ownerId = User::create($ownerEmail, 'TestPass@123', 'MPbiz Owner');
        User::create($outsiderEmail, 'TestPass@123', 'MPbiz Outsider');
        $familyId = FamilyService::create(
            ['id' => $ownerId],
            'MPbiz ' . $label,
            'mpbiz-' . $label . '-' . bin2hex(random_bytes(4)),
            ['privacy' => 'private']
        );
        check($familyId > 0, '创建业务家族失败');
        $archiveId = Db::insert('archives', [
            'family_id' => $familyId,
            'title' => 'MPbiz archive ' . $label,
            'archive_type' => 'document',
            'privacy' => 'family',
            'status' => 'active',
            'created_by' => $ownerId,
        ]);
        $backend = v321Backend('mpbiz-' . $label);
        return [
            'family_id' => $familyId, 'archive_id' => $archiveId,
            'owner' => ['email' => $ownerEmail, 'password' => 'TestPass@123'],
            'outsider' => ['email' => $outsiderEmail, 'password' => 'TestPass@123'],
            'backend' => $backend,
        ];
    }

    /** @param array{email:string,password:string} $account */
    function v3212Token(array $account): string
    {
        $login = api('POST', '/api/v1/auth/token', ['email' => $account['email'], 'password' => $account['password']]);
        check($login['status'] === 200, '登录失败：' . $login['status'] . ' ' . $login['raw']);
        $token = api_token_of($login);
        check($token !== '', '应返回 Bearer token');
        return $token;
    }

    /** 直接 curl 发送二进制分片（Harness api() 仅支持 JSON），返回解析后的 JSON 与状态码。 */
    function v3212Raw(string $method, string $path, string $body, string $token, array $headers = ['Content-Type: application/octet-stream']): array
    {
        global $baseUrl;
        $headerFile = sys_get_temp_dir() . '/jingsi-test-headers-mpbiz-' . getmypid() . '.txt';
        $tmpBody = tempnam(sys_get_temp_dir(), 'mpbiz-part');
        check($tmpBody !== false, '无法创建分片临时文件');
        file_put_contents($tmpBody, $body);
        $command = [
            'curl', '-sS', '--max-time', '25', '-X', $method,
            '-D', $headerFile,
            '-w', "\n__STATUS__%{http_code}",
            '-H', 'Authorization: Bearer ' . $token,
            '-H', 'Accept: application/json',
            '--data-binary', '@' . $tmpBody,
        ];
        foreach ($headers as $header) {
            $command[] = '-H';
            $command[] = $header;
        }
        $command[] = $baseUrl . $path;
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes);
        check(is_resource($process), '无法启动 curl');
        $raw = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        @unlink($tmpBody);
        check($err === '', 'curl 错误：' . $err);
        check(preg_match('/__STATUS__(\d+)\s*$/', $raw, $m) === 1, '缺少 HTTP 状态：' . $raw);
        $jsonBody = preg_replace('/\n__STATUS__\d+\s*$/', '', $raw) ?? '';
        $data = json_decode($jsonBody, true);
        return ['status' => (int) $m[1], 'data' => is_array($data) ? $data : [], 'raw' => $raw];
    }

    /**
     * @param array{token:string,upload_key:string,parts:array<int,string>} $u
     */
    function v3212SendParts(array $u): void
    {
        foreach ($u['parts'] as $number => $payload) {
            $res = v3212Raw('POST', '/api/v1/uploads/multipart/' . $u['upload_key'] . '/part/' . $number, $payload, $u['token']);
            check($res['status'] === 200, '分片 ' . $number . ' 失败：' . $res['status'] . ' ' . $res['raw']);
        }
    }
}

test('v3.2 Phase 2.1.2 API：创建、分片、进度、完成、SHA-256、登记与幂等重放', function (): void {
    $ctx = v3212Setup('api-happy');
    try {
        $token = v3212Token($ctx['owner']);
        $part = str_repeat('MP', 524288); // 1 MiB
        $content = "%PDF-1.4\n% phase212 api\n" . $part;
        $sha = hash('sha256', $content);
        $create = api('POST', '/api/v1/uploads/multipart', [
            'filename' => 'mpbiz-api.pdf', 'mime_type' => 'application/pdf', 'file_size' => strlen($content),
            'expected_sha256' => $sha, 'business_type' => 'archive', 'business_id' => (string) $ctx['archive_id'],
        ], $token);
        check($create['status'] === 200 || $create['status'] === 201, '创建失败：' . $create['status'] . ' ' . $create['raw']);
        $key = (string) ($create['data']['data']['upload_key'] ?? '');
        check(preg_match('/^[0-9a-f]{64}$/', $key) === 1, 'upload_key 应为不可猜测的 64 位十六进制');
        // 单分片上传必须提交与 total_size 完全一致的分片内容。
        $u = ['token' => $token, 'upload_key' => $key, 'parts' => [1 => $content], 'size' => strlen($content)];

        $status = api('GET', '/api/v1/uploads/multipart/' . $key, null, $token);
        check($status['status'] === 200 && ($status['data']['data']['state'] ?? '') === 'UPLOADING', '进度状态错误：' . $status['raw']);
        $before = api('GET', '/api/v1/uploads/multipart/' . $key . '/parts', null, $token);
        check($before['status'] === 200 && count((array) ($before['data']['data']['parts'] ?? [])) === 0, '上传前分片清单应为空');
        v3212SendParts($u);
        $progress = api('GET', '/api/v1/uploads/multipart/' . $key, null, $token);
        check((int) ($progress['data']['data']['uploaded_bytes'] ?? 0) === $u['size'], '进度应为实际成功字节数：' . $progress['raw']);
        $after = api('GET', '/api/v1/uploads/multipart/' . $key . '/parts', null, $token);
        check(count((array) ($after['data']['data']['parts'] ?? [])) === 1, '服务端分片清单应有 1 项');

        $complete = api('POST', '/api/v1/uploads/multipart/' . $key . '/complete', [], $token);
        check($complete['status'] === 200, '完成失败：' . $complete['status'] . ' ' . $complete['raw']);
        $payload = (array) ($complete['data']['data'] ?? []);
        check(($payload['state'] ?? '') === 'COMPLETED', '完成状态应为 COMPLETED');
        $row = Db::fetch('SELECT * FROM storage_multipart_uploads WHERE upload_key = ?', [$key]);
        check($row !== null && (int) ($row['registered_file_id'] ?? 0) > 0, '应绑定正式档案文件 ID');
        $fileId = (int) $row['registered_file_id'];
        $file = Db::fetch('SELECT * FROM archive_files WHERE id = ?', [$fileId]);
        check($file !== null && (string) ($file['sha256'] ?? '') === $sha, '文件 SHA-256 必须一致');
        $replay = api('POST', '/api/v1/uploads/multipart/' . $key . '/complete', [], $token);
        check($replay['status'] === 200 && (int) ($replay['data']['data']['file_id'] ?? 0) === $fileId, '重复 Complete 必须幂等');
        check((int) Db::value('SELECT COUNT(*) FROM archive_files WHERE id = ?', [$fileId]) === 1, '不得重复登记文件');
        $abort = api('POST', '/api/v1/uploads/multipart/' . $key . '/abort', [], $token);
        check($abort['status'] >= 400, '已完成任务不应允许 Abort 删除正式文件');
    } finally {
        v321DropBackend($ctx['backend']);
    }
});

test('v3.2 Phase 2.1.2 权限：未登录、跨租户、上传_key 猜测与无权限业务均被拒绝', function (): void {
    $ctx = v3212Setup('api-auth');
    try {
        $anon = api('POST', '/api/v1/uploads/multipart', [
            'filename' => 'x.pdf', 'mime_type' => 'application/pdf', 'file_size' => 11,
            'business_type' => 'archive', 'business_id' => (string) $ctx['archive_id'],
        ]);
        check($anon['status'] === 401, '未登录创建任务应返回 401，实际 ' . $anon['status'] . ' ' . $anon['raw']);

        $ownerToken = v3212Token($ctx['owner']);
        $outsiderToken = v3212Token($ctx['outsider']);
        $content = "%PDF-1.4\n% phase212 auth\n" . str_repeat('A', 1048576);
        $create = api('POST', '/api/v1/uploads/multipart', [
            'filename' => 'mpbiz-auth.pdf', 'mime_type' => 'application/pdf', 'file_size' => strlen($content),
            'business_type' => 'archive', 'business_id' => (string) $ctx['archive_id'],
        ], $ownerToken);
        check($create['status'] === 200, '负责人应能创建任务：' . $create['status'] . ' ' . $create['raw']);
        $key = (string) ($create['data']['data']['upload_key'] ?? '');
        check(preg_match('/^[0-9a-f]{64}$/', $key) === 1, 'upload_key 格式错误');

        // 跨租户：外部用户不能读取/写入/完成/取消他人业务任务。
        $foreignStatus = api('GET', '/api/v1/uploads/multipart/' . $key, null, $outsiderToken);
        check($foreignStatus['status'] >= 400, '跨租户查询任务必须被拒绝，实际 ' . $foreignStatus['status']);
        $foreignPart = v3212Raw('POST', '/api/v1/uploads/multipart/' . $key . '/part/1', str_repeat('A', 1048576), $outsiderToken);
        check($foreignPart['status'] >= 400, '跨租户上传分片必须被拒绝，实际 ' . $foreignPart['status']);
        $foreignComplete = api('POST', '/api/v1/uploads/multipart/' . $key . '/complete', [], $outsiderToken);
        check($foreignComplete['status'] >= 400, '跨租户完成任务必须被拒绝，实际 ' . $foreignComplete['status']);
        $foreignAbort = api('POST', '/api/v1/uploads/multipart/' . $key . '/abort', [], $outsiderToken);
        check($foreignAbort['status'] >= 400, '跨租户取消任务必须被拒绝，实际 ' . $foreignAbort['status']);

        // 不可猜测 key 也不能代替权限校验。
        $guessed = api('GET', '/api/v1/uploads/multipart/' . bin2hex(random_bytes(32)), null, $outsiderToken);
        check($guessed['status'] >= 400, '猜测 upload_key 必须被拒绝');

        // 无业务记录权限：不存在/未授权 archive 不得创建任务。
        $badBusiness = api('POST', '/api/v1/uploads/multipart', [
            'filename' => 'x.pdf', 'mime_type' => 'application/pdf', 'file_size' => 11,
            'business_type' => 'archive', 'business_id' => '999999999',
        ], $outsiderToken);
        check($badBusiness['status'] >= 400, '无权限业务不得创建任务，实际 ' . $badBusiness['status']);

        // 清理未完成任务，避免残留对象。
        $ownAbort = api('POST', '/api/v1/uploads/multipart/' . $key . '/abort', [], $ownerToken);
        check($ownAbort['status'] === 200, '负责人应能取消自己的任务：' . $ownAbort['status'] . ' ' . $ownAbort['raw']);
    } finally {
        v321DropBackend($ctx['backend']);
    }
});
