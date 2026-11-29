# Phase 1 · AI 工作流步骤状态机修复报告

## 变更

- `app/Services/AiWorkflowService.php`
  - `applyStepTransition(int $workflowId, int $stepId, string $to, array $context = []): bool`：按 `STEP_TRANSITIONS` 校验；CAS `id+workflow_id+status`；同事务写 `ai_workflow_step_transitions`；`to === from` 返回 false；支持 execution_id/error_code 及白名单列。
  - `process()` 阶段 A：执行 Provider 前 CAS `queued → processing`，写 `step_updated_at/started_at/execution_id` 与历史；阶段 B：同业务结果事务 CAS `processing → completed|awaiting_review`，写 `finished_at/input_ref/output_ref` 与历史。
  - 失败路径沿用既有 catch：按类别写 `failed` 步骤状态与历史，异常继续抛出，不吞错。
  - `resetStaleProcessingSteps()`：领取时把过期 processing 步骤回退 queued（error_code=lease_reclaim）并写历史，避免永久遗留。
  - `reconcileWorkflowStatus()` 增加：`multiple_active_steps`、`step_processing_on_cancelled_workflow`、`step_processing_without_lease`、`step_missing_processing_history`（仅 step_attempt>0，兼容旧数据）、`step_history_status_mismatch`、`terminal_step_without_finished_at`。
- 合法转换表（摘要）：`queued → processing|cancelled`；`processing → completed|awaiting_review|failed|cancelled|queued`；`awaiting_review → approved|rejected`；终态不可再写。

## 崩溃与并发语义

- Phase A 后崩溃：步骤为 processing 且有历史；租约过期后新 Worker 领取时回退 queued，重新执行，旧 execution_id 不能提交。
- Provider 返回后提交前崩溃：事务回滚，幂等键保证不重复生成工作流；测试验证产物不重复。
- 取消与完成竞争：取消需工作流所有者权限；完成态拒绝取消；处理中取消后不能再写完成结果。
- 旧 fencing token：CAS 失败，不覆盖新 Worker 结果。

## 测试与结果

`tests/concurrency/workflow-step-transition.php`（8 项）、`tests/concurrency/workflow-step-crash-recovery.php`（4 项）。
全部通过；`bash bin/test.sh` 总通过 194 / 失败 0。一致性核对器对干净验收库返回 `checked=0 issues=0`。
