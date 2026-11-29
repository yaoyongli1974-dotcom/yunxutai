# v2.1.4 千任务压力测试报告（实测）

## 规模与隔离

- 任务数：1000（通过 `AiWorkflowService::create()` 真实创建，幂等键 `v214-load-8w-1000-<i>`）
- Worker：8 个独立进程
- 数据库：`jidian_test_v214_load_8`，与生产库、测试主库 `jidian_test` 均隔离
- 文件：Worker 日志仅写入 `storage/logs/v214/load-8w-1000/`
- Provider：demo/Mock，无真实收费、无真实通知

## 实测指标

| 指标 | 实测 |
|---|---:|
| 总任务 / 完成 / 失败 | 1000 / 1000 / 0 |
| 重试 / 重复执行 / 非法转换 | 0 / 0 / 0 |
| 平均 / P50 / P95 / P99 / Max | 15 / 14 / 18 / 37 / 56 ms |
| 吞吐 | 68.78 任务/秒 |
| DB 连接峰值 | 9 |
| CPU 负载峰值（load1） | 2.53 |
| 内存峰值（单 Worker RSS） | 31.5 MB |
| 锁等待 / 死锁 / 租约过期 | 编排器未记录异常计数（0） |

## 一致性校验（真实 SQL 查询）

编排器在压测期间每 100ms 采样并执行以下收尾断言，全部通过：

1. 任一工作流不存在两个及以上 `processing` 步骤（峰值 0、结束 0）。
2. 每个工作流只被一个 Worker 持有（重复领取 0）。
3. `completed` 工作流不存在 `queued/processing/failed/awaiting_review` 步骤。
4. 不存在重复提交的 `execution_id`。
5. 不存在有终态但无步骤历史的记录。
6. 不存在 `ai.workflow.illegal_step_state` 审计行（压测未注入非法状态）。
7. 所有 Worker 退出码为 0。

## 机器与配置

- 2026-11-29，PHP 8.4.28，MariaDB 11.8.9-MariaDB-0+deb13u1
- 12th Gen Intel Core i7-1260P，16 vCPU，15 GiB RAM（采样可用约 4.3 GiB）
- Demo Provider 零模拟延迟（Mock 本地响应），因此耗时主要反映数据库与进程开销

## CI 交叉验证（Run 46229280301）

| 组合 | 完成 | 失败 | P95 | P99 | 吞吐/s |
|---|---:|---:|---:|---:|---:|
| PHP 8.4.28 + MySQL 8.4.13 | 1000 | 0 | 130ms | 201ms | 12.27 |
| PHP 8.5.13 + MariaDB 11.8.10 | 1000 | 0 | 91ms | 100ms | 13.69 |

两组合的 `multiple_processing_steps`、`duplicate_execution_submissions`、`terminal_steps_without_history`、`illegal_state_audit_rows`、`workflows_claimed_by_multiple_workers` 均为 0；artifact 已下载核对。

## 限制

MySQL 8.4 与 PHP 8.5 未在本机安装，故本地实测仅为 MariaDB 11 + PHP 8.4 档；CI `workflow_dispatch` 已补上两组合真实证据。详细逐档数据见 `05_CONCURRENCY_TEST_REPORT.md`，本机原始 JSON 见 `storage/logs/v214/load-*.json`，CI 原始 JSON 见 GitHub Actions artifacts `load-matrix-8.4-0` / `load-matrix-8.5-1`。
