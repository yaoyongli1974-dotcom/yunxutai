# 云叙台 v2.1.6 阶段 0：真实基线审查（00）

日期：2026-11-29｜执行目录：`/mnt/data/project/jidian`

## 1. 仓库状态（实测）

| 项目 | 实测结果 |
|---|---|
| 当前分支 | `main` |
| HEAD | `86374495b1007e9a72e670d83170cbefe0cc740d`（与任务书指定基线完全一致） |
| 工作区 | 修改前干净；基线之后无新增提交，无需保留/合并外部提交 |
| 最近提交 | `8637449` docs(v2.1.5) CI 四矩阵证据回填；`9d76929` v2.1.5 功能基线 |
| PHP | 8.4.28 |
| 数据库客户端 | MariaDB 11.8.9（本地仅 MariaDB；MySQL 8.4 需 CI 验证） |
| 基线测试 | `bin/test.sh` → 247 通过 / 0 失败（`storage/logs/v216_baseline_tests.log`） |
| PHPStan | level 5（配置文件启用），基线干净 |

结论：基线真实可用，可以直接在其上做增量加固；没有需要保留的后续提交。

## 2. 既有能力（v2.1.5 已实现，禁止重复开发）

- Provider HTTPS/TLS、连接/读取/总超时、8 MiB 响应体统一限制、严格 HTTP 头解析。
- `ProcessingClient::validateEndpoint()`：DNS A/AAAA 全量校验、受限 IP 拒绝、`CURLOPT_RESOLVE` 固定 IP。
- AI 异常分类与不可重试规则；`AiWorkflowService` 步骤状态机、租约、崩溃恢复、协调脚本 `bin/ai-workflow-reconcile.php`。
- 文件资产 A-H 只读审计、SHA-256、审批令牌隔离/回滚（`bin/file-asset-audit.php`、`bin/file-quarantine.php`）。
- Webhook TLS、禁重定向、Retry-After、HMAC 签名；告警日志通道与恢复通知。
- Doctor、Migration 状态闸门、备份/恢复演练脚本、四矩阵 CI（`.github/workflows/ci.yml`）。

## 3. 真实文件/函数映射清单

### 3.1 出站网络入口（全仓搜索：curl_init / curl_exec / fopen / file_get_contents / stream_socket_client / dns_get_record / gethostbyname）

| 文件 | 位置 | 性质 | 本轮处理 |
|---|---|---|---|
| `app/Services/Ai/OpenAiClient.php` | `request()`、`downloadProviderImage()` | Provider 主链路 + 图片下载 | 已统一接入新策略 |
| `app/Services/Ai/ProcessingClient.php` | `validateEndpoint()`、`recognize()` | OCR/ASR Provider | 已改为复用新策略 |
| `app/Services/Alert/WebhookChannel.php` | `send()`、`sendViaStream()` | 告警 Webhook | 已统一接入新策略 |
| `app/Controllers/Admin/AiServiceController.php` | `models()` | 管理端拉取模型列表 | 已改为统一有界请求 |
| `app/Core/Notify.php` | `stream_socket_client` | 站内通知投递 | 本地配置目标，待后续统一 |
| `app/Core/Kv/RespClient.php` | `stream_socket_client` | Redis 协议客户端 | 本地可信配置，待后续统一 |
| `app/Api/WechatLogin.php` | `file_get_contents` | 固定微信 Endpoint | 固定官方域名，待后续统一 |
| `app/Services/AiStudioService.php` | `file_get_contents($source/$path)` | 本地文件读取 | 非网络出站 |
| `bin/*`（backup/restore/install/migrate 等） | 本地文件 IO | 离线工具 | 非网络出站 |

### 3.2 告警状态

- `app/Services/Alert/AlertDispatcher.php`：`loadState()` / `saveState()` 基于 `monitoring.state_file` JSON 文件 + `LOCK_EX`；读—判断—投递—写不是同一事务。
- `app/Services/Alert/WebhookChannel.php`：curl 与 stream 两条传输路径。
- `bin/alert-dispatcher.php`：计划任务入口。
- 数据库当前无 `alert_states` / `alert_deliveries` / outbox 表（`database/migrations/` 全量清单已核对）。

### 3.3 文件访问

- `app/Core/Storage.php`（本地存储与读取）、`bin/file-asset-audit.php`、`bin/file-quarantine.php`、`bin/file-integrity-check.php`、`bin/archive-cleanup.php`。
- 上传/下载/删除 API 分散在 `app/Controllers/` 与 `app/Api/`，尚未形成统一路径安全服务。

### 3.4 测试入口

- 唯一入口：`tests/run.php`（由 `bin/test.sh` 启动测试服务器与 `jidian_test` 数据库）。
- 专项测试位于 `tests/integration/`、`tests/concurrency/`、`tests/monitoring/`，全部通过 `require` 接入主入口。
- 本轮新增 `tests/integration/provider-ssrf-policy.php` 并接入 `tests/run.php`。

### 3.5 迁移清单

`database/migrations/` 共 39 个迁移文件（20261027_verification.sql 起，至 20261129_001_workflow_status_history.php）。本轮未新增迁移。

## 4. 本轮结论

基线确认完成，允许进入阶段 1。实际实施范围见 `01_PROVIDER_NETWORK_SECURITY.md`；未完成项在 `12_KNOWN_LIMITATIONS.md` 与 `13_RC_MASTER_ACCEPTANCE_REPORT.md` 中如实列明，不将未运行项标记为 PASS。
