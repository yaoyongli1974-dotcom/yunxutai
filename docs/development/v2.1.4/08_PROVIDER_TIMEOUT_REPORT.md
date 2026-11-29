# v2.1.4 Provider 超时、异常分类与幂等报告

## 1. 实现变更

| 文件 | 变更 |
|---|---|
| `config/config.php` | 新增 `ai.provider_connect_timeout_seconds`（10）、`provider_read_timeout_seconds`（60）、`provider_total_timeout_seconds`（90，且不超过步骤预算）、`provider_max_retries`（2）、`provider_retry_base_delay_seconds`（2） |
| `.env.example` | 新增 5 个 `AI_PROVIDER_*` 配置项 |
| `app/Services/Ai/AiClientFactory.php` | 将连接/读取/总超时传入 `OpenAiClient` |
| `app/Services/Ai/OpenAiClient.php` | 用 `stream_socket_client` 实现显式连接超时（TLS 握手包含在连接阶段）、`stream_set_timeout` 读取超时、`microtime` 总预算；手工 HTTP/1.1 解析支持 Content-Length 与 chunked；分类异常：connect_timeout / read_timeout / total_timeout / network_error / auth_error / rate_limited / server_error / invalid_response / empty_content |
| `app/Services/Ai/ProcessingClient.php` | 统一使用配置中的 CURLOPT_TIMEOUT / CONNECTTIMEOUT / 低速限制；curl errno 28 区分连接与读取超时；可扩展可重试类别 |

总预算约束：`provider_total_timeout_seconds = min(配置总超时, step_timeout_seconds)`，避免 Provider 总时长超过工作流 deadline。

## 2. 真实 Mock 测试

`tests/integration/mock-provider-server.php` 为本地 PHP 内置 HTTP 服务路由，支持 `ok / invalid_json / empty / http401 / http429 / http500 / http503 / slow(3s) / hang(10s) / truncated`。请求日志只记录 `auth_present`、`auth_length`（不记录密钥或正文）。`tests/integration/provider-timeout-matrix.php` 已在 `tests/run.php` 注册，随完整测试套件执行。

| 测试 | 场景 | 实测结果 |
|---|---|---|
| Provider 成功响应与分类 | 200 + 合法 JSON | 通过 |
| 非法 JSON / 空响应 / 响应中断分类 | invalid_json / empty / truncated | 通过（invalid_response / empty_content / 网络类分类） |
| HTTP 429/500/503/401 分类 | 限流/服务端/鉴权 | 通过（rate_limited / server_error / auth_error） |
| 读取超时 | Mock 延迟 3s，读取预算 1s | 通过（read_timeout，约 1s 触发） |
| 总超时 | 读取预算 10s，总预算 2s | 通过（total_timeout，约 2s 触发；`readChunk()` 将每次 `fread` 等待限制在剩余总预算内） |
| 连接失败分类 | 关闭的本地端口 | 通过（network_error / connect_timeout） |
| 密钥与隐私脱敏 | 异常文本 + Mock 请求日志 | 通过（密钥与隐私正文均未出现） |
| 重试分类 | `ProcessingClient::isRetryable()` | 通过（仅可重试类别进入重试） |

完整套件证据：`storage/logs/v214/tests-final5.log`（211+ 项全通过，含上述 8 项）。

## 3. 幂等与收费风险

- `AiWorkflowService::create()` 使用幂等键，重复提交只生成一条工作流（已有测试覆盖）。
- 步骤 `execution_id` 每次执行生成，提交时强校验；旧执行结果不能覆盖新结果（见 `04_WORKER_FENCING_AND_CRASH_RECOVERY.md`）。
- Provider 请求不放在数据库事务内；超时/失败分类明确，`不可重试`类别不会盲目重发。
- 当前 Provider 不提供稳定幂等键；偶发“请求已发出但响应丢失”的结果保持不确定分类，不伪装为成功（已知限制，见 `19_KNOWN_LIMITATIONS.md`）。

## 4. 环境限制：真实连接超时（BLOCKED）

本机存在透明 TCP 代理：`192.0.2.1`、`198.51.100.1`、`203.0.113.1`、`10.255.255.1` 的 80 端口均被立即“连接成功”，无法产生连接建立阶段超时。因此：

- 连接超时**代码路径真实实现**（`stream_socket_client` 的 timeout 参数 + TLS 握手在连接阶段），但无法在本机复现“连接挂起直至超时”。
- 本机以“无监听端口 → network_error”替代验证连接失败分类。
- 该子项标记为 **BLOCKED（环境限制）**，需在支持模拟 SYN 丢包的 CI Runner 上补验，不宣称已通过。

## 5. 任务书 12 项 Provider 场景对照

| 场景 | 状态 | 证据 |
|---|---|---|
| 连接超时 | BLOCKED（透明代理，见第 4 节） | 代码路径 + 无监听端口 network_error 测试 |
| 读取超时 | 通过 | slow case，1s 生效 |
| 连接成功但无响应 | 通过 | hang case，总预算 2s 触发 total_timeout |
| HTTP 429 | 通过 | rate_limited 分类 |
| HTTP 500 | 通过 | server_error 分类 |
| HTTP 503 | 通过 | server_error 分类 |
| 非法 JSON | 通过 | invalid_response 分类 |
| 空响应 | 通过 | empty_content 分类 |
| 响应中断 | 通过 | truncated case（声明长度大于实际） |
| 请求取消 | PARTIAL | Provider 客户端无取消信号；工作流取消后旧请求回写被 fencing 拒绝，由 `workflow-race-matrix.php` 100 次取消竞争覆盖，非 Provider 层取消 |
| 重试 | 通过 | `ProcessingClient::isRetryable()` 分类测试 + 通道失败重试测试 |
| 重复请求与幂等控制 | 通过 | `AiWorkflowService::create()` 幂等键 + 步骤 `execution_id` fencing 测试 |

## 6. 结论

除“连接阶段超时事件本地不可复现”与“Provider 层请求取消信号”外，读取超时、总超时、HTTP 错误分类、非法响应、响应中断、脱敏与重试分类均有真实测试证据。未提供真实付费调用；所有测试使用本地 Mock。
