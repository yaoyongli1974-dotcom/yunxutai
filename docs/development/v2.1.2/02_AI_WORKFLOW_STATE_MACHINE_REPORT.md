# v2.1.2 AI 工作流状态机治理报告

## 1. 结论

AI 工作流步骤状态机与工作流级状态转换在 v2.1.1 已有基础（`STEP_TRANSITIONS`、CAS 步骤更新、`ai_workflow_step_transitions`）；本轮补齐了三处真实缺口：

1. 工作流完成/失败写入未检查影响行数（0 行被当作成功）。
2. 工作流级状态变化缺少独立、与业务更新同事务的历史表。
3. 系统级取消（超时/授权撤回）只取消工作流，未同步关闭步骤。

全部为追加式整改，未删除或改写历史迁移，未改变既有 API。

## 2. 状态转换定义（保持既有业务模型）

`app/Services/AiWorkflowService.php::STEP_TRANSITIONS`（第 34–45 行）：

| 原状态 | 允许目标状态 |
|---|---|
| queued | processing, cancelled |
| processing | completed, awaiting_review, failed, cancelled, queued（重试回队列） |
| failed | processing, cancelled |
| awaiting_review | approved, rejected |
| completed / skipped / cancelled / approved / rejected | 无（终态） |

- `queued` 不能直接进入 `completed`/`awaiting_review`；执行前必须经 `claimStrict()` 转为 `processing`。
- 人工审核产物步骤进入 `awaiting_review`，审核只能由 `reviewStep()` 从该状态转出。
- 完成、失败、取消、超时互斥由数据库 CAS 条件保证。

## 3. 关键实现与证据

### 3.1 领取即记录历史（claimStrict）

`claimStrict()` 以 `FOR UPDATE SKIP LOCKED` 选取 `queued`/`failed` 行，CAS 条件包含状态、run_after、retry_count、deadline，要求影响行数 === 1；成功后回读 `lock_version` 作为 fencing token，并写入 `ai_workflow_status_history(from=<原状态>, to=processing, actor=worker)`。

### 3.2 完成采用 CAS 且拒绝 0 行

`process()` 成功事务：

```php
$finalUpdated = Db::update('ai_workflows', [...], 
    "id = ? AND status = 'processing' AND locked_by = ? AND lock_version = ?",
    [$id, $workerId, $lockVersion]);
if ($finalUpdated !== 1) {
    throw new RuntimeException('工作流完成状态写入冲突，拒绝提交旧结果');
}
self::recordWorkflowStatusTransition($id, 'processing', 'completed', [...]);
```

步骤 CAS（`id = ? AND status = ?`）同样要求 `=== 1`；步骤更新、`ai_workflow_step_transitions`、工作流更新与工作流状态历史全部在同一事务，任一失败全部回滚。因此不会出现“主表已更新但历史缺失”或“历史写入成功但主表未更新”。

### 3.3 失败路径同事务且检查影响行数

失败事务内先 `SELECT status ... FOR UPDATE`，要求状态为 `processing` 且 `owns()` 通过；步骤失败更新与工作流失败更新均检查 `=== 1`，并写入 `processing → queued|failed` 历史（含 error_code、retry 备注）。旧 Worker 在租约失效后 `owns()` 返回 false，事务直接返回，不写入任何结果。

### 3.4 用户取消（cancel）

- `cancelled` → 幂等返回（不递增版本、不重复写历史）。
- `queued`/`failed`/`processing` → 单事务内 `FOR UPDATE` + CAS（`status` + `lock_version`），影响行数必须为 1。
- `completed`/`awaiting_review`/`approved`/`rejected` → 422 拒绝。
- 同一事务内取消步骤（CAS）并写步骤历史，同时写工作流历史 `from → cancelled`（actor=user）。

### 3.5 系统级取消同步步骤

`recoverExpired()` 的授权撤回与全局超时分支改为事务化：工作流 CAS 取消 + 工作流状态历史 + `cancelOpenSteps()`（把 queued/failed/processing/awaiting_review 步骤 CAS 置 cancelled 并写历史）原子提交。租约过期重排分支保留步骤状态以便合法重试（`failed → processing`）。

### 3.6 只读一致性核对

新增 `AiWorkflowService::reconcileWorkflowStatus(?int $workflowId = null): array`，只读检查：

- completed 但存在未完成必需步骤 / output_json 为空；
- cancelled 但仍持有 lease 或存在可写步骤；
- failed 但 retry_count 低于上限（应处于 queued）；
- awaiting_review 但无对应步骤；
- 有历史记录的工作流终止态缺少对应状态历史；
- 终态步骤缺少步骤转换历史。

命令行入口：`php bin/ai-workflow-reconcile.php [workflowId]`，输出 JSON 与 `checked=N issues=M`，存在问题时退出码 1。

新增迁移：`database/migrations/20261129_001_workflow_status_history.php`（`CREATE TABLE IF NOT EXISTS ai_workflow_status_history`），可重复执行，兼容旧数据；`recordWorkflowStatusTransition()` 在表不存在时静默跳过，保证新旧版本混合部署窗口兼容。

## 4. 测试证据

- `tests/run.php` P1 既有测试：success → awaiting_review、重复审核 409、伪造 completed 被拒、取消后步骤 cancelled + 历史、状态 API。
- P1 新增测试：`取消采用状态 CAS 且幂等；完成态拒绝取消；历史与一致性核对完整` — 覆盖二次取消幂等、完成后取消被拒且状态不变、旧 fencing token 提交被拒、复核无问题。
- C2 既有测试：取消后旧 fencing token 无法写回结果。
- `bash bin/test.sh`：最后一次完整运行见 `12_CI_FINAL_REPORT.md`；新增测试随主套件执行。

## 5. 未解决/限制

- 迁移前创建的历史工作流没有工作流级状态历史；核对器仅对已有历史记录的工作流检查该项，避免历史数据误报。
- 演示数据与故障注入测试会刻意制造异常状态（例如 workflow 8/14/21），这些属于测试夹具而非运行缺陷，需在专用验收环境中区分。
