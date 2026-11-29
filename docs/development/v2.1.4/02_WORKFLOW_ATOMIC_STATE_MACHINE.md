# v2.1.4 工作流原子状态机

## 1. 结论

v2.1.3 的 `process()` 将步骤 `processing` 真实持久化，但终态在整条工作流结束后统一写入，会出现“前一步未完成、下一步已 processing”的窗口。v2.1.4 将执行过程拆为**领取 → 执行 → 提交 → 推进**四段，每一步的状态、输出、转换历史在同一事务提交；外部模型调用严格位于事务之外。

实现位置：`app/Services/AiWorkflowService.php`（无新增类、无新表）。

## 2. 合法转换（`STEP_TRANSITIONS`，L35 起）

| from | to |
|---|---|
| queued | processing, cancelled |
| processing | completed, awaiting_review, failed, cancelled |
| failed | processing, queued, cancelled |
| awaiting_review | approved, rejected, cancelled |

说明：

- `ai_workflows.status` 的 ENUM **不含** `awaiting_review`；现有业务保持 `workflow.status=completed` + `step.status=awaiting_review`。本版本未改变该约定，也未删除任何现有状态。
- `awaiting_review` 是人工等待态，不是 Worker 执行态；`assertSingleActiveStep()` 将其视为阻断后续自动执行的活动状态，但不计入 `processing` 计数。
- `approved/rejected` 继续由人工审核路径使用；Worker 自动处理不进入这两个状态。

## 3. 步骤级事务边界

| 阶段 | 方法（当前行号） | 事务内容 |
|---|---|---|
| 领取 | `startStep()` L749 | `SELECT ... FOR UPDATE` 工作流；校验 ownership/lock_version/status；`assertSingleActiveStep()`；前置步骤检查；CAS `queued→processing`（写 `execution_id`、`step_attempt`、`started_at`、`step_updated_at`）；写步骤历史；提交 |
| 执行 | `process()` L557 中的事务外阶段 | 仅在此阶段调用 OCR / Provider / 转写；每步执行前 `assertStepRunnable()` L687 复查所有权、工作流状态与 deadline |
| 提交 | `commitStepResult()` L802 | `FOR UPDATE` 工作流；校验 `locked_by`、`lock_version`、步骤 `processing`、`execution_id`、`assertSingleActiveStep($id,$stepId)`；CAS 写终态与业务输出（`input_ref`/`output_ref`/`finished_at`）；写历史与 generation log；提交 |
| 推进 | `advanceWorkflow()` L848 | 确认无 open 步骤；CAS `workflow→completed`；工作流状态历史与 generation log 同事务提交 |
| 失败 | `failStep()` L940 | `processing→failed`（不可重试）或 `processing→failed→queued`（可重试），CAS 工作流状态、历史、generation log 同事务提交 |
| 取消 | `cancel()` L1008 / `cancelOpenSteps()` L1144 | 统一走 `applyStepTransition()`，CAS + 权限校验 + 历史 |
| 恢复 | `recoverExpired()` L388 / `resetStaleProcessingSteps()` L271 | 租约过期恢复仅通过统一状态入口，取消态不会被恢复逻辑覆盖 |

每个步骤完成后**立即**持久化终态；工作流推进与下一步领取只发生在前一步提交成功之后。`process()` 对已处于合法终态的步骤直接跳过，对“无历史、无 step_attempt 的伪造终态”调用 `isStepTerminalStateValid()` L658 拒绝执行，防止跳过真实工作。

## 4. 单活动步骤统一检查

`assertSingleActiveStep(int $workflowId, ?int $expectedProcessingStepId = null)` L708：

1. 查询工作流全部步骤（按 `step_no` 排序）；
2. 统计 `processing` 数量：>1 直接拒绝；
3. 传入期望步骤时，要求唯一的 `processing` 就是该步骤；
4. `awaiting_review` 与其他活动步骤共存视为冲突（人工等待态不能被 Worker 并发推进）；
5. 检查步骤顺序：`processing` 步骤之前不得存在未完成的 `queued` 步骤；
6. 发现非法状态时写入 `Audit::log('ai.workflow.illegal_step_state')` L737，包含 workflow_id / 违规步骤 / 期望值；
7. **只阻止提交，不自动修正未知状态**。

注意：`applyStepTransition()` 内部**不调用**该断言。现有测试会刻意把全部步骤置为 `processing` 以模拟崩溃现场，并直接调用 `applyStepTransition()` 验证恢复语义；若在统一入口内强制断言，恢复路径将不可用。断言放在领取/提交/推进三个业务边界上，既保证正常执行路径的单活动性，又保留崩溃恢复能力。

## 5. 状态转换统一入口

`applyStepTransition()` L295 是唯一允许修改 `ai_workflow_steps.status` 的入口：校验 from/to、合法性、行锁 + CAS（`WHERE id=? AND workflow_id=? AND status=?`）、影响行数、写历史；`execution_id` 由领取/提交边界在行锁内比对（见下节）（`recordStepTransition()` L1081）、记录 `actor_type`/`worker_id`/`execution_id`/`error_code`。

- 完整代码检索确认：`app/Services/AiWorkflowService.php` 中已无 `Db::update('ai_workflow_steps', ...)` 调用；原 v2.1.3 的 5 处绕过（异常路径、取消、取消开放步骤、审核、过期重置）全部收敛到统一入口。
- `context['set']` 不允许覆盖 `status`，只能写业务字段。
- 转换到 `queued` 时清除 `finished_at` 与 `execution_id`，避免旧执行标识残留。

## 6. execution_id fencing

- 每次 `startStep()` 生成新的 `execution_id`（`bin2hex(random_bytes(16))`）。
- `commitStepResult()` / `failStep()` 在提交前再次读取步骤并比对 `workflow_id`、`step_id`、`locked_by`、`lock_version`、`execution_id`、状态；任一不匹配立即回滚并抛出 worker 冲突。
- 旧 Worker 即使完成 Provider 调用后返回，也无法覆盖新 Worker 的结果；旧 `execution_id` 无法重复提交。
- 测试证据：`tests/concurrency/workflow-step-atomicity.php`（旧 execution_id 被拒、伪造终态被拒、历史顺序证明逐步提交）；`tests/concurrency/workflow-race-matrix.php`（5×100 次竞争）。

## 7. 事务与外部调用隔离

- 所有 AI HTTP 请求、文件读写均在 `startStep()` 事务提交之后、`commitStepResult()` 事务开始之前执行。
- 数据库事务内不做上传/下载、不发 Webhook、不调用通知接口。
- 工作流终态 CAS 与状态历史同事务，杜绝“状态已改、历史缺失”。

## 8. 数据库约束取舍

沿用现有唯一键 `(workflow_id, step_no)` 与索引；单活动性由 `FOR UPDATE` 行锁 + CAS + 业务断言保证，未引入 MySQL 8.4 / MariaDB 11 不兼容的部分唯一索引或生成列，未重建步骤表。详见 `10_DATABASE_COMPATIBILITY_REPORT.md`。
