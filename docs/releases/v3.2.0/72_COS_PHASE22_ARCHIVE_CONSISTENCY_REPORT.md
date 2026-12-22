# 72 · Phase 2.2 档案、数据库与 COS 对象一致性验收（G4）

- 执行时间：2026-12-22T14:49+08:00
- 环境类型：LOCAL（无真实 COS 资源；本地 Fake S3 回归通过）
- 代码 SHA：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`
- 测试运行 ID：本地 `jidian_test_v320_phase22`（FAKE）；真实 COS 无（`NOT_RUN`）
- 执行工具：OpenCode

## 1. 结论

```text
G4 = NOT_RUN（BLOCKED，缺真实 COS 测试资源）
archive_consistency = NOT_RUN
```

真实 COS 下的档案一致性、故障注入、跨租户对象隔离、孤儿对象诊断均未执行；不得以 Fake S3 结果替代。

## 2. 一致性测试矩阵（真实 COS 状态）

| 项 | 预期 | 实际 |
|---|---|---|
| 正常登记：COS Bucket/Object Key/大小/SHA-256/MIME/file_id/upload_key/tenant_id/business_id 可追溯 | 全部一致且唯一 | **NOT_RUN** |
| 场景 A：COS 完成但 DB 登记失败 | 对象保留、任务 RECOVERY_REQUIRED、无虚假档案、恢复后可登记 | **NOT_RUN**（本地代码路径存在，未真实注入） |
| 场景 B：SHA-256 不一致 | 禁止登记、记录失败、不可业务访问 | **NOT_RUN** |
| 场景 C：对象存在但无任务记录 | 识别 ORPHAN_CANDIDATE，不自动删除，记录诊断 | **NOT_RUN**（仅 `cos-diagnose.php` 只读计数框架存在） |
| 场景 D：记录存在但对象缺失 | 禁止正常下载/成功状态，记录不一致 | **NOT_RUN** |
| 场景 E：已登记但任务未完成 | 通过 file_id/upload_key 幂等恢复状态，不重复建档 | **NOT_RUN**（本地 Fake 幂等重放通过） |
| 场景 F：对象大小与登记大小不一致 | 阻止正常访问并记录差异 | **NOT_RUN** |
| 跨租户：A 不能读 B 文件/file_id/upload_key，对象存在不等于有权限 | 全部拒绝 | 应用层本地权限测试通过（`v320_cos_multipart_business_test.php` 权限用例，FAKE）；真实 COS 对象 Key 未测 |
| 孤儿对象诊断（REGISTERED/PENDING_MULTIPART/PENDING_MIGRATION/ORPHAN_CANDIDATE/MISSING_OBJECT/HASH_MISMATCH/UNKNOWN） | 默认只读、不扫描生产全桶、不自动删除、保留期+人工批准 | **NOT_RUN**（真实 COS 清单未获取；`bin/cos-diagnose.php` 当前仅输出配置/Multipart/迁移计数，未实现完整分类） |

## 3. 现有代码核查

- `app/Services/CosMultipartUploadService.php::complete()`：低层 Complete 后执行 `ObjectStorage::getObjectResult` 回读校验并写入临时文件，再调用 `ArchiveStorageService::storeFromPath`；`archive_files.storage_key` 唯一；`storage_multipart_uploads.registered_file_id` 唯一约束（迁移 `20261219_002`），幂等重放返回已有 file_id。
- `app/Services/ArchiveStorageService.php`：登记事务写 `archive_files` + `archive_file_processing` + `Audit`，失败补偿清理，不把未验证文件标记可用。
- `app/Services/StorageOperationLog.php` + `AlertDispatcher`：存在 `storage_orphan_objects`、`storage_checksum_mismatch` 等规则；真实告警投递未验证。
- `bin/cos-diagnose.php`：只读、不输出密钥，当前仅覆盖配置完整性与 Multipart/迁移计数，孤儿对象完整分类尚未实现（P2，与任务书 §7.4 对应）。

## 4. 本地回归（FAKE，不计入真实 COS）

- `TEST_DB=jidian_test_v320_phase22... bash bin/test.sh` → 605 通过 / 0 失败（含 Multipart 登记/SHA-256/幂等/跨租户拒绝）。
- PHPStan `[OK] No errors`；secret scan 通过。

## 5. 缺陷与验收结论

- 新增 P0/P1：无（未执行真实 COS 操作）。
- 已知 P2 缺口：孤儿对象分类诊断尚未完整实现；真实 COS 一致性未验证。
- **G4 NOT_RUN / BLOCKED**。
