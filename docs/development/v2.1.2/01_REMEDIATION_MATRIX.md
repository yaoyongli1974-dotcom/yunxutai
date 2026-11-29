# v2.1.2 整改映射矩阵

状态含义：`ALREADY_FIXED` = 基线已实现，附证据，不重复开发；`FIXED` = 本轮新增修复；`ENHANCED` = 本轮增强；`DOCUMENTED` = 以真实只读工具/文档补齐。

## 1. 任务书指定映射

| ID | 问题 | 文件/函数 | 基线状态 | 本轮处理 | 验证方式 |
|---|---|---|---|---|---|
| W-01 | 状态转换不完整 / 跳过 processing | `app/Services/AiWorkflowService.php` `STEP_TRANSITIONS`、`process()` | ALREADY_FIXED：`STEP_TRANSITIONS` 明确 queued→processing→终态，`process()` 每步校验转换合法性并 CAS 写入（3570+ 行 P1 测试） | 保持；补充工作流级状态历史 | 既有 P1 测试 + 新增历史断言 |
| W-02 | 完成与取消竞争 | `AiWorkflowService.php` `process()` / `cancel()` | 部分缺失：`process()` 最终 UPDATE 无 rowcount 检查；`cancel()` 裸 UPDATE 无 CAS | FIXED：完成/失败路径 CAS 行校验；`cancel()` 事务内 `FOR UPDATE` + 状态 CAS + 幂等 | 新增并发/竞争测试 |
| W-03 | CBC 认证不足 | `bin/backup.php`、`bin/restore-check.php` | 缺失：AES-256-CBC + 可同时改写的 SHA-256 manifest | FIXED：AES-256-GCM + HMAC-SHA256 认证 manifest，保留 CBC 旧备份可读 | 新增篡改/错误密钥/截断测试 |
| W-04 | 原始文件复制失败被忽略 | `app/Core/Storage.php::storeArchiveUpload()` | 缺失：`copy()` 失败静默继续，随后覆盖原始字节 | FIXED：复制失败即中止上传、删除临时文件并抛错 | 新增故障注入测试 |
| W-05 | Worker 批量领取租约过期 | `bin/ai-workflow-worker.php` | 缺失：默认 `limit=5`，心跳仅续租当前任务 | FIXED：默认 `limit=1` | 验收测试 + 报告 |
| W-06 | 生产监控不足 | `bin/` 监控模块 | 部分具备：`bin/doctor.php` 健康检查 | ENHANCED：新增只读 `bin/monitor-snapshot.php` 指标快照 | 集成测试 + 报告 |
| W-07 | 订单账务一致性 | 订单模块（`ai_orders`） | 部分具备：幂等键已实现（P6 测试） | ENHANCED：新增只读 `bin/order-reconcile.php` 对账工具 | 对账测试 + 报告 |
| W-08 | 恢复能力未验证 | `bin/restore-check.php` | 部分具备：CBC 完整性检查 | ENHANCED：GCM 认证检查 + 隔离恢复演练报告 | 恢复演练 + 报告 |

## 2. 补充缺口（审查发现）

| ID | 问题 | 位置 | 处理 | 验证 |
|---|---|---|---|---|
| R-01 | 工作流最终状态无一致性检查 | `AiWorkflowService` | FIXED：新增 `reconcileWorkflowStatus()` + `bin/ai-workflow-reconcile.php` | 新增一致性测试 |
| R-02 | 工作流级状态历史缺失 | 数据库 / Service | FIXED：追加迁移 `20261129_001` 建 `ai_workflow_status_history`，所有工作流状态变更同事务记录 | 新增历史完整性测试 |
| R-03 | 文件与数据库一致性巡检缺失 | `app/Core/Storage.php` / `bin/` | ENHANCED：新增只读 `bin/file-integrity-check.php` | 巡检测试 + 报告 |
| R-04 | 版本常量不一致 | `config/config.php`、`app/bootstrap.php` | FIXED：统一 v2.1.2 | 测试 + 发布验收 |

## 3. ALREADY_FIXED 逐项证据

| 项 | 代码位置 | 测试证据 |
|---|---|---|
| 行锁/无重复领取 | `AiWorkflowService::claimStrict()` 167–206 行（`FOR UPDATE SKIP LOCKED`、`lock_version` 递增、CAS `rowcount===1`） | `tests/run.php` Worker 领取/租约测试、`tests/concurrency/claim-once.php` |
| 旧 Worker fencing | `owns()` 230–238 行 + `process()` 358–360、399–401、439–441 行 | `tests/run.php` C2「旧 fencing token 无法写回结果」3344 行起 |
| 租约恢复与撤回授权 | `recoverExpired()` 241–352 行 | `tests/run.php` P2 超时/撤回测试 3732 行起 |
| 人工审核状态 | `reviewStep()` 650–687 行，`awaiting_review→approved/rejected` + 历史 | P1 审核测试 3570 行起 |
| 事实版本与修订历史 | `addFactCandidate()` / `reviewFact()`、`ai_fact_revisions` | P3 测试 3793–3840 行 |
| 口述会话权限 | `session()` / `setConsent()` / `revokeSessionConsent()` / `reviewSegment()` | P5 测试 |
| 双哈希与溯源 | 迁移 `20261128_009_archive_file_hashes.php`、`archive_file_processing` | P4 JPEG 双哈希测试 3844 行起 |
| 通知幂等 | `NotificationService::emit()` dedupe_key + 唯一约束 | P6 并发 10 子进程测试 4010–4040 行 |
| 订单幂等 | `ai_orders` 幂等约束 + `tests/concurrency/order-idempotency.php` | P6 测试 |
| 可重跑迁移 | `bin/migrate-v2.php` checksum + `IF NOT EXISTS` | `bin/test.sh` 执行两次迁移 |
| 备份错误密钥/篡改基础检查 | `bin/restore-check.php` 密钥指纹 + SHA-256/字节校验 | P7 测试 4045–4095 行（本轮升级后扩展） |

## 4. 不变式与边界

- 不修改任何历史迁移；仅追加 `20261129_001`。
- 不删除/跳过任何既有测试；P7 断言由 `aes-256-cbc` 改为新算法，并新增标签/manifest 篡改测试，属于安全属性升级而非"为通过而改测试"。
- 不修改既有 API 签名/字段语义：`cancel()` 仍返回 `void`，Web/API 继续可用；新增方法均为附加。
- 不将生产库 `jidian` 作为测试目标；所有验证在 `jidian_test` 隔离库执行。
