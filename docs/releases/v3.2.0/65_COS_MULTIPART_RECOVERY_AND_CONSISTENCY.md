# 65 · Multipart 恢复、一致性与清理（Phase 2.1.2 / T05/T08）

- 实现提交：`1415d6e1b3f49c996a6fbc344ed8d9150c4450a1`

## 1. 状态生命周期

复用低层状态：INIT/UPLOADING/PARTS_UPLOADED/COMPLETING/VERIFYING/COMPLETED/FAILED/ABORTING/ABORTED/EXPIRED；业务迁移新增 SCANNING/REGISTERING/RECOVERY_REQUIRED（`20261219_002`）。

- 可上传：INIT/UPLOADING/PARTS_UPLOADED/FAILED；
- 可完成：有完整分片清单的任务（COMPLETING/VERIFYING 并发互斥）；
- 可取消：未完成且未绑定 registered_file_id 的任务；
- 可恢复：COMPLETING/VERIFYING/SCANNING/REGISTERING/ABORTING/RECOVERY_REQUIRED；
- 终态：COMPLETED（只能通过显式补偿流程回退）、ABORTED、EXPIRED；已登记文件不能被 Abort 删除。

## 2. 恢复策略

`CosMultipartUploadService::recover($limit)` 条件抢占超时任务（数据库条件 UPDATE），每次恢复写 `upload.recovery.executed`，最多 5 次后标记 FAILED 并保留错误码/摘要供人工复核：

- 分片中断：保留任务与服务端 parts_json，可重新 GET parts 并只传缺失分片；底层 `uploadPart` 对同 SHA/大小的已确认分片直接复用。
- Complete 成功但 DB 未更新：`completedResult(reservation_key)` 查找已登记文件，幂等回写 COMPLETED+registered_file_id，不新建 COS 对象。
- DB 登记成功但状态未更新：以 `registered_file_id`/reservation_key 为依据收敛，不重复登记。
- Abort 失败：保留 ABORTING，后续 recover 重试；不提前 ABORTED。
- 过期/清理：底层 `CosMultipartService::cleanupExpired()` 与 `bin/storage-multipart-cleanup.php`（Phase 2.1 已实现，未改）仅处理满足过期条件的非终态任务；不得清理 COMPLETED/REGISTERING 或已登记文件。

## 3. 数据库扩展（向后兼容）

`database/migrations/20261219_002_cos_multipart_business_fields.php`：ADD tenant_type/tenant_id/owner_user_id/initiated_by/business_type/business_id/original_name/mime/registered_file_id/reservation_key/cleanup_status/last_checked_at/recovery_attempts/max_recovery_attempts/business_meta_json；MODIFY state 增加 3 个业务状态；ADD idx_smu_tenant/idx_smu_business/idx_smu_registered_file/idx_smu_cleanup 与 UNIQUE uq_smu_registered_file。历史低层任务 tenant_type 为空，不会被当成业务任务查询；无删列/改历史数据。

## 4. 一致性与安全门

- `backendArray()` 显式校验 endpoint/bucket/access_key/secret_key 后再使用后端；不使用依赖全局 `storage.driver` 的 `ObjectStorage::isEnabled()` 判断后端级配置。
- `complete()` 使用 `StorageBackendService::find(backend_id)` 取后端凭据，确保回读与初始化使用同一后端。
- 未通过 SHA-256/安全检查不进入 `storeFromPath`，不产生 archive_files 记录。
- 源对象删除安全门仍由 v2.8 `StorageMigrationService` 控制，本阶段未修改。

## 5. 已知限制

- recover() 目前实现条件抢占与幂等重试，尚未接入独立 Worker 定时调度（可经 CLI/运维调用）；列入 P2。
- 超过 20MiB 非视频文件仍被现有 `Storage::storeArchiveFile()` 拒绝，未放宽；Multipart 适合在该上限内的大文件/网络分片场景（DEFERRED 放宽需单独评审）。
