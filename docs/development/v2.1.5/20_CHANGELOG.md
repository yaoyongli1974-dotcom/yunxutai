# v2.1.5 Changelog

Version: v2.1.5
Title: Provider Communication Security, File Asset Governance and Production Operations Hardening

## Provider 通信安全（P0）

- `OpenAiClient`：请求前统一 deadline；连接预算受限；连接后 try/finally 确保关闭；远程明文 HTTP 拒绝；TLS 显式校验；图片抓取改为安全下载。
- 统一 8 MiB 响应上限覆盖 Content-Length / chunked / connection-close；新增重复 CL、CL+TE 冲突、严格 chunk、头数量与长度、状态行等协议防御；新增 `response_too_large` 类别。
- `ProcessingClient`：响应上限与请求文件大小上限分离；超限不可重试；408 归类 `unknown_result`。

## Provider 重试治理（P0）

- `read_timeout`、`total_timeout`、`network_error`、`tls_error`、`unknown_result` 均不可重试；仅 DNS/建连失败保留可重试标志。
- 移除从未生效的 `AI_PROVIDER_MAX_RETRIES` / `AI_PROVIDER_RETRY_BASE_DELAY_SECONDS`，重试预算统一由工作流步骤级配置控制。

## 工作流终态与迁移安全（P1）

- 新增 `assertWorkflowSchemaReady()`，新建工作流前校验必需迁移/表/字段。
- `isStepTerminalStateValid()` 生产环境不再静默放行缺历史表；非生产兼容留审计。
- Doctor 增加必需迁移版本、必需表与必需字段阻断；reconcile 增加三类只读检查。

## 文件资产治理（P0）

- 新增 `bin/file-asset-audit.php --scan --readonly`：A–H 分类、流式 SHA-256、只读报告；实测 1337 文件、415 孤儿、零删除。
- 新增 `bin/file-quarantine.php`：默认关闭、显式文件、审批令牌、哈希双向校验、路径包含校验、审计与回滚；无永久删除能力。
- `.env.example` 补充 `ALERT_*` 文档；ALERT 通道安全与 Retry-After 加固。

## 告警与运维（P1）

- `AlertDispatcher` 有界指数退避 + Retry-After；新增 P0 `database_connection_failure`。
- `WebhookChannel` 显式 TLS/禁重定向、Retry-After 解析、stream 回退；新增真实 HTTP E2E（6 项通过）。

## 测试与发布

- 新增 6 个测试文件与 2 个 Mock 支撑文件，全部接入 `tests/run.php`。
- 本地测试 215 → 247 / 0 失败；PHPStan L5 0 错误；Doctor 完整迁移库 0 阻断、缺迁移库 3 阻断。
- 无新增数据库迁移；无 API 变更；版本号统一更新为 v2.1.5；TAG 待 CI 全绿后创建。

---

## CI 实跑回填（2026-11-29）

GitHub Actions `CI` 运行 `46250803965`（push 事件，head commit `9d76929b6e4560841c98f21344b8642a7a2aae57`），`conclusion=success`。Job 结论：

- `tests (8.4, mysql:8.4)` — success
- `tests (8.5, mysql:8.4)` — success
- `tests (8.4, mariadb:11)` — success
- `tests (8.5, mariadb:11)` — success
- `load-matrix` — skipped（该 job 仅在 `workflow_dispatch` 触发，属容量验证，非四矩阵门禁）

每个 `tests` job 均执行 gitleaks、`bin/secret-scan.sh`、PHP/JS 语法检查、PHPStan level 5、247 项集成测试、迁移状态与可重复执行、Doctor，全部通过。四矩阵门禁已完成；`load-matrix` 容量验证待发布窗口以 `workflow_dispatch` 触发。
