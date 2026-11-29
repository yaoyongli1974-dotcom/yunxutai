# Phase 2 · Web 单任务领取报告

## 变更

- 新增 `AiWorkflowService::claimOneById(int $workflowId, string $workerId): ?array`
  - 事务 + `SELECT ... FOR UPDATE`；仅校验并锁定指定 workflow_id。
  - 校验 queued/failed、run_after、retry_count、deadline；CAS `status → processing`；`lock_version+1`；生成 fencing 与 lease；写 `ai_workflow_status_history`（note=claim_one）。
  - 已完成/已取消/processing（他人持有）/不可领取时返回 null，不产生租约残留。
- `app/Controllers/AiWorkshopController.php::runWorkflow()`：改为 `claimOneById($id, 'web-'.uid)` → `process($id, workerId, lock_version)`；null 抛 RuntimeException。
- `process()` 中 `claim($workerId,1000)` 已移除；后台 Worker 继续 `claimStrict()`，默认批量 1。

## 测试

`tests/concurrency/web-claim-single.php` + `web-claim-child.php`（6 项）：
1. Web 领取 A 不影响 B；2. A 被他人领取不可抢占；3. 完成/取消态不可重领；4. 领取失败无残留；5. Web 与后台 Worker 并发仅一个合法所有者；6. 重复提交只产生一个执行实例。全部通过。

结论：Web 单任务入口与后台批量 Worker 已彻底分离。
