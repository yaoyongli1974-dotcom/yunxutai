# v2.1.4 步骤事务设计

## 1. 设计原则

- 步骤是最小持久化单元：状态、业务输出、转换历史、generation log 在同一事务提交。
- 外部 IO（模型请求、OCR、文件读写）不得位于数据库事务内。
- 所有写入使用行锁（`FOR UPDATE`）+ CAS（带 from 状态的 UPDATE）+ 影响行数校验。
- 未知状态/冲突只拒绝提交并写审计，不自动修复。

## 2. 事务边界清单

| 事务 | 入口 | 读锁对象 | 写入 |
|---|---|---|---|
| A 领取 | `startStep()` L749 | `ai_workflows FOR UPDATE`，步骤行锁 | 步骤 `processing`（`execution_id`、`step_attempt`、`started_at`）、步骤历史 |
| B 提交 | `commitStepResult()` L802 | 工作流与步骤 `FOR UPDATE` | 步骤终态、`input_ref`/`output_ref`/`finished_at`、步骤历史、generation log |
| C 推进 | `advanceWorkflow()` L848 | 工作流 `FOR UPDATE` | 工作流终态 CAS、工作流状态历史、generation log |
| D 失败/重试 | `failStep()` L940 | 工作流/步骤 `FOR UPDATE` | `processing→failed`（必要时 `→queued`）、工作流状态、历史、generation log |
| E 取消 | `cancel()` L1008 / `cancelOpenSteps()` L1144 | 工作流/步骤 `FOR UPDATE` | 开放步骤 `→cancelled`、工作流 CAS、历史 |
| F 过期恢复 | `recoverExpired()` L388 / `resetStaleProcessingSteps()` L271 | 步骤/工作流 `FOR UPDATE` | 过期 `processing→queued`、历史 |

`applyStepTransition()` L295 自身支持嵌套调用：若已在事务内则复用当前事务，否则开启独立事务，避免“历史与状态分家”。

## 3. 提交前校验（事务 B）

按顺序执行，任一步失败整体回滚：

1. `SELECT status, locked_by, lock_version FROM ai_workflows WHERE id=? FOR UPDATE`，确认 `status=processing`、`locked_by=workerId`、`lock_version` 一致；
2. `SELECT * FROM ai_workflow_steps WHERE id=? AND workflow_id=? FOR UPDATE`，确认 `status=processing`、`execution_id` 与本次执行一致；
3. `assertSingleActiveStep($id, $stepId)`：唯一 processing 必须是本步骤，无前置 queued，无 awaiting_review 冲突；
4. `applyStepTransition($id,$stepId,$target,...)` 校验合法转换、CAS 影响行数=1；
5. 写步骤历史（含 `actor_type=worker`、`worker_id`、`execution_id`）与 generation log；
6. 提交。

## 4. 顺序一致性的证据

`tests/concurrency/workflow-step-atomicity.php` 通过查询 `ai_workflow_step_history` 验证历史顺序为
`queued→processing→completed(step1)` 先于 `queued→processing→... (step2)`，证明第一步提交发生在第二步领取之前，而不是整条工作流结束后统一写历史。

## 5. 外部请求与锁时长

- 模型 HTTP 调用发生在 `startStep()` 提交之后、`commitStepResult()` 开始之前。
- Provider 超时统一配置后，最长读取/总预算受 `provider_read_timeout_seconds` / `provider_total_timeout_seconds` 限制，且总预算被裁剪到不超过步骤预算；事务内不会等待模型返回。
- 压测期间每 100ms 采样“同时 processing 步骤数”峰值，1/2/4/8 Worker 四档均为 0，说明不存在长时间持锁等待模型的步骤。

## 6. 失败路径

`classifyFailure()` L903 将异常分为：`input_error`（HttpException）、`workflow_timeout`、`step_timeout`、Provider 自身类别（`connect_timeout`/`read_timeout`/`total_timeout`/`rate_limited`/`server_error`/`auth_error`/`validation_error`/`network_error`/`invalid_response`/`empty_content`/`unsupported_file` 等）、`database_error`（PDOException）、`worker_conflict`（持有权/冲突/执行标识/占用）及兜底 `provider_error`；`isNonRetryable()` L928 决定不可重试终态，且 Provider 声明 `retryable=false` 的类别一律不重试。`failStep()` 只在同一事务内完成步骤失败态、工作流状态与历史。取消中的工作流不会被失败路径重新激活。

## 7. 兼容性与迁移

本轮不涉及数据库 DDL：所需字段（`execution_id`、`step_attempt`、`step_error_code`、`step_updated_at`、历史表）在 v2.1.3 已存在。无空迁移，无破坏性变更。详见 `10_DATABASE_COMPATIBILITY_REPORT.md`。
