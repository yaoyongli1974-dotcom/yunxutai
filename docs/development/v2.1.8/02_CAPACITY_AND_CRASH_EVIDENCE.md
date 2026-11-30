# v2.1.8 容量长跑与 Worker 崩溃恢复原始证据（本地真实运行）

> 本地环境：PHP 8.4.28 / MariaDB 11.8.9 / `APP_ENV=testing`。以下均为实际执行产物，非夹具。
> 原始报告目录：`storage/logs/v218/rounds/<round_id>/round-report.json`、`storage/logs/v218/long-running-v218-local-crash2/`。

## 1. 容量轮次多轮运行与并发隔离

### 1.1 顺序多轮（每轮 UUID 独立）
- 库：`jidian_test_v218_local`；每轮 60 任务 / 2 Worker。
- 轮次：`32cb8028-6150-41c7-bc24-36d3f23ffd0c`、`727a0fd0-59ed-45d0-801b-135599d4950e`、`81a5eb9f-ca53-4a6b-8b7f-72ece8d5084c`、`d1397184-1ce1-4f1a-b965-6111e8d7c21f`、`e66db358-5cc2-47c2-8960-831ff18fbec3`、`f567d5b5-aff1-4bf3-8b7a-d9363b454d28` 等。
- 结果：全部 `status=PASS`、`failure_reasons=[]`；`round_id` 为 UUID v4，全局统计仅作交叉核验。

### 1.2 并发双轮隔离
- 两个轮次在同一数据库并发启动，各自 UUID 不同。
- 修复 `claimStrict()` 轮次过滤前：两轮报告 `FAIL / stats_not_balanced`（`dc2d3d30-353a-4900-9abd-118ba02a39fe`、`f47d13e5-bccc-49ee-8638-b34a6c2d4dd6`）——这是真实的负向证据，证明旧实现会跨轮偷任务。
- 修复后：两轮均 `PASS`，本轮领取数 = 本轮任务数 = 60，未统计对方数据。

### 1.3 长跑中的 1000 任务轮次
- `fdcd91c8-a2d5-421f-85cc-837ef83c02f8`：1000 任务 / 8 Worker，`status=PASS`，`failure_reasons=[]`，`stats_explanation.scope` 为该 UUID 精确匹配。
- `4192c24c-21b1-4270-b452-3a2e5dfeb019`：`FAIL / worker_3_exit_code=-1`——编排器显式终止 3 号 Worker 前的旧报告，后来通过 `AI_WORKER_EXPECTED_CRASH_ID/ROUND` 白名单使“预期崩溃”被显式记录，而非忽略退出码。

## 2. 真实 Worker 崩溃恢复

运行：`php tests/concurrency/workflow-long-running.php --duration=180 --tasks=1000 --workers=8 --tag=v218-local-crash2 --crash-injection=require`（库 `jidian_test_v218_long`）。

- 总体：`LONG_EXIT=0`，`status=PASS`，`failure_reasons=[]`，时长 180 秒，2 轮。
- 崩溃轮次 `fdcd91c8-a2d5-421f-85cc-837ef83c02f8` 的 `worker_crash_injection` 证据：
  - `worker_id=3`，真实 `worker_pid=3602025`；
  - `identity_verified=true`（round_id / PID / 脚本 / 进程 starttime / boot_id / 命令行一致）；
  - `process_exit_confirmed=true`（`/proc/<pid>` 确认退出，非模拟状态）；
  - `pid_reuse_detected=false`，`lease_recovered=true`；
  - `lease_expired_observed=true`、`premature_recovery_blocked=false`（先观测到租约真实过期才调用 `recoverExpired()`）；
  - `reclaimed_by_other_worker=true`、`terminal_state_verified=true`；
  - `final_invariants.status=PASS`：`terminal_transitions=1`、`stuck_processing=0`、`orphan_terminal_steps=0`、`retry_exceeded=0`。
- 结论：完整生命周期（启动登记 → 真实领取 → 真实终止 → 确认退出 → 租约过期 → 他人重领 → 终态核验）均有进程级证据，未伪造崩溃成功。
