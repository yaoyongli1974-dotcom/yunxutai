# Provider 通信安全与总超时报告（02）

## 1. 结论

ALREADY_FIXED + PARTIAL → 本轮补齐后**通过**。v2.1.4 已有 connect/read/total 三档配置，但总 deadline 在连接建立后才计算，DNS/TCP/TLS 未纳入统一预算。

## 2. 改动

- `app/Services/Ai/OpenAiClient.php`
  - `request()` 在任何 IO 前计算绝对 deadline；连接预算为 `max(1, min(connectTimeout, remaining))`；连接后的全部阶段共享该 deadline。
  - 连接至响应解析全过程置于 `try/finally`，异常路径 `@fclose` 关闭连接。
  - 远程明文 HTTP 直接 `validation_error`；TLS `verify_peer`/`verify_peer_name` 为真且 `allow_self_signed=false`。
  - `read_timeout` 与 `total_timeout` 改为 `retryable=false`（请求可能已送达）。
  - 新增 `downloadProviderImage()`：仅 HTTPS（本地回环除外）、禁凭证、禁重定向、TLS 校验、流式 8 MiB 上限与 deadline。
- `app/Services/Ai/ProcessingClient.php`
  - curl 超时沿用统一配置；`read_timeout`/`network_error`/`tls_error` 改为不可重试。

## 3. 限制（诚实声明）

PHP 流套接字的 DNS 解析由 libc 控制，无法严格保证 DNS 阶段受 deadline 约束；本地透明 TCP 代理使真实建连超时场景不可复现（沿用 v2.1.4 BLOCKED 记录）。本轮不宣称"总超时完全覆盖 DNS"。

## 4. 证据

`tests/integration/provider-http-security.php` 与既有 `provider-timeout-matrix.php`；`storage/logs/v215_full_tests.log` 中 232 项 Provider 阶段全通过。
