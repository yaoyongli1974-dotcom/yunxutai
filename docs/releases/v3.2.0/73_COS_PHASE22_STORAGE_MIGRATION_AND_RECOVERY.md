# 73 · Phase 2.2 真实 COS 存储迁移与恢复演练（G5）

- 执行时间：2026-12-22T14:49+08:00
- 环境类型：LOCAL（无真实 COS 资源；仅本地 Fake S3 回归）
- 代码 SHA：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`
- 测试运行 ID：本地 `jidian_test_v320_phase22`（FAKE）；真实 COS 无（`NOT_RUN`）
- 执行工具：OpenCode

## 1. 结论

```text
G5 = NOT_RUN（BLOCKED，缺真实 COS 测试资源）
storage_migration = NOT_RUN
source_delete_safety = NOT_RUN（真实 COS）
```

未对真实 COS 执行迁移、恢复与删除安全门实测。Phase 2.1/2.1.2 未重写 `StorageMigrationService`（v2.8 状态机保持）。

## 2. 真实迁移测试项状态

| 项 | 预期 | 实际 |
|---|---|---|
| 迁移前检查（源/目标 Bucket/Object Key/大小/SHA-256/目标存在/任务状态/可用性） | 全部记录且阻断不安全迁移 | **NOT_RUN** |
| 真实迁移（小/中/较大文件、重复请求、目标已存在、目标上传失败、回读失败、SHA-256 不一致、DB 更新失败、中断） | 按状态机推进，失败可恢复 | **NOT_RUN** |
| 源删除安全门（目标上传/HEAD/大小/SHA-256/DB 状态/访问切换/审计全部通过才允许删除源文件） | 前 5 种失败场景源文件必须保留，仅全通过才允许删除 | **NOT_RUN（真实 COS）**；既有本地 fake S3 用例通过（`v280_storage_reliability_test.php`、`v280_storage-pool.php`） |
| 迁移恢复注入（上传中断/HEAD 失败/SHA 失败/DB 失败/切换失败/删除超时或响应丢失） | 重新核验源与目标，不盲目删除，可追踪恢复 | **NOT_RUN** |

## 3. 代码安全门核查（静态）

`app/Services/StorageMigrationService.php` + `ObjectStorage.php` + `StorageBackendService.php`：

- 目标对象经 `ObjectStorage::getObjectResult` 流式回读计算 SHA-256/大小（不以 ETag 作为内容摘要）。
- 迁移任务状态包含 `pending/source_verified/target_uploaded/target_verified/metadata_committed/source_cleanup_pending/completed/retryable_failed/manual_review_required/cancelled/skipped`（以真实实现为准）；失败保留可重试/人工复核状态。
- 源删除需显式 CLI 参数（`--delete-source --confirm-source-delete`）且仅在迁移完成/安全门满足后执行；源删除失败/未知不标记完成。
- 本轮未修改/未重写该状态机；本地 605 测试通过（含迁移/安全门 fake 用例）。
- 注意：真实 COS 的“响应丢失/超时但服务端已成功”行为尚未在真实网络下验证（任务书 G5 要求）。

## 4. 原始证据

- `/tmp/opencode/phase22-tests.log`（FAKE 605/0）
- `docs/releases/v3.2.0/evidence/restore-drill-*.json`（历史本地合成演练，**非真实 COS**）
- `docs/reviews/V3.2.0_DATABASE_UPGRADE_DRILL.md`、`docs/releases/v3.2.0/54_COS_STORAGE_MIGRATION_INTEGRATION.md`

## 5. 缺陷与验收结论

- 新增 P0/P1：无（未执行真实操作）。
- **G5 NOT_RUN / BLOCKED**；真实迁移与删除安全门未通过前不得设为 PASS。
