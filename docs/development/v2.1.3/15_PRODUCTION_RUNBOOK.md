# v2.1.3 生产运行手册

## 部署前检查

- 确认 v2.1.3 代码与配置；`APP_VERSION=v2.1.3`；`APP_DEBUG=false`、`APP_ENV=production`。
- 配置 `BACKUP_ENCRYPTION_KEY`（丢失则备份不可恢复）、告警通道（`ALERT_CHANNEL`、`ALERT_WEBHOOK_URL`/secret 或 log）。
- 执行 `php bin/doctor.php`，必须无阻断项。

## 备份与升级

1. `php bin/backup.php --keep=20`（加密）；`php bin/restore-check.php <backup>` 验证。
2. 部署代码；`php bin/migrate.php`（幂等，追加式迁移，无需本轮新增）。
3. 灰度启动 Worker：`php bin/ai-workflow-worker.php --limit=1`，观察日志与租约。
4. 扩容 Worker 前确认批量租约管理；默认保持 1。

## 日常巡检

- AI 队列：`php bin/monitor-snapshot.php`；告警闭环：`php bin/alert-dispatcher.php`。
- 工作流一致性：`php bin/ai-workflow-reconcile.php`（退出 1 表示有问题）。
- 文件完整性：`php bin/file-integrity-check.php --json`（孤儿只列入人工清单）。
- 账务：`php bin/order-reconcile.php`。
- 备份验证：`php bin/restore-check.php`；周期性执行 `bin/restore-drill.php` 到隔离库。

## 灾备恢复（隔离演练 / 真实事故）

使用 `bin/restore-drill.php` 流程：认证 → 解密 → 隔离库导入 → 文件恢复 → 哈希校验 → 迁移检查 → Doctor → 业务抽查 → 报告。真实事故时由运维在隔离环境验证后按审批切换，禁止生产直接 DROP/TRUNCATE。

## 故障处置与上报

Worker 卡死：检查租约/心跳，终止旧进程后由 `recoverExpired()` 回收；不要手工改步骤状态。告警风暴：检查去重 state 文件与通道日志。安全事件：保留审计日志与哈希证据，按 SECURITY.md 上报。
