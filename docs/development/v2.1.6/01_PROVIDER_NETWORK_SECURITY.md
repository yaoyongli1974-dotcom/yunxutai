# 阶段 1：Provider 出站网络安全统一化（专项 A）

## 1. 结论

**已实施并通过本地实测（258/258 集成测试、PHPStan level 5 无错误）。**

## 2. 代码变更

### 2.1 新增统一策略入口

- `app/Services/Ai/ProviderNetworkPolicy.php`
  - URL 格式校验、HTTPS 强制（仅 `allowLoopback=true` 时允许 loopback HTTP 字面量，且仅限隔离测试构造参数；无生产环境开关）。
  - 主机/端口校验；URL 凭证拒绝。
  - DNS A + AAAA **全量**解析（`dns_get_record` + `gethostbynamel` 回退），任一条记录命中受限地址即拒绝；DNS 空结果归类 `dns_error`。
  - IPv4 / IPv6 / IPv4-mapped IPv6 / IPv4-compatible 受限地址逐字节判定，覆盖 `0/8`、`10/8`、`100.64/10`、`127/8`、`169.254/16`、`172.16/12`、`192.0/24`、`192.0.2/24`、`192.168/16`、`198.18/15`、`198.51.100/24`、`203.0.113/24`、`224/4`、`240/4`、`::1`、`fc00::/7`、`fe80::/10`、`fec0::/10`、`2001:db8::/32`、`100::/64`、`ff00::/8` 及映射地址。
  - 返回已验证的 `ip`，调用方必须用它建连；`host` 保持原域名用于 TLS 证书/SNI/Host。
  - 禁止重定向；提供脱敏审计（默认关闭，只写 host/port/scheme/类别）。
  - 新增 `get()` 有界 GET 助手（绑定 IP、8 MiB 上限、12 秒总预算），供非 Provider 出站入口复用。
  - 测试可注入 DNS resolver（仅测试用），使 DNS Rebinding / 混合记录可确定性验证。

### 2.2 客户端接入

- `app/Services/Ai/OpenAiClient.php`
  - `request()`：删除本地独立的 scheme/host/port 判断，改调统一策略；底层 `stream_socket_client` 连接 `ip:port` 而非域名，TLS `peer_name`/SNI 仍为原域名。
  - `downloadProviderImage()`：**不再使用 `fopen($url)`**（该方式会让底层自行重新解析 DNS）。改为策略校验后按固定 IP 发起 GET，主 API 与图片下载共用 `readResponseHead()` + `readBody()`（严格头解析、Content-Length/chunked/EOF 三路径实时累计 8 MiB）、显式拒绝 3xx 重定向。
  - 新增 `assertImageBytes()`：MIME、文件签名、实际内容三重校验，空文件/截断文件/伪造 MIME 拒绝；`b64_json` 分支同样校验。
- `app/Services/Ai/ProcessingClient.php`
  - `validateEndpoint()` 改为委托统一策略；删除重复的 `isBlockedHost()` / `isBlockedIp()` 副本。
  - 保留非生产环境下 2 个显式测试域名的 HTTP 兼容，不扩大到 localhost/私网。
- `app/Services/Alert/WebhookChannel.php`
  - 管理员配置的 URL 必须经策略校验；curl 用 `CURLOPT_RESOLVE`、stream 用 `tcp/tls://ip:port` 固定 IP。
  - 增加响应体累计上限、显式禁止重定向、脱敏错误码；修复原 stream 路径 `$http_response_header` 未定义导致的 PHP Warning。
  - 新增第三构造参数 `$allowLoopback`（默认 `false`），仅测试显式传 `true`。
- `app/Controllers/Admin/AiServiceController.php`
  - `models()` 不再 `file_get_contents($baseUrl . '/models')`，改走 `ProviderNetworkPolicy::get()`；错误信息不再回显原始 base_url。
- `app/Services/Ai/ProcessingException.php`（新增）
  - 从 `ProcessingClient.php` 拆出独立文件，修复自动加载在仅引用 `OpenAiClient` / `AiWorkflowService` / 新策略时的类缺失隐患。
- `config/config.php`：新增可选出站审计开关与日志路径（默认关闭）。
- `app/Services/Alert/AlertDispatcher.php`：`sanitizeError()` 白名单增加新错误码。
- `tests/integration/webhook-e2e.php`：loopback 用例显式传 `true`，不削弱任何断言。

## 3. 测试证据

- `tests/integration/provider-ssrf-policy.php`（新增 11 项，接入 `tests/run.php`）：
  - IPv4/IPv6/IPv4-mapped 受限与公网地址正反用例；
  - HTTP 公网、localhost、127/8、192.168/12、10/8、169.254/16、::1、fc00::/7、URL 凭证、非 443 端口、metadata 主机拒绝；
  - 混合公网+内网 DNS 记录、IPv4-mapped 内网记录、DNS 空结果；
  - 目标 IP 固定与 TLS 原域名保留；
  - OpenAiClient 图片下载、Webhook 管理员配置地址、管理端模型拉取均走统一策略，且错误不含密钥。
- 实测命令与结果：
  - `bash bin/test.sh` → `通过：258，失败：0`（`storage/logs/v216_phase_a_tests.log`）。
  - `vendor/bin/phpstan analyse --no-progress` → `[OK] No errors`（`storage/logs/v216_phpstan.log`）。
  - 基线为 247/247，新增 11 项后 258/258；无删除或弱化既有测试。

## 4. 边界与诚实说明

- 目标 IP 固定通过“连接 IP + 原域名 TLS/SNI/Host”实现，下层不再重新解析；这是 PHP stream/curl 环境下可行的 rebinding 防护方式。
- 公网 DNS 真实解析的“同时返回公网与内网 IP”场景通过注入 resolver 做确定性验证；真实 DNS 环境不作伪造声明。
- `Notify.php`、`RespClient.php`、`WechatLogin.php` 属于本地可信配置或固定官方域名，尚未迁移到统一策略，见 `12_KNOWN_LIMITATIONS.md`。
- 图片真实内容校验覆盖 PNG/JPEG/GIF/WebP；未覆盖 AVIF/HEIC，按现有上传白名单不在支持范围。
