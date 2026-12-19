# 45 · G5 生产等价环境盘点与差距（Phase 1 · 工作包 C）

- 执行时间：2026-12-19（+08:00）
- 基线 HEAD：`46c72db977bdf48ff9b32074b3247be767d4ed73`
- 分支：`audit/v3.2.0-release-readiness`
- 性质：只读环境盘点与差距评估；**未部署、未配置生产、未注入故障**

---

## 1. 当前状态

```text
G5 = BLOCKED
REASON = NO_PRODUCTION_EQUIVALENT_ENVIRONMENT
```

无独立的生产等价预发主机/测试域名/HTTPS 证书/生产等价数据库/真实告警接收端/SMTP 测试接收端/独立测试账号。本地开发环境与生产部署结构存在差距。

## 2. 环境差异矩阵（本轮实测修正）

> 说明：`32_G5_PRODUCTION_EQUIVALENT_E2E_REPORT.md` 曾记录“本机未安装 nginx/php-fpm”；本轮实测发现本机已安装并运行 Nginx master 与 php-fpm 8.4 master（系统服务），但**未配置本项目 vhost/HTTPS，也未以生产模式运行应用**。以此处为准。

| 项 | 生产要求 | 当前本机 | 是否等价 |
|---|---|---|---|
| PHP | PHP 8.4（或项目生产版本；当前为 8.4） | PHP 8.4.29 CLI；php-fpm 8.4 进程存在 | 部分（CLI 可用；FPM 未接入项目） |
| 数据库 | MySQL 8.4 / MariaDB 11 独立实例 | 本地 MariaDB 11.8.9，多个开发/测试库共用 | 部分（版本接近；非独立实例） |
| Web Server | Nginx + PHP-FPM（`deploy/nginx.conf`） | nginx 已运行，但为默认配置；项目通过 `php -S` 测试 | 否 |
| HTTPS | `APP_URL=https://...`，TLS 证书 | 无证书；`APP_URL=http://127.0.0.1:8099` | 否 |
| 应用模式 | `APP_ENV=production`、`APP_DEBUG=false` | `APP_ENV=local`、`APP_DEBUG=true` | 否 |
| 静态资源/存储 | 对象存储（真实云）或本地存储 + CDN | 本地磁盘；`STORAGE_DRIVER=local`；无云凭据 | 否（对象存储见 38/30） |
| 队列 Worker | 常驻 `bin/ai-workflow-worker.php` 或 systemd/cron | 未常驻；按需/CI 运行 | 否 |
| Cron | 9 个 systemd timer / cron（`deploy/`） | 无 `storage/logs/cron-*.last`（doctor 警告 9 项无记录） | 否 |
| 邮件 | `MAIL_DRIVER=smtp` + 真实测试接收端 | `MAIL_DRIVER=log` | 否 |
| 告警 | `ALERT_CHANNEL=webhook` 指向真实测试接收端 | 默认 `log`；无 webhook URL/secret；无接收端 | 否 |
| AI Provider | 真实/受控 Provider 或 demo（按测试策略） | demo | 测试限制 |
| Redis | 如启用 `REDIS_URL`；否则 MySQL 限流 | `REDIS_URL` 未配置；`RATE_DRIVER=mysql` | 否（未启用） |
| 会话/安全 | `SESSION_SECURE`、SameSite、CSP/安全头 | HTTP 本地、Cookie 非 secure | 否 |
| 备份 | 每日 cron + 加密 + 异地同步（可选） | 手动 CLI；本地备份实体存在；无 cron | 否 |
| 环境隔离 | 独立测试数据/账号、禁用支付、测试通知接收 | 本地开发库 + demo 支付 + log 通知 | 否 |

## 3. 当前告警能力盘点

内置 14 条规则（`app/Services/Alert/AlertDispatcher::evaluate()`）：

`ai_queue_backlog`、`worker_heartbeat_stale`、`lease_expired`、`ai_failure_rate`、`provider_consecutive_failures`、`provider_timeout_rate`、`processing_stalled`、`database_deadlock`、`database_connection_failure`、`disk_low`、`backup_stale`、`workflow_consistency`、`accounting_reconciliation`、`restore_drill_failed`。

**缺口（对照任务书 §C4）**：

| 告警项 | 现状 |
|---|---|
| API 5xx 异常 | **无内置检测规则**（无 HTTP 探针/5xx 计数告警） |
| 数据库连接异常 | 有 `database_connection_failure`（P0） |
| 数据库容量/连接数异常 | **无内置规则**（指标未采集） |
| Worker 心跳中断 | 有 `worker_heartbeat_stale`、`lease_expired`、`processing_stalled` |
| 队列积压 | 有 `ai_queue_backlog` |
| Cron 未执行 | `doctor.php` 仅警告（`cron-*.last` 超期/缺失），**非告警通道规则** |
| 备份失败 | 有 `backup_stale`；cron-run 失败会调用 alert-dispatcher |
| 文件存储/对象存储异常 | **无内置规则**（`storage-backend-health.php` 需外部调度；`storage-reconcile` 失败经 cron-run 告警） |
| 文件/SHA-256 校验失败 | **无内置规则**（`file-integrity-check.php` 独立 CLI；`HASH_MISMATCH` 仅在恢复演练报告中体现） |
| 迁移长期卡住 | **无内置规则**（`ai_queue_backlog` 仅 AI 工作流；存储迁移/数据库迁移未接入） |
| 磁盘空间不足 | 有 `disk_low` |
| 登录异常/请求激增 | `MetricsCollector` 采集 `login_anomaly_24h`、`permission_denied_24h`，但 **`AlertDispatcher::evaluate()` 未使用** → 无告警规则 |
| 告警投递失败处理 | `AlertStateStore` 有 Outbox/重试/dead/backlog；本地演练 8 条签名投递成功；无真实接收端验证 |

现有本地证据：`docs/releases/v3.2.0/evidence/alert-drill-20261219-result.json`、`-webhook-sink.jsonl`（仅本地 webhook sink，**不能证明生产告警已接通**）。

## 4. 核心 E2E 能力盘点

现有自动化集成套件在本地测试环境覆盖旅程 A–F（592 通过/0 失败，详见 13/19/26 报告）；但全部运行于 `php -S` + 本地 MariaDB + demo Provider + log 邮件 + fake S3，**不是生产等价环境**。

生产等价 E2E 需新增/补齐：

1. 真实 Nginx + PHP-FPM + HTTPS 下的 Web 端到端（登录/CSRF/Session/Secure Cookie/安全头）。
2. 真实 HTTP 层业务旅程 A–F（含文件上传下载、跨端/小程序 Bearer Token）。
3. 真实 SMTP 接收端验证邮件；真实告警 webhook 接收端验证告警。
4. 真实 Worker 常驻 + 9 个定时任务运行记录。
5. 隔离环境的故障演练（DB 不可用、Worker 退出、对象存储不可用、备份失败、API 超时、文件校验失败）与告警接收证据。

## 5. 解除 G5 BLOCKED 所需资源

| 资源 | 说明 |
|---|---|
| 隔离生产等价主机/预发环境 | 独立数据库实例（与生产同版本）、独立目录、独立 `APP_KEY`/`BACKUP_ENCRYPTION_KEY`（随机值，非生产密钥） |
| 测试域名 + HTTPS 证书 | 启用 `APP_URL=https://...`、`SESSION_SECURE`、SameSite |
| Web 运行配置 | 按 `deploy/nginx.conf` 配置 Nginx + PHP-FPM（8.4）+ `deploy/php.ini` |
| 真实对象存储测试桶 | 与 38 报告选型一致（见 G4） |
| 告警测试接收端 | 可接收 webhook 并校验 `X-Alert-Signature`（或部署平台告警能力） |
| SMTP 测试接收端 | 如 MailHog/测试邮箱（仅测试环境） |
| Worker/Cron | 配置 systemd timer 或 `deploy/crontab.example`（9 个任务），记录 `.last` |
| 独立测试账号 | 非生产用户；禁用支付；演示/测试数据 |
| 故障注入与清理授权 | 仅隔离环境；演练后恢复 |

## 6. Phase 2 可先行准备（无资源时）

1. 编写预发部署清单（基于 `docs/deployment.md` 与 `deploy/`），不新建第二套部署方案。
2. 在隔离库/本地用 Nginx + PHP-FPM（本机已安装）做一次配置演练（仅本地测试域名，不改生产，不写真实告警）——需明确标注“本地配置演练，非生产等价验收”。
3. 设计真实告警接收端验证脚本/清单（签名校验、重试、去重、恢复消息）。
4. 设计 HTTP 层 E2E 脚本（基于现有测试框架，复用 `tests/run.php` 的 `api()` 或 curl）。 

## 7. 结论

- **G5 维持 BLOCKED**。本机虽有 nginx/php-fpm 二进制，但未形成生产等价环境；告警有 14 条规则与本地闭环证据，但 6 类要求告警无内置规则，真实告警接收端未接入。
- 未部署生产、未修改生产库、未操作生产存储、未伪造生产 E2E/告警证据。
