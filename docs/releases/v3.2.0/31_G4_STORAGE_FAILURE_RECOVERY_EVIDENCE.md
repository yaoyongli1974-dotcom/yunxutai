# 31 · G4 存储失败与恢复证据

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`096f140194407dc5a496e1acb0b3a849e47339a5`
- 执行工具：OpenCode（代码审查 + 既有测试/证据核对；未对真实云执行故障注入）

---

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_REAL_OBJECT_STORAGE_CREDENTIALS
```

**真实云环境的故障恢复验证 BLOCKED**。本地已存在基于 fake S3 仿真与状态机的失败恢复测试与代码保障，可作为适配器/调用链证据，但不能替代真实云对象存储验收。

## 2. 状态机与恢复机制（代码审查）

`app/Services/StorageMigrationService.php`（v2.8 已验收，本轮未改动）：

- 主状态：`pending → source_verified → target_uploaded → target_verified → metadata_committed → source_cleanup_pending? → completed`；`TERMINAL = ['completed','skipped','cancelled']`；`RESUMABLE` 含 `pending/source_verified/target_uploaded/target_verified/metadata_committed/source_cleanup_pending/retryable_failed/manual_review_required`。
- 独立字段：`source_cleanup_status`（`not_requested/pending/deleted/not_found/unknown/failed`）；`attempts`、`cleanup_attempts`、`error_code`、`detail`、`locked_until`、时间戳。
- 唯一键：`uq_som_task_key (task_key)`（由 `taskKey(type,resourceId,component,fromId,toId)` 确定性生成）。
- 并发锁：`LOCK_SECONDS = 900`，行锁 + 条件更新 + 影响行数校验。
- 源删除安全门：`processResource` 仅当 `delete_source` 为 true 且目标校验/元数据提交完成才进入源清理；CLI 需同时 `--delete-source --confirm-source-delete`；清理前再次 `verifyObject` 目标；删除失败/未知进入 `source_cleanup_pending`，不计为完成，可重试（`MAX_CLEANUP_ATTEMPTS = 5`）。
- 人工复核：`manual_review_required` 需 `--resolve-manual-review=requeue|skip --confirm-manual-review --apply`；`--cancel` 可安全终止未提交归属任务；`--verify-only` 只读校验。
- 探针对象台账 `storage_probe_objects`（`written/verified/deleted/delete_failed/abandoned`）与 `cleanupProbeResidue`。

## 3. 故障矩阵（预期 vs 当前证据）

| 故障场景 | 预期行为 | 当前可用证据 | 真实云状态 |
|---|---|---|---|
| 源/目标校验失败（SHA 不一致） | 不提交归属；状态 failed/retryable；源保留 | `v280_storage_reliability_test.php`（fake S3 `__corrupt__` 等）；`StorageMigrationService::verifyTaskObjects` | NOT VERIFIED |
| 上传部分成功/失败 | 不提交元数据；可 `--retry`/`--resume` | fake S3 `__fake_fail_put__` 故障注入测试 | NOT VERIFIED |
| 对象存储短暂不可用 / 5xx | 重试；超过阈值进入失败态；不删源 | fake S3 Key 片段故障注入（`__fake_fail_put__`/`__fake_fail_get__`/`__fake_fail_head__`/`__fake_fail_delete__`） | NOT VERIFIED |
| 网络超时 | 适配器报错；任务可重试 | 适配器超时参数（`upload_timeout` 默认 60s）；未对真实网络注入 | NOT VERIFIED |
| 凭证失效/权限不足（403） | 上传/校验失败；不提交归属；不删源 | 无真实云验证 | NOT VERIFIED |
| 对象不存在 | head 返回 missing；删除返回 not_found 视为已清理 | fake S3 测试 + 代码分支 | NOT VERIFIED |
| 数据库事务失败 | 元数据归属与任务状态保持一致（事务/条件更新） | 代码审查 + 集成测试（本地 DB） | NOT VERIFIED（真实云 + DB 组合） |
| 迁移状态与对象状态不一致 | 由 reconcile/verify-only/resume 发现并修复；不误删源 | `bin/storage-reconcile.php`、`v280_storage_p1_test.php`/`p2`（fake S3） | NOT VERIFIED |
| 重试后重复创建对象 | task_key 唯一 + 目标已存在先校验：一致复用，不一致拒绝 | `ensureTask` 唯一键 + `verifyObject` 分支；fake S3 测试 | NOT VERIFIED |
| 删除请求失败 | `source_cleanup_status=failed/pending`，`completed` 不成立，可重试 | 代码分支 + fake S3 `__fake_fail_delete__` 测试 | NOT VERIFIED |
| 目标已存在且内容不一致 | 拒绝覆盖，进入人工复核/失败态 | 代码分支 + fake S3 测试 | NOT VERIFIED |
| 预签名 URL 过期/越权 | 过期后拒绝；私有对象需签名 | 仅离线签名生成单元覆盖；未对真实服务验证 | NOT VERIFIED |

## 4. 本地测试与证据位置

- 套件 `bash bin/test.sh`（本地 PHP 8.4 + MariaDB 11，fake S3）覆盖的存储相关测试：`tests/integration/v280_storage_reliability_test.php`、`v280_storage_p1_test.php`、`v280_storage_p2_test.php`、`v280-storage-pool.php`、`v271-storage-lifecycle.php`；全量 592 通过 / 0 失败（`19_FINAL_HEAD_REGRESSION_REPORT.md`）。
- fake S3 服务：`tests/Support/fake-s3-router.php`（**不做签名校验**，仅用于仿真；文件头明确“生产环境绝不加载”）。
- 结论：本地仿真证明调用链/状态机逻辑可用；**不证明真实云存储的签名认证、TLS、权限策略、服务端异常、网络超时与真实对象生命周期**。

## 5. 真实环境到位后的故障注入执行计划

1. 在独立测试桶/前缀执行 `tools/g4_real_object_storage_check.php` 正向链路（PUT→HEAD→GET→verify→delete）。
2. 故障注入（只对测试前缀、只删除本次生成的探针对象）：
   - 凭证失效：临时使用错误 secret → 预期 `putObject` 抛认证错误，不留下对象、不提交 DB 归属；
   - 对象不存在：对不存在 key `headObject` → `missing`；`deleteObjectResult` → `not_found`；
   - 5xx/超时：使用测试代理或故障注入端点（若云商支持）或本地网络阻断 → 预期报错并可重试；
   - SHA 不匹配：上传后修改/伪造内容（仅测试桶内自建对象）→ `verifyObject` 失败，状态不进入 `metadata_committed`，源保留；
   - 删除门：不传 `--delete-source --confirm-source-delete` → 源对象保留；通过后目标 verified 才删除；
   - 中断恢复：任务中断后 `--resume --apply` 继续，验证无重复对象/无重复 DB 行；
   - 迁移状态不一致：人为制造任务与对象差异（测试库）→ `storage-reconcile`/`verify-only` 检出。
3. 记录：触发时间、命令、预期/实际错误码、恢复动作、恢复耗时、最终状态与对象/DB 一致性；写入本报告。

## 6. 是否影响生产发布

**是**。G4 保持 **BLOCKED**；未完成真实云故障恢复验证前，不得将真实云对象存储标记为生产已批准。
