# v2.1.4 并发测试报告（实测）

## 1. 环境

- 执行时间：2026-11-29（Asia/Shanghai）
- 主机：x86_64，12th Gen Intel Core i7-1260P，16 vCPU，15 GiB 内存（采样时可用约 4.3 GiB）
- PHP：8.4.28（CLI，pcntl 可用；本机无 curl 扩展，CLI curl 可用）
- 数据库：**MariaDB 11.8.9-MariaDB-0+deb13u1**（隔离库 `jidian_test_v214_load_*`，每档 `--fresh --demo` 重建）
- Provider：`demo`（本地 Mock，无真实付费请求）
- 不可用：MySQL 8.4、PHP 8.5（本机未安装，见 `19_KNOWN_LIMITATIONS.md`）

## 2. 测试组成

1. `tests/concurrency/workflow-step-atomicity.php`：4 项断言（逐步历史顺序、多 processing 拒绝+审计、旧 execution_id 拒绝、伪造终态拒绝）。
2. `tests/concurrency/workflow-race-matrix.php`：5 类 ×100 次（重复领取、取消竞争、租约恢复、旧 Worker 回写、步骤转换竞争），共享一个隔离 family。
3. `tests/concurrency/workflow-load-worker.php` + `workflow-load-matrix.php`：真实多进程 Worker 压测；Worker 使用 `claimStrict()` + `process()`，编排器通过 `/proc` 采样负载/内存、通过 `SHOW GLOBAL STATUS` 采样数据库连接数，并每 100ms 采样同时 processing 步骤数。

## 3. 竞争测试结果

| 场景 | 次数 | 结果 | 验证内容 |
|---|---:|---|---|
| 重复领取竞争 | 100 | 通过 | 仅一个 Worker claim 成功，`lock_version` 递增 |
| 取消竞争 | 100 | 通过 | 取消后 Worker 回写被 fencing 拒绝，工作流保持 cancelled |
| 租约过期恢复 | 100 | 通过 | 过期 processing 安全回队，历史完整 |
| 旧 Worker 回写 | 100 | 通过 | 旧 `execution_id` 被拒，无覆盖 |
| 步骤状态转换竞争 | 100 | 通过 | 无非法转换、无步骤历史丢失 |

补充断言（原子性文件）：`ai_workflow_step_history` 顺序证明第一步终态在第二步领取前提交；`ai.workflow.illegal_step_state` 审计行在多 processing 场景真实写入；伪造终态（无历史、无 step_attempt）被拒绝执行。

## 4. 压测矩阵（实测数据，非估算）

| Workers | Tasks | 完成 | 失败 | 平均 ms | P50 | P95 | P99 | Max | 吞吐/s | DB 连接峰值 | 多 processing 峰值 |
|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 1 | 100 | 100 | 0 | 8 | 6 | 16 | 19 | 22 | 121.80 | 2 | 0 |
| 2 | 200 | 200 | 0 | 9 | 8 | 13 | 15 | 17 | 116.96 | 3 | 0 |
| 4 | 500 | 500 | 0 | 11 | 11 | 15 | 17 | 18 | 94.48 | 5 | 0 |
| 8 | 1000 | 1000 | 0 | 15 | 14 | 18 | 37 | 56 | 68.78 | 9 | 0 |

原始 JSON：`storage/logs/v214/load-1w-100.json`、`load-2w-200.json`、`load-4w-500.json`、`load-8w-1000.json`；逐任务日志：`storage/logs/v214/load-*/worker-*.jsonl`。

## 5. 不变量（四档全部为 0）

- 同时存在多个 processing 的步骤（结束检查 + 100ms 采样峰值）：0
- 同一工作流被多个 Worker 领取：0
- completed 工作流仍存在 open 步骤：0
- 重复执行提交：0
- 终态步骤缺少历史：0
- 非法状态审计行：0（竞争测试中的故意违规场景除外，那里预期写入审计）
- Worker 退出码非 0：0

重试数四档均为 0（Mock Provider 全部一次成功，无重试触发）；死锁次数 0（无 `SQLSTATE 40001` 记录）；租约过期次数 0（压测窗口内无过期）。

## 6. 资源

8 Worker / 1000 任务档：系统 load 峰值 2.53，单 Worker RSS 峰值约 31.5 MB，数据库连接峰值 9。机器 CPU/内存规格见第 1 节。压测用时约 3 秒（8w 档，含 0.634s 种子数据），全部任务完成。

## 7. 结果判定

重复领取 0、非法转换 0、旧 Worker 覆盖 0、多 processing 0、历史丢失 0、数据不一致 0、未授权写入 0 —— 满足任务书 6.5 验收标准。详细 8 Worker / 1000 任务数据见 `06_EIGHT_WORKERS_LOAD_TEST.md` 与 `07_THOUSAND_TASKS_LOAD_TEST.md`。
