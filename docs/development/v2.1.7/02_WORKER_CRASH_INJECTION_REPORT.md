# v2.1.7 Worker 故障注入与租约恢复报告（02）

更新时间：2026-11-30（Asia/Shanghai）
证据提交：`784ebe15d291220996b27fb8bf0ed3d316b00104`

## 1. 实现改造

| 文件 | 改造点 |
|---|---|
| `tests/concurrency/workflow-load-worker.php` | 新增 `--round-tag`、`--pid-file`；原子写入身份文件（worker_id、PID、脚本绝对路径、轮次 tag、启动时间）；空闲时周期性调用既有 `AiWorkflowService::recoverExpired()`；故障注入轮次支持 `AI_WORKER_KEEP_ALIVE=1`，3 号 Worker 首任务支持 `AI_WORKER_SLOW_FIRST_TASK=1` 的 800ms 在途持有 |
| `tests/concurrency/workflow-load-matrix.php` | 启动后立即收集 Worker 身份并写出 `worker-registry.json`；`complete` 字段反映收齐情况；统计与不变量全部按本轮 `input_json` tag 过滤 |
| `app/Release/WorkerCrashInjection.php` | 新增可测试内核：`readRegistry()` / `verifyIdentity()` / `signalAndWait()` / `inspectLeaseRecovery()`；身份核对同时检查 PID、脚本路径、轮次 tag、worker_id；`posix_kill(SIGTERM)` 后轮询 `/proc/<pid>/status` 与 `proc_get_status()` 确认真实退出；只通过 `recoverExpired()` 回收，不直接改库 |
| `tests/concurrency/workflow-long-running.php` | `--crash-injection=require|off`；第 2 轮执行注入；最终 PASS 纳入故障注入与恢复证据；报告记录完整过程 |

不再使用 `pgrep -af` 模糊匹配 + `kill -TERM` 作为成功依据。身份无法确认时不发送信号，注入直接 FAIL。

## 2. 真实执行证据（隔离库 `jidian_test`，Demo Provider）

一次完整的 320 秒故障注入冒烟运行（2026-11-30 06:41:32 ~ 06:46:52，8 Worker × 200 任务，仅用于验证注入链路；不替代 30 分钟正式容量运行）实证：

```json
{
  "worker_id": "v214-load-3-v217-crash-smoke3-r2",
  "worker_pid": 3342713,
  "round_tag": "v217-crash-smoke3-r2",
  "crash_injection": "PASS",
  "identity_verified": true,
  "in_flight_workflow_id": 5584,
  "process_exit_confirmed": true,
  "signal_method": "posix_kill(SIGTERM)",
  "signal_sent": true,
  "exit_detected_at": "2026-11-30T06:41:36+08:00",
  "lease_expired_at": "2026-11-30T06:42:36+08:00",
  "lease_recovered": true,
  "reclaimed_by_other_worker": true,
  "reclaim_evidence": {
    "source": "status_history",
    "worker_id": "v214-load-7-v217-crash-smoke3-r2",
    "at": "2026-11-30 06:42:38"
  },
  "terminal_state_verified": true,
  "terminal_status": "completed"
}
```

关键事实：被终止 Worker 在被杀前确实持有 workflow 5584 的 processing 租约（`lease_until=2026-11-30 06:42:36`）；租约自然到期后审计 `ai.workflow.lease_expired` 从 0 增到 1；另一健康 Worker（编号 7）通过既有领取路径重新执行并使其终态为 `completed`；矩阵报告中该轮 `multiple_processing_steps=0`、`duplicate_execution_submissions=0`、`illegal_state_audit_rows=0`。

该冒烟运行整体 `status=FAIL` 的唯一原因是任务数为 200，不满足脚本对「完整轮次 ≥1000 任务」的要求；故障注入字段本身为 PASS。

正式 30 分钟运行（2026-11-30 06:49 ~ 07:22，1000 任务 × 8 Worker × 1800 秒）的注入结果同样为 PASS：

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

完整统计见 `03_LONG_RUNNING_CAPACITY_REPORT.md`。

## 3. 安全边界

- 仅 `^jidian_test(_[a-z0-9_]+)?$` 隔离库允许执行；注入工具额外核对 `config('db.database')` 与请求库一致。
- 信号只发给注册表中经四项身份核对的 PID，不按命令行模糊匹配。
- 注入后检查子进程退出；测试进程退出码、日志与 JSON 证据均保留。
- 不修改业务状态、不伪造事件、不跳过 Worker 执行。

## 4. 自动化覆盖

`tests/integration/v217-release-evidence.php` 验证：进程身份无法确认时不执行 kill 且注入 FAIL；容量报告中故障注入失败/退出码非零/时长不足时不变量 FAIL。全部实际执行通过。

## 5. 未验证 / 局限

- SIGKILL、OOM、宿主机失联场景 NOT_VERIFIED。
- 租约恢复失败后的告警升级与人工介入路径 NOT_VERIFIED。
- 真实生产 Provider 下的故障注入 NOT_VERIFIED（仅 Demo Provider）。
