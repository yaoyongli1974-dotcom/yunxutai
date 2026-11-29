# Phase 1/2/8 · Worker 并发与竞争报告

## 已验证的真实并发场景

- 两个 Worker 同时开始同一步骤：仅一个成功进入 processing（CAS + 唯一状态）。
- 租约过期接管：旧 Worker 的 step 被回退 queued，新 Worker 接管；旧 execution_id 提交失败。
- Web 与后台 Worker 并发领取同一任务：`proc_open` 真实子进程，仅一个合法所有者。
- 完成 vs 取消：完成态拒绝取消；处理中取消后完成写入被拒。
- 事务中断：步骤结果与两份历史全部回滚（真实 DB 事务）。
- Provider 返回后提交失败：幂等键保证不重复生成工作流和产物。
- 重复提交：同一幂等键仅一条工作流。

## 测试文件

`tests/concurrency/workflow-step-transition.php`、`workflow-step-crash-recovery.php`、`web-claim-single.php`、`web-claim-child.php`；均纳入 `bash bin/test.sh`（总 194 通过 / 0 失败）。

## 未覆盖

8 Worker 高并发压测、1000 条工作流压力场景见 `08_PERFORMANCE_REPORT.md`（BLOCKED，无专用压测环境）。
