<?php
declare(strict_types=1);

/**
 * v3.2.0 Phase 2.1：COS Multipart、条件写入、统一重试、监控告警与诊断回归。
 * 仅在本地 Fake S3（tests/Support/fake-s3-router.php）上执行；真实 COS 仍需独立测试桶与凭据。
 */

use App\Core\Db;
use App\Core\ObjectStorage;
use App\Services\Alert\AlertDispatcher;
use App\Services\CosMultipartService;
use App\Services\StorageBackendService;
use App\Services\StorageOperationLog;

if (!function_exists('v321Backend')) {
    /** @return array<string,mixed> */
    function v321Backend(string $suffix): array
    {
        $endpoint = getenv('FAKE_S3_ENDPOINT') ?: 'http://127.0.0.1:8111';
        $id = StorageBackendService::save([
            'name' => 'phase21-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'provider' => 'cos',
            'endpoint' => $endpoint,
            'bucket' => 'phase21-bucket',
            'region' => 'ap-guangzhou',
            'object_prefix' => 'media',
            'addressing_style' => 'auto',
            'access_key' => 'AKIDPHASE21' . bin2hex(random_bytes(6)),
            'secret_key' => bin2hex(random_bytes(16)),
            'capacity_bytes' => null,
            'priority' => 500,
            'status' => 'active',
        ]);
        $row = StorageBackendService::find($id);
        if ($row === null) {
            throw new RuntimeException('无法创建 phase21 测试后端');
        }
        return $row;
    }

    function v321DropBackend(array $row): void
    {
        Db::query('DELETE FROM storage_backends WHERE id = ?', [(int) $row['id']]);
    }

    /** 直接返回可覆盖重试/超时参数的显式后端数组（不写 storage_backends）。 */
    function v321InlineBackend(string $suffix, int $retryLimit = 0, int $budgetMs = 1000): array
    {
        return [
            'id' => 0,
            'provider' => 'cos',
            'endpoint' => getenv('FAKE_S3_ENDPOINT') ?: 'http://127.0.0.1:8111',
            'bucket' => 'phase21-bucket',
            'region' => 'ap-guangzhou',
            'prefix' => 'media',
            'object_prefix' => 'media',
            'addressing_style' => 'auto',
            'access_key' => 'AKIDINLINE' . bin2hex(random_bytes(6)),
            'secret_key' => bin2hex(random_bytes(16)),
            'retry_limit' => $retryLimit,
            'retry_budget_ms' => $budgetMs,
            'connect_timeout' => 2,
            'read_timeout' => 10,
            'upload_timeout' => 10,
            'download_timeout' => 10,
            'head_timeout' => 10,
            'delete_timeout' => 10,
        ];
    }
}

test('v3.2 Phase 2.1 Multipart：初始化、分片上传/重传、完成校验与幂等创建', function (): void {
    $backend = v321Backend('mp-ok');
    $diskPath = 'phase21/mp-' . bin2hex(random_bytes(6)) . '.bin';
    $partSize = 1048576;
    $data = random_bytes($partSize * 2 + 1024);
    $total = strlen($data);
    $expectedSha = hash('sha256', $data);
    $tmpDir = sys_get_temp_dir() . '/yxt-mp-' . bin2hex(random_bytes(4));
    mkdir($tmpDir, 0775, true);
    $uploadKey = 'phase21-key-' . bin2hex(random_bytes(6));
    try {
        $row = CosMultipartService::create($backend, $diskPath, 'application/octet-stream', $total, [
            'upload_key' => $uploadKey,
            'part_size' => $partSize,
        ]);
        check($row['state'] === 'UPLOADING', '初始化后应为 UPLOADING，实际 ' . $row['state']);
        check((string) $row['upload_id'] !== '', '应保存 UploadId');
        $again = CosMultipartService::create($backend, $diskPath, 'application/octet-stream', $total, [
            'upload_key' => $uploadKey,
            'part_size' => $partSize,
        ]);
        check((int) $again['id'] === (int) $row['id'], '同一 upload_key 重复创建应幂等返回原任务');

        // 上传分片 1、2、3
        $slices = [substr($data, 0, $partSize), substr($data, $partSize, $partSize), substr($data, $partSize * 2)];
        foreach ($slices as $i => $slice) {
            $file = $tmpDir . '/part-' . ($i + 1);
            file_put_contents($file, $slice);
            $res = CosMultipartService::uploadPart((int) $row['id'], $i + 1, $file);
            check(($res['part']['etag'] ?? '') !== '', '分片 ' . ($i + 1) . ' 应返回 ETag');
            if ($i === 0) {
                $dup = CosMultipartService::uploadPart((int) $row['id'], 1, $file);
                check(($dup['reused'] ?? false) === true, '同一分片重复上传相同内容应复用');
            }
        }
        $parts = ObjectStorage::listMultipartParts($diskPath, (string) $row['upload_id'], $backend);
        check(count($parts['parts']) === 3, '远端分片列表应包含 3 个分片，实际 ' . count($parts['parts']));

        $done = CosMultipartService::complete((int) $row['id'], $expectedSha);
        check(($done['status'] ?? '') === 'completed', 'Complete 应成功，实际 ' . json_encode($done));
        $final = CosMultipartService::find((int) $row['id']);
        check(($final['state'] ?? '') === 'COMPLETED', '最终状态应为 COMPLETED');
        check(($final['actual_sha256'] ?? '') === $expectedSha, '应记录实际 SHA-256');
        $verify = ObjectStorage::verifyObject($diskPath, $backend);
        check(($verify['status'] ?? '') === 'verified' && ($verify['sha256'] ?? '') === $expectedSha, '完成后对象内容 SHA-256 应一致');
        $idem = CosMultipartService::complete((int) $row['id'], $expectedSha);
        check(($idem['status'] ?? '') === 'completed', '重复 Complete 应幂等返回 completed');
    } finally {
        foreach (glob($tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpDir);
        ObjectStorage::deleteObjectResult($diskPath, $backend);
        Db::query('DELETE FROM storage_multipart_uploads WHERE upload_key = ?', [$uploadKey]);
        v321DropBackend($backend);
    }
});

test('v3.2 Phase 2.1 Multipart：缺分片/大小不符拒绝、Abort 幂等与过期清理', function (): void {
    $backend = v321Backend('mp-abort');
    $diskPath = 'phase21/abort-' . bin2hex(random_bytes(6)) . '.bin';
    $partSize = 1048576;
    $data = random_bytes($partSize + 512);
    $tmp = tempnam(sys_get_temp_dir(), 'mpa');
    file_put_contents($tmp, substr($data, 0, $partSize));
    $uploadKey = 'phase21-abort-' . bin2hex(random_bytes(6));
    $uploadKey2 = 'phase21-expire-' . bin2hex(random_bytes(6));
    $diskPath2 = 'phase21/expire-' . bin2hex(random_bytes(6)) . '.bin';
    try {
        $row = CosMultipartService::create($backend, $diskPath, 'application/octet-stream', strlen($data), [
            'upload_key' => $uploadKey, 'part_size' => $partSize,
        ]);
        $res = CosMultipartService::uploadPart((int) $row['id'], 1, $tmp);
        check(($res['part']['etag'] ?? '') !== '', '第一片应上传成功');
        $missing = CosMultipartService::complete((int) $row['id']);
        check(($missing['status'] ?? '') === 'failed' && ($missing['code'] ?? '') === 'E_MULTIPART_PARTS_MISSING', '缺分片 Complete 必须失败');
        $abort = CosMultipartService::abort((int) $row['id']);
        check(($abort['status'] ?? '') === 'aborted', 'Abort 应成功');
        $abortAgain = CosMultipartService::abort((int) $row['id']);
        check(($abortAgain['status'] ?? '') === 'aborted', '重复 Abort 应幂等');
        $fresh = CosMultipartService::find((int) $row['id']);
        check(($fresh['state'] ?? '') === 'ABORTED', 'Abort 后状态应为 ABORTED');

        // 过期清理：创建后把 expires_at 改为过去
        $row2 = CosMultipartService::create($backend, $diskPath2, 'application/octet-stream', strlen($data), [
            'upload_key' => $uploadKey2, 'part_size' => $partSize,
        ]);
        CosMultipartService::uploadPart((int) $row2['id'], 1, $tmp);
        Db::update('storage_multipart_uploads', ['expires_at' => date('Y-m-d H:i:s', time() - 60)], 'id = ?', [(int) $row2['id']]);
        $cleanup = CosMultipartService::cleanupExpired(20);
        check($cleanup['expired'] >= 1, '过期 Multipart 应被清理');
        $expiredRow = CosMultipartService::find((int) $row2['id']);
        check(($expiredRow['state'] ?? '') === 'EXPIRED', '过期任务状态应为 EXPIRED');
    } finally {
        @unlink($tmp);
        Db::query('DELETE FROM storage_multipart_uploads WHERE upload_key IN (?,?)', [$uploadKey, $uploadKey2]);
        v321DropBackend($backend);
    }
});

test('v3.2 Phase 2.1 Multipart：条件写入竞争不覆盖已有对象（If-None-Match）', function (): void {
    $backend = v321Backend('mp-cond');
    $diskPath = 'phase21/cond-' . bin2hex(random_bytes(6)) . '.bin';
    $partSize = 1048576;
    $first = random_bytes($partSize);
    $second = random_bytes($partSize);
    $tmp1 = tempnam(sys_get_temp_dir(), 'mc1');
    $tmp2 = tempnam(sys_get_temp_dir(), 'mc2');
    file_put_contents($tmp1, $first);
    file_put_contents($tmp2, $second);
    $k1 = 'phase21-cond1-' . bin2hex(random_bytes(6));
    $k2 = 'phase21-cond2-' . bin2hex(random_bytes(6));
    try {
        $r1 = CosMultipartService::create($backend, $diskPath, 'application/octet-stream', $partSize, [
            'upload_key' => $k1, 'part_size' => $partSize, 'if_none_match' => true,
        ]);
        $r2 = CosMultipartService::create($backend, $diskPath, 'application/octet-stream', $partSize, [
            'upload_key' => $k2, 'part_size' => $partSize, 'if_none_match' => true,
        ]);
        CosMultipartService::uploadPart((int) $r1['id'], 1, $tmp1);
        CosMultipartService::uploadPart((int) $r2['id'], 1, $tmp2);
        $c1 = CosMultipartService::complete((int) $r1['id'], hash('sha256', $first));
        check(($c1['status'] ?? '') === 'completed', '第一个条件上传应成功');
        $c2 = CosMultipartService::complete((int) $r2['id'], hash('sha256', $second));
        check(($c2['status'] ?? '') === 'failed' && ($c2['code'] ?? '') === 'E_OBJECT_ALREADY_EXISTS', '第二个条件上传必须被拒绝，实际 ' . json_encode($c2));
        $verify = ObjectStorage::verifyObject($diskPath, $backend);
        check(($verify['sha256'] ?? '') === hash('sha256', $first), '被拒绝的写入不得覆盖已有对象');
    } finally {
        @unlink($tmp1);
        @unlink($tmp2);
        ObjectStorage::deleteObjectResult($diskPath, $backend);
        Db::query('DELETE FROM storage_multipart_uploads WHERE upload_key IN (?,?)', [$k1, $k2]);
        v321DropBackend($backend);
    }
});

test('v3.2 Phase 2.1 条件写入：PUT create-only 拒绝覆盖，默认 replace 允许覆盖', function (): void {
    $backend = v321InlineBackend('put-cond');
    $key = 'phase21/putcond-' . bin2hex(random_bytes(6)) . '.bin';
    $f1 = tempnam(sys_get_temp_dir(), 'pc1');
    $f2 = tempnam(sys_get_temp_dir(), 'pc2');
    file_put_contents($f1, 'first-content');
    file_put_contents($f2, 'second-content');
    try {
        ObjectStorage::putObject($key, $f1, 'application/octet-stream', $backend, ['if_none_match' => true]);
        $blocked = false;
        try {
            ObjectStorage::putObject($key, $f2, 'application/octet-stream', $backend, ['if_none_match' => true]);
        } catch (RuntimeException $e) {
            $blocked = str_contains($e->getMessage(), 'E_OBJECT_ALREADY_EXISTS');
        }
        check($blocked, '已存在对象时 create-only 必须被拒绝');
        $get = ObjectStorage::getObjectResult($key, $backend);
        check(($get['sha256'] ?? '') === hash('sha256', 'first-content'), '被拒绝的写入不得改变对象内容');
        ObjectStorage::putObject($key, $f2, 'application/octet-stream', $backend);
        $get2 = ObjectStorage::getObjectResult($key, $backend);
        check(($get2['sha256'] ?? '') === hash('sha256', 'second-content'), '默认 replace-allowed 应可覆盖');
    } finally {
        @unlink($f1);
        @unlink($f2);
        ObjectStorage::deleteObjectResult($key, $backend);
    }
});

test('v3.2 Phase 2.1 重试：HEAD/GET/DELETE 可重试错误重试成功，403 不重试，达到上限停止', function (): void {
    $backend = v321InlineBackend('retry', 2, 2000);
    $keyHead = 'phase21/retry/__fake_transient_head_1__/a.bin';
    $keyGet = 'phase21/retry/__fake_transient_get_1__/b.bin';
    $keyDel = 'phase21/retry/__fake_delete_lost_once__/c.bin';
    $key403 = 'phase21/retry/__fake_403__/d.bin';
    $keyFail = 'phase21/retry/__fake_transient_head_99__/e.bin';
    $tmp = tempnam(sys_get_temp_dir(), 'rt');
    file_put_contents($tmp, 'retry-payload');
    try {
        ObjectStorage::putObject($keyHead, $tmp, 'application/octet-stream', $backend);
        $head = ObjectStorage::headObject($keyHead, $backend);
        check(($head['status'] ?? '') === 'exists' && ($head['retries'] ?? -1) === 1, 'HEAD 首次 5xx 后应重试成功且 retries=1，实际 ' . json_encode($head));

        ObjectStorage::putObject($keyGet, $tmp, 'application/octet-stream', $backend);
        $get = ObjectStorage::getObjectResult($keyGet, $backend);
        check(($get['status'] ?? '') === 'verified' && ($get['retries'] ?? -1) === 1, 'GET 首次 5xx 后应重试成功且 retries=1');

        ObjectStorage::putObject($keyDel, $tmp, 'application/octet-stream', $backend);
        $del = ObjectStorage::deleteObjectResult($keyDel, $backend);
        check(in_array($del['status'] ?? '', ['not_found', 'deleted'], true) && ($del['retries'] ?? -1) === 1, 'DELETE 响应丢失后重试应幂等完成，实际 ' . json_encode($del));
        $after = ObjectStorage::headObject($keyDel, $backend);
        check(($after['status'] ?? '') === 'missing', '重试删除后对象应不存在');

        $forbidden = ObjectStorage::headObject($key403, $backend);
        check(($forbidden['status'] ?? '') === 'failed' && (int) ($forbidden['http_code'] ?? 0) === 403 && ($forbidden['retries'] ?? -1) === 0, '403 不得重试，实际 ' . json_encode($forbidden));

        $failed = ObjectStorage::headObject($keyFail, $backend);
        check(($failed['status'] ?? '') === 'failed' && ($failed['retries'] ?? -1) === 2, '持续 5xx 应达到最大重试次数 2，实际 ' . json_encode($failed));
    } finally {
        @unlink($tmp);
    }
});

test('v3.2 Phase 2.1 重试：PUT 首次 5xx 后重试成功，超限失败', function (): void {
    $backend = v321InlineBackend('retry-put', 1, 2000);
    $key = 'phase21/retry/__fake_transient_put_1__/p.bin';
    $tmp = tempnam(sys_get_temp_dir(), 'rtp');
    file_put_contents($tmp, 'put-retry');
    try {
        ObjectStorage::putObject($key, $tmp, 'application/octet-stream', $backend);
        $get = ObjectStorage::getObjectResult($key, $backend);
        check(($get['status'] ?? '') === 'verified', 'PUT 首次 5xx 后重试成功，读回应 verified');
    } finally {
        @unlink($tmp);
        ObjectStorage::deleteObjectResult($key, $backend);
    }
    $badKey = 'phase21/retry/__fake_transient_put_99__/q.bin';
    $tmp2 = tempnam(sys_get_temp_dir(), 'rtp2');
    file_put_contents($tmp2, 'put-fail');
    try {
        $failed = false;
        try {
            ObjectStorage::putObject($badKey, $tmp2, 'application/octet-stream', $backend);
        } catch (RuntimeException) {
            $failed = true;
        }
        check($failed, '持续 PUT 5xx 达到重试上限后应失败');
    } finally {
        @unlink($tmp2);
    }
});

test('v3.2 Phase 2.1 监控：结构化日志脱敏、指标聚合与 COS 告警规则/恢复', function (): void {
    $oldPath = $GLOBALS['config']['storage']['operation_log_path'] ?? null;
    $tmpLog = sys_get_temp_dir() . '/yxt-storage-log-' . bin2hex(random_bytes(4)) . '.jsonl';
    $GLOBALS['config']['storage']['operation_log_path'] = $tmpLog;
    try {
        StorageOperationLog::record('put', 'cos', 'failed', 500, 'InternalError', 2, 120, 'private/secret-file-path.bin', ['tenant_id' => 7, 'file_id' => 99]);
        StorageOperationLog::record('get', 'cos', 'failed', 403, 'AccessDenied', 0, 30, 'private/secret-file-path.bin');
        StorageOperationLog::record('get', 'cos', 'mismatch', 200, '', 0, 50, 'private/secret-file-path.bin');
        $metrics = StorageOperationLog::aggregate(3600);
        check(($metrics['cos_operation_total'] ?? 0) === 3, '聚合事件总数应为 3');
        check(($metrics['cos_upload_failures'] ?? 0) === 1, '应统计上传失败 1');
        check(($metrics['cos_download_failures'] ?? 0) === 2, '应统计下载失败/不一致 2');
        check(($metrics['cos_auth_failures'] ?? 0) === 1, '应统计鉴权失败 1');
        check(($metrics['cos_5xx_errors'] ?? 0) === 1, '应统计 5xx 1');
        check(($metrics['cos_checksum_mismatch'] ?? 0) === 1, '应统计 SHA 不一致 1');
        $recent = StorageOperationLog::recent(5);
        $encoded = json_encode($recent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        check(!str_contains((string) $encoded, 'secret-file-path'), '日志不得包含原始对象路径');
        check(!str_contains((string) $encoded, 'AKID'), '日志不得包含访问密钥');
        check(isset($recent[0]['object_key_hash']) && strlen((string) $recent[0]['object_key_hash']) === 64, '对象键应哈希脱敏');

        $oldThreshold = $GLOBALS['config']['monitoring']['thresholds']['storage_failure_threshold'] ?? null;
        $GLOBALS['config']['monitoring']['thresholds']['storage_failure_threshold'] = 1;
        $collected = ['metrics' => $metrics, 'system' => ['db_up' => 1, 'disk_free_percent' => 50, 'last_backup_age_hours' => 1], 'security' => []];
        $firing = AlertDispatcher::evaluate($collected, ['alerts' => [], 'provider_consecutive' => 0, 'provider_error_last' => 0]);
        $rules = array_map(static fn (array $a): string => (string) $a['rule'], array_values($firing));
        check(in_array('storage_checksum_mismatch', $rules, true), 'SHA-256 不一致应触发高优先级告警');
        check(in_array('storage_auth_failure', $rules, true), '鉴权失败应触发告警');
        check(in_array('storage_operation_failure', $rules, true), '失败超阈值应触发告警');
        $levelByRule = [];
        foreach ($firing as $a) {
            $levelByRule[$a['rule']] = $a['level'];
        }
        check(($levelByRule['storage_checksum_mismatch'] ?? '') === 'P0', 'SHA-256 不一致应为 P0');

        $healthy = ['metrics' => ['cos_operation_total' => 10, 'cos_operation_failures' => 0], 'system' => ['db_up' => 1, 'disk_free_percent' => 50, 'last_backup_age_hours' => 1], 'security' => []];
        $GLOBALS['config']['monitoring']['thresholds']['storage_failure_threshold'] = $oldThreshold ?? 5;
        $recovered = AlertDispatcher::evaluate($healthy, ['alerts' => [], 'provider_consecutive' => 0, 'provider_error_last' => 0]);
        $healthyRules = array_map(static fn (array $a): string => (string) $a['rule'], array_values($recovered));
        check(!in_array('storage_checksum_mismatch', $healthyRules, true) && !in_array('storage_auth_failure', $healthyRules, true), '指标恢复后规则应停止 firing');
    } finally {
        if ($oldPath === null) {
            unset($GLOBALS['config']['storage']['operation_log_path']);
        } else {
            $GLOBALS['config']['storage']['operation_log_path'] = $oldPath;
        }
        @unlink($tmpLog);
    }
});
