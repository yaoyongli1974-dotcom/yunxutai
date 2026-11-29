# v2.1.2 生产运维手册

## 1. 部署前检查

| 项 | 要求 |
|---|---|
| 运行环境 | PHP 8.4 或 8.5；MySQL 8.4 或 MariaDB 11 |
| 配置 | `APP_ENV=production`、`APP_DEBUG=false`、`APP_VERSION=v2.1.2`、`BACKUP_ENCRYPTION_KEY` 已注入（≥16 字节） |
| 迁移 | 部署后执行 `php bin/migrate-v2.php`，确认 `20261129_001` applied（追加表，可重跑） |
| 门禁 | CI 4 组合矩阵 + PHPStan L5 + Secret Scan + Integration + Security + Concurrency 全绿 |
| Doctor | `php -d upload_max_filesize=20M -d post_max_size=25M bin/doctor.php` 无阻断项 |

## 2. 健康检查分层

- **Liveness**：进程存活、PHP-FPM/CLI Worker 可响应；不依赖数据库或 Provider。
- **Readiness**：`bin/doctor.php` 中数据库连接、核心表、迁移状态；未就绪不接流量。
- **Dependency Health**：AI Provider 错误率、磁盘空间、备份目录、Worker 心跳；Provider 临时故障不应导致 Web 服务启动失败（业务非启动必要条件）。

现有 Doctor 已区分“阻断项”与“警告”，不把数据库故障隐藏为健康。

## 3. 监控指标

执行 `php bin/monitor-snapshot.php`（只读，输出 JSON），关键指标：

| 指标 | 含义 | 建议阈值 |
|---|---|---|
| `ai_workflow_queue_depth` | 待处理队列 | 持续 > 100 告警 |
| `ai_workflow_processing_total` | 处理中任务 | 突增且无心跳告警 |
| `ai_workflow_failed_total` / `timeout_total` | 失败/超时累计 | 超时率 > 5% 告警 |
| `ai_workflow_lease_expired_now` | 当前租约过期 | > 0 持续 5 分钟告警 |
| `ai_worker_stale_heartbeat_total` | Worker 心跳陈旧 | > 0 告警 |
| `ai_workflow_review_wait_total` | 待人工审核 | 堆积 > 50 提醒 |
| `ai_provider_error_total` | Provider 错误累计 | 连续增长告警 |
| `ai_workflow_success_rate` | 成功率 | 低于 90% 告警 |

真实测试库快照示例：queue_depth=0，processing=8，completed=7，failed=1，cancelled=7，timeout=2，retry=6，provider_error=1，worker=5，oldest_processing=103s。

## 4. 告警规则（建议接入现有告警通道）

| 告警 | 级别 | 摘要 / 处理建议 |
|---|---|---|
| 队列持续积压 | P2 | 检查 Worker 数量、心跳、Provider 延迟；必要时扩容或临时 `--limit=1` 启动更多 Worker |
| Worker 长时间无心跳 | P1 | 检查进程存活；`recoverExpired()` 会回收租约，确认任务重排 |
| 超时率异常 | P2 | 检查 `workflow_timeout_seconds` / Provider 响应时间 |
| Provider 持续失败 | P1 | 切换 Provider 或检查密钥/网络；避免无限重试（max_retries 已限制） |
| 租约异常过期 | P1 | 检查长任务与心跳周期；默认 Worker 批量=1 |
| 数据库连接异常 | P1 | 按 Doctor readiness 处理，不对外伪装健康 |
| 磁盘空间不足 | P1 | 检查 storage/uploads、backups；磁盘剩余 < 10% 告警 |
| 备份连续失败 | P1 | 检查 `BACKUP_ENCRYPTION_KEY`、磁盘、mysqldump 权限 |
| 恢复验证失败 | P0 | 立即停止依赖该备份；按 `14_ROLLBACK_PLAN.md` 评估 |
| 账务对账不一致 | P0 | 运行 `bin/order-reconcile.php`，人工复核，禁止自动改账 |

告警内容必须脱敏：不含堆栈、密钥、用户内容；只含服务/任务 ID、时间、级别、摘要、建议。

## 5. 日常巡检（只读）

```bash
php bin/doctor.php                              # 健康
php bin/monitor-snapshot.php                    # 指标
php bin/ai-workflow-reconcile.php               # 工作流一致性
php bin/order-reconcile.php                     # 订单对账
php bin/file-integrity-check.php                # 文件完整性（孤儿列人工处理）
php bin/migrate-v2.php --status                 # 迁移状态
```

巡检脚本均为只读；不对生产数据做自动修复。异常项进入人工工单。

## 6. 备份与密钥轮换

- 备份：`php bin/backup.php --keep=14`，每日定时；确认 manifest v2 / `encryption=aes-256-gcm`。
- 验证：`php bin/restore-check.php <备份目录>`，每月一次；完整导入演练每季度一次（隔离环境）。
- 轮换：生成新 `BACKUP_ENCRYPTION_KEY`，设置 `BACKUP_KEY_VERSION=v2`；旧备份继续用旧密钥/版本恢复，至少保留一个轮换周期内双密钥可解。
- 密钥不写入仓库、日志或 manifest；通过密钥管理服务注入。

## 7. 故障恢复流程

1. 确认故障范围（Web / Worker / DB / 存储 / 备份）。
2. 停止受影响写入路径（Worker SIGTERM），避免扩大不一致。
3. 运行只读巡检工具收集证据，保存到工单。
4. 若是代码缺陷 → 按 `14_ROLLBACK_PLAN.md` 回滚；若是数据问题 → 人工复核后制定修复方案，禁止自动改账/删文件。
5. 需要恢复时只在隔离环境导入备份、跑迁移、跑 Doctor 与业务查询，验证通过后切换流量。
6. 事后复盘并记录 RPO/RTO 实际值与目标差距。

## 8. RPO / RTO

| 目标 | 值 | 验证方法 |
|---|---|---|
| RPO | ≤ 24h（可按计划缩短到 1h） | 比较故障时刻与最近成功备份 `created_at` |
| RTO | ≤ 4h | 每季度隔离演练，记录导入+迁移+启动+检查总耗时 |

当前仅完成 restore-check 级验证，完整导入演练未完成；详见 `07_BACKUP_RESTORE_DRILL.md`。

## 9. 发布状态

本轮发布建议为 **CONDITIONAL GO**，条件与未完成项见 `13_RELEASE_ACCEPTANCE_REPORT.md`。
