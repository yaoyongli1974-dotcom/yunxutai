# v2.1.7 长时间容量报告（03）

执行时间：2026-11-30 06:49 ~ 07:22（Asia/Shanghai，实际 1802 秒）
执行环境：本机 CLI，PHP 8.4.28，MariaDB 11.8.9-MariaDB-0+deb13u1；隔离库 `jidian_test`；Demo/Mock Provider
源码提交：`784ebe15d291220996b27fb8bf0ed3d316b00104`
证据文件：`storage/logs/v217/long-running-report.json`（真实运行产物，被 .gitignore 忽略）及 `storage/logs/v217/long-running-v217-final-r3/` 下 44 轮 stdout/stderr。

## 1. 执行命令与退出码

```bash
DB_DATABASE=jidian_test AI_PROVIDER=demo php tests/concurrency/workflow-long-running.php \
  --duration=1800 --tasks=1000 --workers=8 --tag=v217-final-r3 --crash-injection=require
# 退出码 0，输出：PASS 长时间容量报告
```

## 2. 实测结果

| 项目 | 实测值 |
|---|---|
| `status` | `PASS` |
| `target_version` / `git_commit` | `v2.1.7` / `784ebe15d291220996b27fb8bf0ed3d316b00104` |
| `requested_duration_seconds` / `actual_duration_seconds` | `1800` / `1802` |
| `tasks_per_round` / `workers_per_round` | `1000` / `8` |
| 轮次 | 44 轮，全部 `exit_code=0` |
| `totals.completed` / `failed` / `claimed` | `43806` / `0` / `43807` |
| p95 / p99 峰值 | `71ms` / `87ms` |
| 吞吐量范围 | `24.75 ~ 64.91 tasks/s` |
| `all_invariants_ok` | `true` |
| 数据库版本 / PHP 版本 | `11.8.9-MariaDB-0+deb13u1 from Debian` / `8.4.28` |

`totals.completed` 为各轮 `task_events.completed` 之和（每轮 1000 本轮任务），不是整库累计 `workflow_counts`；`workflow_counts_global` 单列，不参与对账。每轮 `stats_explanation.balanced=true`：`创建数 = 完成事件 + 失败事件 + 未终结数`。第 44 轮在 1800 秒截止时间附近只完成了 806 个任务，如实计入统计。

## 3. 状态机不变量（44 轮均为 0 或空）

`multiple_processing_steps`、`multiple_processing_steps_peak_sampled`、`workflows_claimed_by_multiple_workers`、`open_steps_on_completed_workflows`、`duplicate_execution_submissions`、`terminal_steps_without_history`、`illegal_state_audit_rows` 全部为 0；Worker 退出码除故障注入轮 3 号 Worker 为 -1（SIGTERM，属预期）外均为 0。所有查询按本轮 `input_json` tag 过滤；合法租约恢复的任务（有 `ai.workflow.lease_expired` 审计）从「跨 Worker 领取」计数中排除，并发冲突由独立的不变量检测。

## 4. 故障注入（第 2 轮）

```json
{
  "worker_id": "v214-load-3-v217-final-r3-r2",
  "worker_pid": 3352961,
  "round_tag": "v217-final-r3-r2",
  "crash_injection": "PASS",
  "process_exit_confirmed": true,
  "lease_recovered": true,
  "reclaimed_by_other_worker": true,
  "terminal_state_verified": true
}
```

完整取证（身份核对、SIGTERM 发送、退出时间、租约到期时间、接管 Worker、终态）见 `storage/logs/v217/long-running-report.json` 的 `worker_crash_injection.evidence`；说明见 `02_WORKER_CRASH_INJECTION_REPORT.md`。

## 5. 未覆盖场景（报告内 `not_exercised` 原样记录）

真实 Provider 网络超时、生产 Webhook 不可用/告警风暴、存储卷不可用、磁盘耗尽、系统时间异常、MySQL 8.4（本机仅 MariaDB 11.8.9）、SIGKILL、租约恢复失败后的告警升级与人工介入。

## 6. 缺陷修复记录（P1）

首次 30 分钟运行（提交 `266ec57...`）在首轮即 FAIL：不变量与统计查询覆盖整库历史数据（历史污染导致 completed=1113 > 创建 1000、`workflows_claimed_by_multiple_workers=104`），且 `started_at` 使用硬编码 900 秒偏移。修复为按本轮 tag 精确过滤、Worker 日志按本轮 ID 集合过滤、使用真实脚本启动时间；并通过故障注入冒烟验证在途租约取证后重跑。修复提交为 `784ebe15...`，本报告为该提交的真实运行结果。
