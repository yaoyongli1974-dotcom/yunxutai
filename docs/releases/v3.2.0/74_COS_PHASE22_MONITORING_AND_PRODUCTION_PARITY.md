# 74 · Phase 2.2 COS 监控、告警与生产等价环境（G6）

- 执行时间：2026-12-22T14:49+08:00
- 环境类型：LOCAL（无真实 COS 资源；无真实生产等价环境）
- 代码 SHA：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`
- 测试运行 ID：本地 `jidian_test_v320_phase22`（FAKE）；真实告警投递无（`NOT_RUN`）
- 执行工具：OpenCode

## 1. 结论

```text
G6 = NOT_RUN / PARTIAL（代码规则已存在；真实指标/真实告警/生产等价环境未验证）
cos_monitoring = PARTIAL
real_alert_delivery = NOT_RUN
```

## 2. 监控指标与告警规则现状

已存在的 COS 指标/日志来源：

- `app/Services/StorageOperationLog.php`：结构化 JSONL 操作日志（脱敏：不含 AK/SK、完整签名 URL、私有内容；记录 operation/provider/http_status/provider_error_code/retry_count/duration_ms/result 等脱敏字段）与 `aggregate()` 聚合。
- `bin/cos-diagnose.php`：只读诊断（配置完整性、driver/enabled、incomplete_multipart、stale_multipart、migration_stalled、recent_failures；**不输出密钥**）。本轮本地执行输出见 `68`：`配置缺失（endpoint,bucket,access_key,secret_key） driver=local enabled=no incomplete_multipart=0 stale_multipart=0 migration_stalled=0 recent_failures=1`。
- `app/Services/Monitoring/MetricsCollector.php`（结合 `bin/monitor-snapshot.php`）采集存储指标供告警评估。

`app/Services/Alert/AlertDispatcher.php` 已实现 7 条 COS 相关规则（代码核查）：

| 规则 | 级别 | 阈值/条件 | 对应指标 |
|---|---|---|---|
| `storage_operation_failure` | P1 | `cos_operation_failures > threshold`（默认 5） | COS 操作失败数 |
| `storage_auth_failure` | P1 | `cos_auth_failures > 0` | 401/403/签名错误 |
| `storage_checksum_mismatch` | P0 | `cos_checksum_mismatch > 0` | SHA-256 不一致 |
| `storage_retry_exhausted` | P1 | `cos_retry_exhausted > threshold`（默认 3） | 重试耗尽 |
| `storage_multipart_stale` | P2 | `cos_multipart_stale > 0` | 过期未清理 Multipart |
| `storage_migration_stalled` | P1 | `cos_migration_stalled > 0` | 迁移长期卡住 |
| `storage_orphan_objects` | P1 | `cos_orphan_objects > 0` | 孤儿对象/元数据不一致 |

告警系统具备数据库状态机/Outbox、去重、恢复事件、重试与日志脱敏（既有 Phase 2.1 实现与本地测试）。

## 3. 真实告警投递（NOT_RUN）

| 验收项 | 预期 | 实际 |
|---|---|---|
| 规则触发（真实 COS 故障/指标） | 真实触发 | **NOT_RUN**（无真实 COS 故障与指标源） |
| 真实独立告警接收端收到通知 | 接收端确认 | **NOT_RUN**（无真实 webhook/告警平台凭据；历史本地 webhook sink 演练仅为本地通知链路，不计入真实投递） |
| 投递失败重试 / 去重 / 恢复通知 / 投递失败监控 | 可验证 | 本地自动测试覆盖（`tests/monitoring/alert-closure.php`、Phase 2.1 测试，FAKE），真实环境未测 |

## 4. 自动恢复 Worker 评估

`CosMultipartUploadService::recover()` 已实现条件认领、最大 5 次恢复、失败状态保留、审计事件 `upload.recovery.executed`；**未接入自动 Worker/CLI 定时任务**（当前只能人工/脚本调用）。按任务书 §9.3：本阶段标记 **DEFERRED**，不引入未经验证的新常驻进程；后续可在既有 cron/systemd 框架中以 CLI 命令接入并验证多 Worker 竞争与告警。

## 5. 生产等价环境检查（均 NOT_VERIFIED/BLOCKED）

| 项 | 实际 |
|---|---|
| 独立 vhost | 无（本地 PHP 内置服务器/CLI + MariaDB 本地） |
| HTTPS | 无真实测试域名/证书 |
| 生产模式配置 | 本地 `APP_ENV=local`、`APP_DEBUG=true`、`APP_URL=http://...`、`MAIL_DRIVER=log`、`AI_PROVIDER=demo`、`RATE_DRIVER=mysql` |
| COS 网络连通性 | 未验证（无凭据/未发起真实请求） |
| PHP/Nginx 上传限制 | 仅 `deploy/php.ini` 模板；未在生产等价环境验证 |
| 数据库/文件备份 | 本地合成备份存在；生产等价备份与恢复未验证 |
| 监控接收端/测试账号/密钥管理 | 未提供 |
| 环境差异矩阵 | 本地 vs 生产等价：Web 服务、HTTPS、PHP-FPM/Nginx、多实例、COS、告警接收端、SMTP/微信/Redis 均未等价验证 |

## 6. 缺陷与验收结论

- 新增 P0/P1：无。
- P2：孤儿对象完整分类诊断未实现（`cos-diagnose` 仅计数）；自动恢复 Worker 未接入（DEFERRED）；真实告警通道未配置。
- **G6 NOT_RUN / PARTIAL，生产等价环境 NOT_VERIFIED**；不得将日志/本地 sink 视为真实告警闭环。
