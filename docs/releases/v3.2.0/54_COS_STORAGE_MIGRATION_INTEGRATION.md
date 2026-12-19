# 54 · COS 与存储迁移状态机集成（T05）

- 执行时间：2026-12-19（+08:00）
- 分支：`audit/v3.2.0-release-readiness`
- 执行工具：OpenCode（代码审查 + 本地仿真测试；**未对真实 COS 执行迁移**）

---

## 1. 结论

- **未重写** `StorageMigrationService`（v2.8 状态机保持不变）；COS 复用现有 `ObjectStorage` 适配器、SHA-256 回读校验、元数据提交与源删除安全门。
- 本地/仿真回归（596 通过 / 0 失败）覆盖状态机、迁移失败恢复、源删除安全门；**真实 COS 迁移回归 NOT_RUN/BLOCKED**（无测试桶/凭据）。

## 2. 状态机与安全门（现状核查）

`app/Services/StorageMigrationService.php`：

- 状态：`pending → source_verified → target_uploaded → target_verified → metadata_committed → [source_cleanup_pending] → completed`；失败：`retryable_failed` / `manual_review_required`；终止：`cancelled`、`skipped`。
- 主档案与原始副本分别独立任务（`task_key = type:resourceId:component:from>to`）。
- 目标校验：`verifyObject()` 流式 GET 回读并计算 SHA-256/大小，绝不把 ETag 当内容摘要；目标已存在且校验一致可复用，不一致拒绝。
- 源清理安全门（既有实现，未修改）：
  - 默认不删除源对象；需 CLI `--delete-source --confirm-source-delete`；
  - 只有全部组件达到 `target_verified/metadata_committed/completed` 才提交归属；
  - 提交归属 `metadata_committed` 后才进入 `source_cleanup_pending`/清理；
  - 源删除失败或结果未知保留 `source_cleanup_pending` 可重试，不标记完成；
  - `manual_review_required` 不自动重试；需人工确认后 requeue/skip。

本轮代码改动仅涉及 `ObjectStorage` 的配置/超时/PUT 重试与生产 fail-closed，未改变状态机语义、数据库 schema 或 CLI 参数。

## 3. 本轮本地回归

| 项 | 结果 |
|---|---|
| 全量集成套件 `TEST_DB=jidian_test_v320_phase2 TEST_PORT=8160 FAKE_S3_PORT=8161 bash bin/test.sh` | exit 0，**通过 596 / 失败 0** |
| PHPStan level 5 | `[OK] No errors` |
| 存储池/迁移相关既有用例 | `v280_storage_pool`、`v280_storage_reliability_test.php`、`v280_storage_p1_test.php` 等全部通过（在 596 内） |
| PHP 语法 | 改动文件 `php -l` 通过 |
| 密钥扫描 | `bash bin/secret-scan.sh` 通过 |
| 真实 COS 迁移 | **NOT_RUN**（无凭据） |

## 4. 真实 COS 迁移验收所需步骤（待授权/资源）

1. 提供独立 COS 测试桶与测试前缀（最小权限 AK/SK，仅经 Secret 环境变量注入）。
2. 在隔离测试库（`jidian_test_*`）创建测试档案文件，配置 `storage_backends` 指向 COS 测试桶（`provider=cos`，`addressing_style=virtual`），按既有 CLI：
   - `php bin/storage-migrate-backends.php --from=<local> --to=<cos> --dry-run`
   - `--apply` 执行迁移；核对 `storage_object_migrations` 各阶段、目标对象 HEAD/GET SHA-256、审计日志；
   - 先不传 `--delete-source` 验证源保留；再按双重确认流程测试源清理安全门；
   - 注入故障（目标不存在/内容损坏/网络超时/删除失败）验证不提前提交归属、不误删源文件；
   - `--resume`/`--retry` 重复执行幂等；`storage-reconcile.php` 对账一致。
3. 结果写回 `evidence/cos-real-provider-<timestamp>.json` 与本报告增补；未通过前不得将 `real_provider_verified` 置 true。

## 5. 是否影响 Phase 2 判定

真实 COS 迁移未执行 → G-COS-05 仅本地仿真证据、缺真实 COS 证据 → Phase 2 不能 PASS（见 `55`）。
