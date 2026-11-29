# 阶段 7：生产容量与长期运行可靠性（专项 G）

## 状态：真实 1000 任务 / 8 Worker / 30 分钟长跑 PASS（本地 MariaDB 11.8.9）

### 既有基础设施（不重复开发）
- `tests/concurrency/workflow-load-matrix.php`、`workflow-load-worker.php`：本轮直接复用，未重写队列。
- `tests/concurrency/workflow-long-running.php`：本轮新增长跑编排器，按轮次调用上述编排器；第 2 轮真实 `SIGTERM` 终止 `--id=3` Worker，验证剩余 Worker 继续与租约恢复。
- `bin/monitor-snapshot.php`：补齐 `workflow_queue_depth`、`workflow_running`、`workflow_failed`、`workflow_timeout`、`workflow_retry`、`provider_request_total`、`provider_error_total`、`provider_timeout_total`、`provider_unknown_result_total`、`alert_pending_delivery`、`alert_delivery_failed`、`storage_used_bytes`、`storage_orphan_count`、`backup_last_success`、`backup_last_restore_test`、`database_connection_errors`，全部只读且查询失败回退 0，不伪造数据。

### 已完成的真实验证
- 70 秒冒烟（100 任务 / 8 Worker，34 轮）：PASS，Worker 崩溃注入成功，所有并发不变量通过；累计完成量按 Worker `task_events` 统计（修正了初版误用整库累计 `workflow_counts` 的重复计数）。
- 报告结构包含：起止时间、实际持续秒数、每轮任务/Worker 数、完成/失败、P95/P99、吞吐、Worker 崩溃注入结果、并发不变量、明确标注 `not_exercised` 的场景。

### 30 分钟真实长跑结果
- 命令：`DB_DATABASE=jidian_test_v216_long php tests/concurrency/workflow-long-running.php --duration=1800 --tasks=1000 --workers=8 --tag=v216-long`；报告 `storage/logs/v216/long-running-v216-long/long-running-report.json`。
- 起止：2026-11-30T03:18:08+08:00 → 03:48:09+08:00；实际 1801 秒（≥1800 目标）。
- 47 轮，每轮 1000 任务 / 8 Worker；按 Worker `task_events` 统计完成 46656 个、失败 0 个；最大 P95 116 ms、最大 P99 137 ms；吞吐 11.26～55.57 任务/秒。
- 第 2 轮真实 `SIGTERM` 终止 `--id=3` Worker（注入成功），其余 Worker 继续，租约恢复后并发不变量全部通过（`all_invariants_ok=true`）。
- 数据库版本：MariaDB 11.8.9；PHP 8.4.28；Provider=demo（隔离库，无生产数据）。

### 明确未覆盖（不得宣称通过）
- Demo Provider 无真实网络，无法验证真实 Provider 超时。
- 生产 Webhook 不可用与告警风暴、存储卷故障、磁盘耗尽、系统时间异常未在本机注入。
- MySQL 8.4 未在本地执行（本机 MariaDB 11.8.9）；由 CI 四矩阵补齐。

**判定：本地 1000/8/30 分钟容量验证 PASS；生产环境与 MySQL 8.4 容量验证仍为发布阻断项。**
