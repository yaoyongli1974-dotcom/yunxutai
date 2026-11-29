# v2.1.4 生产运维手册

## 1. 版本与组件

- 版本：`v2.1.4`（`app/bootstrap.php` `APP_VERSION`，`config/config.php` `app.version`）
- Worker：`bin/ai-workflow-worker.php`（systemd 单元 `deploy/ai-workflow-worker.service`）；旧 `bin/ai-worker.php` 仅处理 AiJob
- 告警：`bin/alert-dispatcher.php` + `app/Services/Alert/AlertDispatcher.php`
- 指标：`bin/monitor-snapshot.php`
- 灾备：`bin/backup.php`、`bin/restore-check.php`、`bin/restore-drill.php`
- 巡检：`bin/doctor.php`、`bin/file-integrity-check.php`

## 2. 上线步骤

1. 备份数据库与上传目录（`bin/backup.php`，配置 `BACKUP_ENCRYPTION_KEY`）。
2. 部署代码，确认 `APP_VERSION=v2.1.4`。
3. `php bin/migrate-v2.php --status`：全部 applied（本轮无新增迁移）。
4. `php bin/doctor.php`：无阻断项。
5. 启动 Worker；观察首批任务步骤历史是否逐步写入。
6. 确认告警通道配置：`ALERT_*` 阈值、Webhook 或日志通道可用。

## 3. Provider 参数

| 环境变量 | 默认 | 作用 |
|---|---:|---|
| `AI_PROVIDER_CONNECT_TIMEOUT` | 10s | DNS/TCP/TLS 连接阶段 |
| `AI_PROVIDER_READ_TIMEOUT` | 60s | 单次读取等待 |
| `AI_PROVIDER_TOTAL_TIMEOUT` | 90s | 总预算，且不超过步骤预算 |
| `AI_PROVIDER_MAX_RETRIES` | 2 | 仅可重试类别生效 |
| `AI_PROVIDER_RETRY_BASE_DELAY` | 2s | 指数退避基数 |

## 4. 日常监控

- 队列积压、Worker 心跳、租约过期、失败率、Provider 连续失败/超时率、processing 长期运行、死锁、工作流一致性均为可配置告警规则；阈值见 `config/config.php` `monitoring.thresholds`。
- 监控账号需具备 `SHOW GLOBAL STATUS` 权限，否则死锁指标恒为 0（漏报）。
- 出现 `ai.workflow.illegal_step_state` 审计行：立即暂停 Worker，导出该工作流步骤与历史，人工核查，禁止自动修正。
- 出现 `database_deadlock`：记录 `Innodb_deadlocks` 值与关联任务 ID，确认 CAS 是否安全回滚。

## 5. 常见故障

| 现象 | 处理 |
|---|---|
| 步骤长期 processing | 检查 `lease_until` / `heartbeat_at`；过期由 `recoverExpired()` 安全回队；必要时重启 Worker |
| 旧 Worker 结果被拒 | 正常 fencing 行为；确认 `execution_id` 不匹配日志，勿手工覆盖 |
| 用户取消后任务仍执行 | 检查 `status='cancelled'` 与 `owns()`；属于 P0，立即停 Worker 并按回滚方案处理 |
| Provider 超时率告警 | 检查 `AI_PROVIDER_*` 与 Provider 健康；不可重试错误不会重复请求 |
| 孤儿文件增长 | 使用 `bin/file-integrity-check.php --all` 只读巡检；清理需人工审批 |

## 6. 备份与恢复

- 备份每日执行并保留manifest HMAC/AES-256-GCM 校验；恢复演练按 `12_BACKUP_RESTORE_VERIFICATION.md` 每季度至少一次。
- 生产 RTO ≤4h / RPO ≤24h 为目标，需在生产环境实测；本机演练数据不外推。

## 7. 安全

- 不得在日志、审计、API 响应中出现 API Key、Worker 令牌、绝对路径、`execution_id`、异常堆栈或隐私正文。
- 家庭成员权限由 `Policy` 统一处理；撤销授权后相关工作流经统一状态机取消。
- 孤儿文件禁止自动删除；清理需先备份后审批。
