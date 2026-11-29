# 告警闭环与恢复通知报告（11）

## 1. 既有能力（ALREADY_FIXED）

`AlertDispatcher`：规则评估 → 观察窗口 → 去重 → 发送 → 结果记录 → 失败重试 → 恢复通知；状态持久化于 `ALERT_STATE_FILE`，投递日志为 JSONL；`sanitize()` 白名单与 `sanitizeError()` 允许列表防止敏感字段外泄。既有 8 项告警测试全部通过。

## 2. 本轮补齐

- `AlertDispatcher::sendWithRetry()`：`max_retries` 上限 10；指数退避 10ms→200ms；尊重 Webhook `retry_after_seconds`，单条上限 2 秒，保证告警失败不阻塞业务 Worker。
- 新增 P0 规则 `database_connection_failure`（`system.db_up === 0`）。
- WebhookChannel：TLS 校验与禁重定向显式化、Retry-After 解析、stream 回退（见 10 号报告）。

## 3. 告警级别与规则

P0：`accounting_reconciliation`、`restore_drill_failed`、`database_connection_failure`。
P1：`worker_heartbeat_stale`、`lease_expired`、`ai_failure_rate`、`provider_consecutive_failures`、`provider_timeout_rate`、`processing_stalled`、`disk_low`、`backup_stale`、`workflow_consistency`。
P2：`ai_queue_backlog`。
指标沿用既有命名（如 `provider_timeout_rate`、`workflow_consistency_anomalies`），未新增重复监控项。

## 4. 去重与恢复实测

既有测试断言：相同告警重复评估不再发送；故障恢复后恰好一条 `status=recovered`；通道 `none` 时 `attempts=3` 且核心 SQL 仍可用；注入 `user_email`/`api_token`/`oral_transcript` 不出现在 JSONL。全部通过。

## 5. 恢复演练

见 `13_BACKUP_RESTORE_DRILL_REPORT.md`：隔离库 PASS，9 阶段 ok，快照差异 0，文件哈希 100%，988 ms。生产库未执行破坏性演练。
