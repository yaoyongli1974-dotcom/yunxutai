# v2.1.4 监控与告警闭环报告

## 1. 复用与增强

复用 `app/Services/Alert/AlertDispatcher.php`、`bin/alert-dispatcher.php`、`bin/monitor-snapshot.php`，未重写告警引擎。本轮补充了此前缺失的规则与可配置阈值：

| 告警 | 状态 | 阈值配置 |
|---|---|---|
| 队列积压 `ai_queue_backlog` | 已有规则 + firing/去重/恢复/重试/脱敏测试 | `ALERT_QUEUE_DEPTH` |
| Worker 心跳陈旧 `worker_heartbeat_stale` | 已有规则 | `ALERT_WORKER_HEARTBEAT_MINUTES` |
| 租约过期 `lease_expired` | 已有规则；本轮新增 firing 测试（带 5 分钟观察窗口） | `ALERT_LEASE_EXPIRED_MINUTES` |
| 工作流一致性 `workflow_consistency` | 已有规则；指标由 `MetricsCollector` 从数据库实时计算（collections 已有断言） | `ALERT_CONSISTENCY_ANOMALIES` |
| 失败率 `ai_failure_rate` | 已有规则 | `ALERT_FAILURE_RATE` |
| Provider 连续失败 `provider_consecutive_failures` | 已有规则 | `ALERT_PROVIDER_CONSECUTIVE_FAILURES` |
| **Provider 超时率 `provider_timeout_rate`** | **本轮新增规则**：`timeout_total / (completed+failed)` 超过阈值触发 | `ALERT_PROVIDER_TIMEOUT_RATE`（默认 0.05） |
| **processing 长期不结束 `processing_stalled`** | **本轮新增规则**：读取 `ai_workflow_oldest_processing_seconds` | `ALERT_PROCESSING_STALLED_SECONDS`（默认 900s） |
| **数据库死锁 `database_deadlock`** | **本轮新增规则**；`monitor-snapshot.php` 采集 InnoDB `Innodb_deadlocks`（兼容 MySQL 8.4 回退 `Deadlocks`） | `ALERT_DEADLOCK_TOTAL`（默认 0） |
| 磁盘/备份过期/账务对账/恢复演练失败 | 已有规则 | 对应 `ALERT_*` 环境变量 |

所有阈值均写入 `config/config.php` 的 `monitoring.thresholds`，支持环境变量覆盖，未降低既有阈值。

## 2. 新增测试

`tests/monitoring/alert-closure.php` 新增 `V214：processing 长期运行 / Provider 超时率 / 死锁 / 租约过期告警可触发`：通过真实 CLI 子进程注入快照、临时状态文件与日志，逐条断言 `firing` 记录真实送达（delivered=true）且 dedup_key 稳定。

完整套件结果见 `storage/logs/v214/tests-final5.log`（全部通过）。指标采集白名单与告警事件脱敏由既有 `V213` 测试保护。

## 3. 指标采集

`bin/monitor-snapshot.php` 新增 `ai_workflow_deadlock_total`；既有 `ai_workflow_timeout_total`、`ai_workflow_oldest_processing_seconds`、`ai_workflow_lease_expired_now` 均被新规则消费，不再是“采集但忽略”。采集失败退出 1，正常退出 0。

## 4. 告警闭环说明

AlertDispatcher 仍遵循：规则评估 → 持续时间观察 → 去重 → 发送（失败重试）→ 状态记录 → 恢复通知。新增规则沿用同一闭环，不是只写日志；dedup 基于规则名 SHA-256 前 16 位。事件经 `sanitize()` 白名单处理，不携带原始指标或敏感字段。

## 5. 残余限制

- `workflow_consistency` 规则存在且指标实时计算，但没有专门的 firing 注入测试（依赖真实数据库构造不一致数据会污染测试库）；记为 PARTIAL，不声称完整闭环。
- 生产 Webhook 通道未在本轮测试（测试使用 log channel）；生产接入需在部署环境按运维手册配置。
- 死锁指标依赖 `SHOW GLOBAL STATUS` 权限；生产监控账号需授予相应权限，否则采集到 0（不会误报，但会漏报）。
