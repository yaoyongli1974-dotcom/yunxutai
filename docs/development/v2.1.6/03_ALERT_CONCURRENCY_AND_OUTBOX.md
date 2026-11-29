# 阶段 3：告警状态机与多进程并发一致性（专项 C）

## 状态：核心状态机已实施并通过真实多进程测试

### 代码改动
- 新增 Migration `20261129_002_alert_outbox_state_machine.php`：
  - `alert_states`（`dedup_key` 唯一约束、`version` 乐观锁、`status`、`first_fired_at`、`recovered_at`、`last_error`、`pending_recovery`）。
  - `alert_outbox`（`event_id` 唯一、状态/尝试次数/下次重试时间/领取租约/死信状态）。
  - `alert_deliveries`（每次真实投递尝试，`(event_id, attempt)` 唯一，防重试重复入账）。
  - `alert_runtime_state`（Provider 连续失败游标、恢复演练状态）。
  - `alert_ops_log`（人工重投/关闭审计，含操作者与原因）。
- 新增 `app/Services/Alert/AlertStateStore.php`：
  - 评估、状态转换、Outbox 事件写入在同一数据库事务；`dedup_key` 用 `SELECT … FOR UPDATE` 行锁串行化，`version` 做乐观并发校验。
  - 网络投递在事务外领取（条件 UPDATE + version）；结果用短事务回写。
  - 瞬态失败（死锁 1213、锁等待 1205、MariaDB 1020、3572）有界重试 12 次，不丢失事件。
  - 领取租约过期的事件自动回到 `pending`，模拟 Worker 崩溃可恢复。
  - 死信积压由 `backlog()` 如实暴露，通道不可用时绝不显示为已送达。
- `AlertDispatcher::run()` 默认走数据库状态机；只有显式 `--state`（旧版 CLI/测试）才走原文件兼容路径，旧测试与运维脚本未破坏。
- `bin/alert-dispatcher.php` 增加 `--backlog`、`--redeliver=EVENT_ID`、`--close=DEDUP_KEY`、`--actor`、`--reason` 运维入口。
- `WebhookChannel` 的出站安全（专项 A）保持不变。

### 状态集合
`OBSERVING → FIRING → PENDING_DELIVERY → DELIVERED / DELIVERY_FAILED`；恢复侧 `RECOVERED → RECOVERY_PENDING → RECOVERY_DELIVERED`；另有 `CLOSED`（人工关闭）与 Outbox 的 `dead`（死信）。触发事件未完成投递时，恢复事件延后产生，不覆盖未完成任务。

### 真实测试（`tests/concurrency/alert-db-state-machine.php`，全部为真实子进程）
1. 20 进程同时触发同一告警：仅 1 条触发事件、1 次真实送达、状态收敛 `DELIVERED`。
2. 20 进程同时恢复：仅 1 条恢复事件、1 次送达、状态收敛 `RECOVERY_DELIVERED`。
3. 触发与恢复竞争（10+10）：事件不重复、顺序正确、状态不丢失/不倒退。
4. 监控命令重复运行 10 次：仅 1 条有效投递。
5. 通道不可用：重试后进入 `dead` 与 `DELIVERY_FAILED`，`--backlog` 暴露积压；`--redeliver` 可恢复且留审计。
6. 人工关闭：`CLOSED`、清除待投递事件、审计留痕。
7. 脱敏：Outbox 与日志不含令牌/密钥/用户纪念正文。
8. Worker 崩溃故障注入：投掷型通道引发异常，状态与事件已持久化；租约过期后可恢复且不重复生成事件。

### 验证证据
- `bash bin/test.sh` → **267/267 通过**（专项 A 后 258/258；新增 9 项告警并发测试），日志 `storage/logs/v216_phase_c_tests.log`。
- `vendor/bin/phpstan analyse --no-progress` → `[OK] No errors`。

### 仍需注意
- 文件兼容路径只为保持既有脚本与测试，不作为生产多进程方案；生产必须以无 `--state` 的数据库模式运行。
- 真实 Webhook 多进程投递竞争未使用生产 Webhook 验证（需真实端点）；当前用真实 CLI 子进程 + 可控通道覆盖状态与投递竞争。
- 告警阈值仍全部集中在 `config/config.php` 的 `monitoring.thresholds`，未散落硬编码（符合 G.4 的配置要求）。
