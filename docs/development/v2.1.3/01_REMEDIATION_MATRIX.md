# v2.1.3 整改矩阵（基线状态 → 放行状态）

| 问题 | 原始文件/函数 | 基线实现 | 基线状态 | 本轮整改 | 放行状态 | 证据 |
|---|---|---|---|---|---|---|
| 步骤 processing 未持久化、queued 直达终态 | `AiWorkflowService::process()` | 内存 `$stepWrites`，一次事务直接终态 | PARTIAL | 新增 `applyStepTransition()`，阶段 A 持久化 processing，阶段 B CAS 终态 | 已修复 | tests/concurrency/workflow-step-transition.php |
| 工作流状态历史不完整 | `recordWorkflowStatusTransition()` / `recordStepTransition()` | 已存在，但步骤终态缺 processing 历史 | PARTIAL | 两份历史与步骤 CAS 同事务提交 | 已修复 | 同上（历史断言） |
| Web 入口批量领取 | `AiWorkshopController::runWorkflow()` → `process()` → `claim($workerId,1000)` | 一次锁定最多 50 条 | NEW | 新增 `claimOneById()`，Web 改为单任务领取 | 已修复 | tests/concurrency/web-claim-single.php |
| 旧 Worker 覆盖新 Worker | `process()` fencing | 已有工作流级校验 | 已有 | 步骤级 `execution_id`/`lock_version` 校验 + 过期步骤回退 | 加固 | tests/concurrency/workflow-step-crash-recovery.php |
| 一致性核对器缺项 | `reconcileWorkflowStatus()` | 7 类检查 | PARTIAL | 新增多重活动步骤、无租约 processing、历史缺失/不一致等检查 | 已修复 | `bin/ai-workflow-reconcile.php` |
| 灾备仅校验密文 | `bin/restore-check.php` | 无真实导入 | PARTIAL | 新增 `bin/restore-drill.php`，隔离库真实导入 + 文件恢复 + Doctor | 已修复 | 06_BACKUP_RESTORE_DRILL.md |
| 告警无闭环 | `bin/monitor-snapshot.php` | 仅采集 | PARTIAL | 指标→规则→去重→发送→重试→恢复通知全链路 | 已修复 | tests/monitoring/alert-closure.php |
| 历史孤儿文件/工作流异常 | `bin/file-integrity-check.php` 等 | 357 孤儿 / 4 条旧异常 | PARTIAL | 只读分类、人工审批原则；干净验收库 0 问题 | 已分类/未删除 | 07_DATA_CLEANUP_REPORT.md |
| Provider 超时/重试 | `AiClientFactory`、`ProcessingClient` | 有 read timeout，连接超时不齐 | PARTIAL | 记录为已知限制，未做真实扣费测试 | 部分阻断 | 10/16 号报告 |
| 8 Worker 高并发性能 | 无专项脚本 | 未实现 | NEW | 无独立压测环境，诚实标记 BLOCKED | BLOCKED | 08_PERFORMANCE_REPORT.md |
| 版本升级 | 全仓 v2.1.2 | 未升级 | NEW | 升级 v2.1.3 | 已修复 | bootstrap/config/README/.env.example |
| CI 远端 Run | `.github/workflows/ci.yml` | 本地未推送 | BLOCKED | 本地复现全部门禁，远端 Run 链接不可用 | BLOCKED | 12_CI_FINAL_REPORT.md |

本轮未新增数据库迁移；未降低任何测试覆盖率、PHPStan 等级或安全检查。
