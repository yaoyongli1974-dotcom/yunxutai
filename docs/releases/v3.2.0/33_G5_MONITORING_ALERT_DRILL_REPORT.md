# 33 · G5 监控与告警演练报告

- 执行时间：2026-12-19（+08:00；本地演练证据来自 2026-12-19 09:08 +08:00）
- 基线 SHA：`096f140194407dc5a496e1acb0b3a849e47339a5`
- 执行工具：OpenCode（代码审查 + 本地隔离演练证据核对；未在生产等价环境执行）

---

## 1. 结论

```text
RESULT=BLOCKED（生产等价环境告警闭环）
LOCAL_VERIFIED（本地隔离告警链：规则评估 → 去重 → HMAC 签名 webhook 投递 → 恢复通知）
```

- **生产告警机制状态：未接入/未完成端到端验证**（当前本地 `.env` `ALERT_CHANNEL` 未配置为真实接收端，无真实 webhook 凭据；本机无生产 cron 运行记录）。
- 本地隔离演练证明最小可用告警链工作正常（`evidence/alert-drill-20261219-result.json`、`evidence/alert-drill-20261219-webhook-sink.jsonl`），**不能替代生产告警接收端与值班流程验证**。
- 任务书 §6.3 要求的 12 类告警中：6 类有内置规则（本地规则/演练覆盖），4 类无内置规则，2 类仅有间接检测（doctor/CLI），见 §2。
- G5 保持 **BLOCKED**。

## 2. 12 类告警逐项核查（T04.3）

告警机制：`Agent\Services\Alert\AlertDispatcher`（`evaluate` → 数据库状态机 + Outbox 或文件兼容模式）→ 通道（`log` 默认 / `webhook` / `none`）。Webhook 请求体为 JSON，含 `X-Alert-Signature: HMAC-SHA256(secret, body)`（仅配置 `ALERT_WEBHOOK_SECRET` 时）；SSRF 防护拒绝回环/私网（仅测试可显式 `allowLoopback`）。去重键 `dedup_key = substr(sha256(rule),0,16)`。

| # | 任务书要求故障 | 规则/检测 | 阈值/条件 | 渠道 | 本地演练/测试 | 状态 |
|---|---|---|---|---|---|---|
| 1 | API 5xx 异常 | **无内置规则**（无 HTTP 可用性/5xx 指标采集） | — | — | 无 | **NOT BUILT-IN** |
| 2 | 数据库连接失败 | `database_connection_failure`（P0） | `system.db_up=0`（`MetricsCollector` 执行 `SELECT 1` 失败） | log/webhook | 本地演练触发并签名投递 firing + recovered（09:08:12） | 本地已验证 |
| 3 | 数据库容量或连接异常 | 仅 `database_deadlock`（P1，`Innodb_deadlocks/Deadlocks` > 0）；**无连接数/容量阈值规则** | 死锁计数 | log/webhook | `tests/monitoring/alert-closure.php` 覆盖死锁；连接数/容量未覆盖 | 部分 |
| 4 | Worker 长时间无心跳 | `worker_heartbeat_stale`（P1） | `ai_worker_stale_heartbeat_total > 0` | log/webhook | 规则存在（代码审查）；本地自动化测试未专门断言该规则 | 规则存在，未演练 |
| 5 | 队列积压 | `ai_queue_backlog`（P2） | `ai_workflow_queue_depth > 100`，持续 5 分钟 | log/webhook | `alert-closure.php`：触发、去重、恢复、重试、脱敏 | 本地已验证 |
| 6 | Cron 未执行 | 无 alert 规则；`bin/doctor.php` 检查 `storage/logs/cron-<job>.last` 超过 2 倍周期输出**警告**（不推送） | 2×周期 | 无（仅 CLI/日志） | 本地 `doctor` 警告 9 项无记录 | **无推送告警** |
| 7 | 备份失败 | `backup_stale`（P1）；`deploy/cron-run.sh` 在 `bin/backup.php` 非 0 退出时调用 `alert-dispatcher` | 最近备份年龄 > 26h | log/webhook | 本地演练 `backup_stale`（100h）触发并签名投递 firing + recovered | 本地已验证 |
| 8 | 文件存储异常 | **无内置指标/规则**；仅有 `bin/storage-reconcile.php` / `bin/storage-backend-health.php` CLI 与 `cron-run.sh` 失败兜底 | — | cron-run 失败时调用 alert-dispatcher | 无专门规则；`storage-reconcile` 本地可用但无告警闭环验证 | **NOT BUILT-IN** |
| 9 | 迁移任务长期卡住 | **无内置规则**；`StorageMigrationService` 有 `retryable_failed`/`manual_review_required` 状态与 `--status` CLI | — | — | 无 | **NOT BUILT-IN** |
| 10 | SHA-256 校验失败 | **无内置告警规则**；`bin/file-integrity-check.php`、`bin/restore-drill.php --inject=HASH_MISMATCH` 可检出（`E_FILE_HASH`） | — | — | restore-drill 故障注入本地检出（`docs/reviews/evidence/v3.2.0/restore-drill-inject-HASH_MISMATCH-FAIL.json`）；无告警推送 | **检测有，告警无** |
| 11 | 磁盘空间不足 | `disk_low`（P1） | `system.disk_free_percent < 10` | log/webhook | 本地演练 `disk_free_percent=2.5` 触发并签名投递 firing + recovered | 本地已验证 |
| 12 | 登录异常或异常请求激增 | **无告警规则**；`MetricsCollector` 采集 `login_anomaly_24h`/`permission_denied_24h` 但 `evaluate()` 未使用；`RateLimiter` 仅限流 | — | — | 无 | **NOT BUILT-IN** |

其他已存在规则（未在 12 项中单列）：`lease_expired`（P1）、`ai_failure_rate`（P1）、`provider_consecutive_failures`（P1）、`provider_timeout_rate`（P1）、`processing_stalled`（P1）、`workflow_consistency`（P1）、`accounting_reconciliation`（P0）、`restore_drill_failed`（P0）；`tests/monitoring/alert-closure.php` 覆盖 normal/processing_stalled/provider_timeout_rate/database_deadlock/lease_expired/queue backlog 的去重、恢复、重试、脱敏；本地演练额外触发 `restore_drill_failed`（P0，`alert_runtime_state.restore_drill.status=FAIL`）。

## 3. 本地告警闭环演练证据（2026-12-19 09:08:12 +08:00）

- 环境：隔离测试库 `jidian_test_v320`（数据库状态机 + Outbox）；本地 webhook 接收端 `127.0.0.1:8199`（仅演练脚本显式 `allowLoopback`）；脚本 `/tmp/opencode/alert_drill_run.php`（一次性，未入库）。
- 证据文件：
  - `docs/releases/v3.2.0/evidence/alert-drill-20261219-result.json`
  - `docs/releases/v3.2.0/evidence/alert-drill-20261219-webhook-sink.jsonl`（8 条，全部 `sig_ok=true`）
- 结果：

| 场景 | 触发时间 | 接收时间 | 告警内容 | 送达 | 重复 |
|---|---|---|---|---|---|
| 磁盘不足（disk_free_percent=2.5） | 09:08:12 | 09:08:12（elapsed 40.4 ms） | P1 `disk_low` value=2.5 threshold=10 | firing + recovered | 否 |
| 备份过期（100h） | 09:08:12 | 09:08:12（17.13 ms） | P1 `backup_stale` value=100 threshold=26 | firing + recovered | 否 |
| 数据库连接失败（db_up=0） | 09:08:12 | 09:08:12（20.7 ms） | P0 `database_connection_failure` | firing + recovered | 否 |
| 恢复演练失败（runtime state FAIL） | 09:08:12 | 09:08:12（6.98 ms） | P0 `restore_drill_failed` value=1 | firing + recovered | 否 |
| 历史残留 `lease_expired` 恢复 | 09:08:12 | 09:08:12 | P1 `lease_expired` recovered | recovered | 否 |

- 告警丢失 0；重复告警 0；签名校验失败 0；演练后已复位 `alert_runtime_state.restore_drill=ok` 并清理演练规则 `alert_states` 行。
- 局限：该演练只证明本地链路（规则→去重→HMAC webhook→恢复），**不能证明生产告警接收端、值班响应和外部监控接入**。

## 4. 故障演练（T04.4）状态

| 演练 | 本地测试/CI 证据 | 生产等价环境 |
|---|---|---|
| 数据库不可用 | 本地演练以 `db_up=0` 注入触发 `database_connection_failure` P0；`ProductionPreflight::database()` 可检出 | BLOCKED |
| Worker 退出/崩溃 | CI `load-matrix` 30 分钟含 Worker 崩溃注入 success；`lease_expired` 规则与测试 | BLOCKED（仅本地/CI） |
| 队列停止消费 | `ai_queue_backlog` 本地单测触发（持续时间窗口） | BLOCKED |
| 对象存储不可用 | fake S3 故障注入测试（适配器层）；无告警规则 | BLOCKED（真实云 G4） |
| 备份任务失败 | `backup_stale` 本地演练；`cron-run.sh` 失败调用 alert-dispatcher 代码路径 | BLOCKED（本机无 cron 运行记录） |
| API 超时 | 无内置检测/告警规则 | BLOCKED/未实现 |
| 文件校验失败 | restore-drill `HASH_MISMATCH` 本地检出（`E_FILE_HASH`）；无告警推送 | BLOCKED |

## 5. 解除阻断所需资源与后续动作

1. 生产等价环境：真实 `ALERT_CHANNEL=webhook`（企业微信/钉钉/Slack/自建告警网关等）与 `ALERT_WEBHOOK_URL`/`ALERT_WEBHOOK_SECRET`（经 Secret 注入），以及值班接收人。
2. 配置 9 个 cron/systemd 任务并验证 `storage/logs/cron-<job>.log/.last` 与 `doctor` 无超期警告。
3. 在生产等价环境依次注入并验证 12 类故障（至少覆盖有内置规则的 6 类 + 明确登记无内置规则的 4 类由外部探测/补充脚本承接），记录：触发条件、阈值、检测方式、渠道、触发/接收时间、恢复条件、是否重复、能否定位业务对象。
4. 对无内置规则的 4 类（API 5xx、文件存储异常、迁移卡住、SHA 校验失败）+ Cron 未执行 + 登录异常，明确采用外部探针/调度失败告警，或列入后续版本开发（本轮不扩大范围）。

## 6. 是否影响生产发布

**是**。G5 的告警闭环未在生产等价环境验证，**BLOCKED**。
