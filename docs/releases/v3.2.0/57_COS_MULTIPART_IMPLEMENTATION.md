# 57 · 腾讯云 COS Multipart 大文件分片实现（T01）

- 执行时间：2026-12-20（+08:00）
- 代码文件：`app/Core/ObjectStorage.php`、`app/Services/CosMultipartService.php`、`database/migrations/20261219_001_cos_multipart_uploads.php`、`bin/storage-multipart-cleanup.php`
- 测试：`tests/integration/v320_cos_phase21_test.php`（Fake S3）

## 1. 能力与接口

`ObjectStorage`（统一低层协议，业务控制器不直接调用）：
- `initiateMultipartUpload($diskPath, $mime, $backend): string`（POST `?uploads`，解析 UploadId）
- `uploadMultipartPart($diskPath, $uploadId, $partNumber, $localFile, $backend): array`（PUT `?partNumber&uploadId`，返回 etag/size/sha256/retries）
- `listMultipartParts($diskPath, $uploadId, $backend): array`（GET `?uploadId`）
- `completeMultipartUpload($diskPath, $uploadId, $parts, $backend, $options = []): bool`（POST `?uploadId`，支持 `if_none_match`）
- `abortMultipartUpload($diskPath, $uploadId, $backend): array`（DELETE `?uploadId`）

`CosMultipartService`（生命周期/持久化）：
- `create(array $backend, string $diskPath, string $mime, int $totalSize, array $options = []): array`
- `uploadPart(int $id, int $partNumber, string $localFile): array`（同分片同 SHA-256 复用；可重传）
- `complete(int $id, ?string $expectedSha256 = null): array`（分片清单/大小校验、Complete、HEAD、回读 SHA-256 校验、幂等）
- `abort(int $id): array`（幂等，保留 ABORTING 失败状态）
- `cleanupExpired(int $limit = 20): array`
- `find / findByUploadKey / listIncomplete`

## 2. 生命周期（`storage_multipart_uploads.state`）

`INIT → UPLOADING → PARTS_UPLOADED → COMPLETING → VERIFYING → COMPLETED`；异常：`FAILED`、`ABORTING`、`ABORTED`、`EXPIRED`。

- 分片大小：默认 8 MiB，允许 1 MiB–512 MiB；最多 10000 片（超过拒绝）。
- 分片编号 1..ceil(total/partSize)；每片大小校验；最后一片允许较小。
- 过期时间默认 24h（`COS_MULTIPART_TTL_SECONDS`，300–604800 范围），写入 `expires_at`。
- 未完成/失败任务不会生成 `archive_files` 等业务记录，不可被业务访问。
- 清理仅处理 `expires_at < NOW()` 且状态为 INIT/UPLOADING/PARTS_UPLOADED/FAILED/ABORTING，或 ABORTING 超过 5 分钟；**不触碰 COMPLETED、COMPLETING、VERIFYING 任务**。清理成功置 `EXPIRED`，Abort 失败保留 `ABORTING` 供重试。

## 3. 持久化（新增迁移 `20261219_001`）

`storage_multipart_uploads`：`upload_key` 唯一（幂等创建）、`disk_path`、`object_key`、`backend_id`、`provider`、`upload_id`、`state`、`part_size`、`total_size`、`parts_json`（partNumber→etag/size/sha256）、`expected_sha256`、`actual_sha256`、`conditional_create`、`attempts`、`error_code`、`detail`、`expires_at`、`completed_at`、`aborted_at`、时间戳；索引 `(state, expires_at)`、`(backend_id, state)`、`(expires_at)`。迁移使用 `CREATE TABLE IF NOT EXISTS`，可重复执行；已在测试库 `jidian_test_v320_phase21` 应用成功（`migrate-v2.php --status` 含 `20261219_001 applied`）。

## 4. 并发/幂等/补偿设计

| 场景 | 处理 |
|---|---|
| 同一 upload_key 重复创建 | 返回已有任务（不重复 Initiate） |
| 同一分片重复上传相同内容 | 比较 sha256+size 直接复用，不再发远端请求 |
| 同一分片重传不同内容 | 覆盖该分片记录并重新上传（完成前允许） |
| Complete 重复提交 | `COMPLETED` 直接返回 completed；状态机条件 UPDATE 抢占 `COMPLETING` |
| Complete 已成功但 DB 未推进 | 进入 COMPLETING 且非条件写入时检查 HEAD 存在则跳过重复 Complete，进入 VERIFYING 验证并补记 COMPLETED |
| Abort 与 Complete 并发 | Abort 拒绝 COMPLETING/VERIFYING/COMPLETED；Complete 条件 UPDATE 防并发；竞争失败按状态返回 |
| 清理与上传并发 | 清理只处理已过期且非完成/完成中状态；Abort 条件 UPDATE 抢占 ABORTING |
| 数据库记录创建失败 | 先 Initiate 后插表；插表失败时补偿 `abortMultipartUpload` 取消远端上传 |
| COS 成功但 DB 更新失败 | 状态保留 COMPLETING/VERIFYING + error_code/detail，重试 Complete 前先 HEAD 核验对象 |
| Complete 失败 | 非条件失败回到 `PARTS_UPLOADED` 可重试；412 条件冲突置 `FAILED` 且不覆盖对象 |
| SHA-256/大小不一致 | 置 `FAILED`（`E_SHA256_MISMATCH` / `E_MULTIPART_HEAD_MISMATCH`），不标记 COMPLETED |

## 5. 测试证据（本地 Fake S3）

`TEST_DB=jidian_test_v320_phase21 TEST_PORT=8170 FAKE_S3_PORT=8171 bash bin/test.sh` → **603 通过 / 0 失败**。新增 Multipart 用例：
1. 初始化、重复创建幂等、分片上传/重复分片复用、远端分片列表、Complete + 回读 SHA-256、重复 Complete 幂等；
2. 缺分片 Complete 拒绝、Abort 幂等、过期清理置 EXPIRED；
3. 两个条件 Multipart 竞争同一对象：第一个成功，第二个 412 → `E_OBJECT_ALREADY_EXISTS`，原对象内容未被覆盖；
4. Fake S3 支持 `?uploads`、`?partNumber&uploadId`、`?uploadId` 列表/完成/取消。

## 6. COS 协议兼容性与未验证边界

- 采用 S3 兼容 Multipart 请求形态（Initiate/UploadPart/ListParts/Complete/Abort + SigV4 Query 参数签名），复用现有 `S3SyncClient::buildSignedHeaders`（canonicalQuery）与 `ObjectStorage::target()` virtual-hosted 寻址。
- **未使用真实腾讯云 COS 执行 Multipart**：无独立测试 Bucket 与凭据，真实 COS 对 Multipart 头/ETag/条件写的具体行为需在 Phase 2.2 用 `tools/cos_real_provider_test.php` 扩展验证；不得以 Fake S3 结果宣称真实 COS 通过。
- 当前 Web/API 上传仍走既有服务端单文件上传（应用上传上限 20MB）；`CosMultipartService` 已提供统一服务接口，供大文件场景后续接入，未修改现有上传控制器以保持兼容。
