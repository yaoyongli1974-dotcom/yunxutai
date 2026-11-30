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

## 3. GitHub Actions 云端 30 分钟长跑与崩溃恢复（full profile）

- 运行：`46349560000`（`https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000`），SHA `046e6b07a856894220b854fbecdfaf9875fa7c8a`，attempt 1。
- 两个 load-matrix Job 均 `success`；产物内 `long-running-report.json` 均 `status=PASS`、`test_duration=1800`、`failure_reasons=[]`、`git_commit` 与运行 SHA 一致。
- Job `load-matrix (8.4, mysql:8.4)`：崩溃轮次 `b1877c63-73b6-4c6a-b26b-363c8289b0ab`，Worker PID `3788`；`identity_verified=true`、发信号前二次核验 `identity_reverified_before_signal=true`、`process_exit_confirmed=true`、`pid_reuse_detected=false`、`lease_expired_observed=true`（等待 61.165 秒观测到真实过期）、`reclaimed_by_other_worker=true`（Worker `v214-load-6-v218-long-r2`）、`final_invariants` PASS（终态跃迁 1、stuck 0、孤儿终态步骤 0、retry_exceeded 0）。
- Job `load-matrix (8.5, mariadb:11)`：崩溃轮次 `68055b0f-8aa8-44b6-a8c6-842b87b73e3a`，Worker PID `3145`；同样完整通过（`reclaim by v214-load-2-v218-long-r2`，等待 61.656 秒）。
- 共 112 份 `round-report.json`（每个均 UUID v4、`status=PASS`、`failure_reasons=[]`），全局 `completed` 数单报告最高 53674（门禁记录 1800 秒完成 53674）。
- 原始产物：`/tmp/opencode/v218-final-artifacts/load-matrix-8.4-0/ci-load-evidence/…`、`load-matrix-8.5-1/ci-load-evidence/…`（GitHub Actions artifact `load-matrix-8.4-0`、`load-matrix-8.5-1`）。
