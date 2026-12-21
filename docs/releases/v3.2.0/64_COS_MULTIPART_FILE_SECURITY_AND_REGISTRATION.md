# 64 · Multipart 文件安全检查与正式登记（Phase 2.1.2 / T04/T07）

- 实现提交：`1415d6e1b3f49c996a6fbc344ed8d9150c4450a1`
- 分支：`audit/v3.2.0-release-readiness`

## 1. 登记门禁

未完成 Multipart 不产生正式 `archive_files` 记录。正式登记仅在 `CosMultipartUploadService::complete()` 中发生，并同时满足：

1. `CosMultipartService::complete(expectedSha256)` 成功（底层已校验分片清单、COS HEAD、SHA-256 回读）；
2. 业务状态 `SCANNING → REGISTERING` 条件更新成功；
3. `ObjectStorage::getObjectResult(...)` 回读到服务端临时文件，`status=verified`；
4. `ArchiveStorageService::storeFromPath($user, $archiveId, $tmp, original_name, reservation_key, total_size)` 成功——该既有链路执行 `archiveForUpload()`（档案可见性 + `Policy::require('archive.upload')` + `ResourceOwnershipService` + `Storage::assertSupportedMode`）、`EntitlementService::assertCanWrite`、`StorageQuotaService::reserve`、`Storage::storeArchiveFile`（finfo MIME 白名单 + 大小上限）、`persist()`（文件大小/SHA-256复核、对象同步、DB 事务写 archive_files/archive_file_processing + Audit、commitReservation）；
5. 成功后条件更新 `state=COMPLETED, registered_file_id=<fileId>` 并审计 `upload.register.success`。

任何一步失败 → `state=RECOVERY_REQUIRED`，不静默标记完成。

## 2. 幂等

- 业务表 `registered_file_id` 有 `UNIQUE KEY uq_smu_registered_file`；同一 upload_key 最多登记一个正式文件。
- `complete` 重放：若任务已 `COMPLETED` 且 `registered_file_id>0`，直接调用 `ArchiveStorageService::completedResult(reservation_key)` 返回同一 `file_id`，不再创建文件/COS 对象。
- `storeFromPath` 使用 reservation_key 作为幂等键；重复提交返回既有记录。
- 迁移状态机（v2.8）未修改；存储同步仍由 `ArchiveStorageService::persist()` 既有逻辑负责。

## 3. 审计事件（Audit::log，自动脱敏）

`upload.create`、`upload.part.success`、`upload.part.reused`、`upload.part.failed`、`upload.complete.started`、`upload.verify.failed`、`upload.register.success`、`upload.abort.started`、`upload.abort.success`、`upload.cleanup.failed`、`upload.recovery.executed`。目标类型 `storage_multipart`，目标 ID 为任务 id，meta 仅含 upload_key/part_number/bytes/安全错误摘要，不含 AK/SK、签名 URL 或文件内容。

## 4. 文件访问与权限

正式文件仅通过现有 archive_files + `Policy/ArchiveService` 访问入口可见；Multipart 服务不提供文件读取接口，不返回 COS Upload ID、签名 URL 或内部凭据。测试断言：

- 完成后 `archive_files.sha256` 等于客户端预期 SHA-256；
- 重复 complete 不新增 archive_files 行；
- 已完成任务 abort 被拒绝，且正式文件仍可访问。
