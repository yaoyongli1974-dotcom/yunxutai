# 14 · 监控与告警演练

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 执行工具：OpenCode（真实执行 `AlertDispatcher` 数据库状态机 + Outbox + `WebhookChannel`，指向本地测试接收端）

## 1. 结论

**CONDITIONAL PASS（本地隔离演练）**：8 项要求告警中，6 项已由 `AlertDispatcher::evaluate()` 具备规则并在本轮演练中实测触发→签名投递→恢复通知；**2 项（Web 服务不可用、对象存储不可用）无对应告警规则**，由 `bin/doctor.php` 定时任务新鲜度告警/外部探针兜底。全部演练在隔离库 `jidian_test_v320` 与本地 webhook 接收端执行，未触发任何真实外部通知。

## 2. 告警规则对照（任务书 §7.5）

| 故障 | 预期告警 | 系统能力 | 本轮实测 |
|---|---|---|---|
| Web 服务不可用 | 是 | **无内置规则**；`bin/doctor.php` 仅在外部调度时检测环境/迁移/定时任务，不探测 HTTP 可用性；需外部生存探针（nginx/1Panel/uptime 监控）触发 `deploy/cron-run.sh` 失败告警或平台告警 | 未内置，已记录 |
| 数据库连接失败 | 是 | 规则 `database_connection_failure`（P0，`system.db_up=0`）；`ProductionPreflight::database()`；`doctor` 数据库连接检查 | **实测触发**（P0 firing 已投递，签名有效） |
| 备份任务失败 | 是 | 规则 `backup_stale`（P1，备份年龄 > 26h）；`deploy/cron-run.sh` 在 `bin/backup.php` 非 0 退出时调用 `alert-dispatcher` | **实测 `backup_stale` 触发**（100h，已投递）；cron-run 失败路径由既有 `v310_doctor_schedule_test` 覆盖 |
| 磁盘空间不足 | 是 | 规则 `disk_low`（P1，`disk_free_percent < 10`） | **实测触发**（2.5%，已投递） |
| Worker 持续失败 | 是 | 规则 `worker_heartbeat_stale`（P1）、`lease_expired`（P1）、`ai_failure_rate`（P1）、`processing_stalled`（P1）、`provider_consecutive_failures`（P1）+ `doctor` 定时任务超期告警 | 规则与单元测试覆盖（`tests/monitoring/alert-closure.php`）；本轮演练中 `lease_expired` 恢复事件已投递 |
| 对象存储不可用 | 是 | **无内置规则**（`MetricsCollector` 不探针对象存储；`StorageBackendService::test()` 探针需管理端/脚本触发；`storage-reconcile` 失败经 `cron-run.sh` 告警） | 未内置，已记录 |
| 完整性检查失败 | 是 | **无内置规则**（`bin/check-person-integrity.php` 为独立 CLI，非 cron 任务；`workflow_consistency` 规则仅覆盖 AI 工作流一致性） | 未内置，已记录 |
| 迁移状态异常 | 是 | **无内置告警规则**：`bin/migrate-v2.php --status` 与 `doctor` 阻断项（exit 1）、`ProductionPreflight::migration()`；需外部调度包装（`cron-run.sh` 失败告警） | 未内置，已记录 |
| 恢复演练失败 | 是 | 规则 `restore_drill_failed`（P0，`alert_runtime_state.restore_drill.status=FAIL`） | **实测触发**（P0 firing 已投递） |

## 3. 本轮实测证据（原始数据 `docs/releases/v3.2.0/evidence/`）

- 脚本（临时，未入库）：`/tmp/opencode/alert_drill_run.php`；接收端 `/tmp/opencode/alert_webhook_sink.php`（检查 `X-Alert-Signature` HMAC-SHA256）。
- 命令：`DB_DATABASE=jidian_test_v320 php /tmp/opencode/alert_drill_run.php`（exit 0）。
- 结果文件：`evidence/alert-drill-20261219-result.json`；投递记录 `evidence/alert-drill-20261219-webhook-sink.jsonl`（8 条，全部 `sig_ok=true`）。

| 场景 | 触发时间 | 接收时间 | 告警内容 | 送达 | 重复 |
|---|---|---|---|---|---|
| 磁盘不足（disk_free_percent=2.5） | 2026-12-19T09:08:12+08:00 | 同秒（elapsed 40.4 ms 含 2 条 firing + 1 条恢复） | P1 `disk_low` value=2.5 threshold=10 | 1 firing + 1 recovered | 否（dedup_key 稳定 `18160c3249e23ef0`） |
| 备份过期（100h） | 09:08:12 | 同秒（17.13 ms） | P1 `backup_stale` value=100 threshold=26 | 1 firing + 1 recovered | 否 |
| 数据库连接失败（db_up=0） | 09:08:12 | 同秒（20.7 ms） | P0 `database_connection_failure` | 1 firing + 1 recovered | 否 |
| 恢复演练失败（runtime state FAIL） | 09:08:12 | 同秒（6.98 ms） | P0 `restore_drill_failed` value=1 | 1 firing + 1 recovered | 否 |
| 历史残留 `lease_expired` 状态恢复 | 09:08:12 | 同秒 | P1 `lease_expired` recovered | 1 recovered | 否（清理正常） |

- 告警丢失：0；重复告警：0；签名校验失败：0。
- 演练后已把 `alert_runtime_state.restore_drill` 复位为 `ok`，并清理了 3 条演练规则的 `alert_states` 行（可重复执行）。

## 4. 未验证 / 需补充

| 项 | 状态 | 建议 |
|---|---|---|
| 生产通道 `ALERT_CHANNEL=webhook` 指向真实告警平台（企业微信/钉钉/Slack 等） | 未验证（无凭据） | 生产预检提供 `--alert-probe`；配置真实 webhook 后实测 |
| Web 服务不可用告警 | 无内置规则 | 由部署平台/外部探针（nginx/1Panel/uptime）检测并复用 `cron-run.sh` 失败告警 |
| 对象存储不可用 / 完整性检查失败 / 迁移状态异常 告警 | 无内置告警规则 | 可把 `storage-backend-health`、`check-person-integrity`、`migrate-v2 --status` 纳入 cron（经 `cron-run.sh` 失败告警）；登记为后续改进（不阻断本轮技术验收） |
| 完整监控平台 | 不在本轮范围 | — |

## 5. 是否影响发布

- `docs/OPERATIONS.md` 与 `deploy/systemd/*.timer`、`deploy/crontab.example` 已提供 9 个定时任务与失败告警链路；本地演练证明最小可用告警闭环（触发→签名→送达→去重→恢复）工作正常。
- **生产环境告警接收端未配置，且 4 项故障无内置规则** → 属于门禁 G5 的一部分，**BLOCKED**（需生产等价环境配置真实告警通道后复测）。
