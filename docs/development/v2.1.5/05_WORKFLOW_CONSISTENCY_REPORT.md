# 工作流终态校验与迁移安全报告（05）

## 1. 保护项

未改动 `STEP_TRANSITIONS`、`applyStepTransition()`、`startStep()`、`commitStepResult()`、`advanceWorkflow()`、`resetStaleProcessingSteps()`、`cancel()`、`claimOneById()`、`execution_id` 与 `lock_version` fencing。v2.1.4 并发矩阵全部保留并通过。

## 2. 消除静默放行

- `AiWorkflowService::assertWorkflowSchemaReady()`：新建工作流前强制校验必需迁移版本（`20261127_027`、`20261128_006`、`20261128_007`、`20261129_001`）、必需表与必需列；缺失时写审计 `ai.workflow.schema_blocked` 并抛出 `RuntimeException`。
- `isStepTerminalStateValid()`：历史表缺失时，生产环境写审计 `ai.workflow.history_table_missing_blocked` 并返回 false（阻断）；非生产写 `ai.workflow.history_table_missing_legacy` 并返回 true，作为显式兼容并留痕。数据库查询异常不再被解释为兼容模式。
- `bin/doctor.php`：必需表增加 `ai_workflow_step_transitions`、`ai_workflow_status_history`；新增必需迁移版本与必需列阻断检查；错误提示指向 `bin/migrate-v2.php`。

## 3. 只读一致性检查

`reconcileWorkflowStatus()` 新增 `duplicate_execution_id`、`required_migration_missing`、`failed_with_processing_step`；既有检查覆盖 completed 未完成步骤、cancelled 仍有活动步骤、多 processing、终态缺历史、破损历史等。默认不修改业务数据。

## 4. 实测

- `jidian_test`（完整迁移）：Doctor 退出 0，无阻断。
- `jidian`（缺迁移）：Doctor 退出 1，3 项阻断：缺表 2 张、缺迁移 3 个、缺字段 3 个。
- `tests/integration/workflow-migration-safety.php` 3 项通过：临时把 `20261128_006` 标记为 failed 后，门禁抛出含版本号的异常，reconcile 报告 `required_migration_missing`，finally 恢复原状态。
