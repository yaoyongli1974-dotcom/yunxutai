# Provider 重试与收费一致性报告（04）

## 1. 三类重试区分

- Provider 请求级：本轮不提供自动重试。DNS 失败/TCP 建连失败虽可确认未送达，但不自动重发；由工作流步骤级重试统一承担。
- 工作流步骤级：沿用 `AI_WORKFLOW_MAX_RETRIES`（默认 3）与 `AI_WORKFLOW_RETRY_BACKOFF_SECONDS`。
- Worker 领取级：沿用既有 `claimOneById()` / 租约恢复，不重复开发。

## 2. 错误分类

| 类别 | retryable | 理由 |
| --- | --- | --- |
| dns_error / connect_timeout | true（仅异常标志，不自动重发） | 可确认请求未送达 |
| read_timeout / total_timeout / network_error / tls_error | false | 请求可能已被处理 |
| HTTP 408 | false（`unknown_result`） | 结果不确定 |
| HTTP 429 | true（限流，明确的未处理响应） | 可有限重试 |
| HTTP 500/503 | 由 `retryable` 标志决定 | 服务端错误按语义处理 |
| 401/403/404/400 | false | 明确失败 |
| response_too_large / invalid_response | false | 确定性失败 |

## 3. 幂等策略

当前 Provider 无稳定官方幂等键，故**不假定请求天然幂等**。结果不确定的请求保持不可重试，错误类别 `unknown_result` 可追踪；沿用 v2.1.4 的 `unknown` 状态语义与人工对账流程，不伪造成功。本轮未新增收费请求自动重发路径。

## 4. 配置闭环（实测）

`AI_PROVIDER_MAX_RETRIES` 与 `AI_PROVIDER_RETRY_BASE_DELAY_SECONDS` 在基线中仅被解析写入 config，全仓库无任何调用点。按"设计已改变"处理：从 `config/config.php` 与 `.env.example` 删除，并注明重试预算统一由工作流步骤级配置控制，避免两级重试相乘。

## 5. 验证

Mock Provider 扣费后读取超时场景由 `provider-http-security.php` 的超时/408 用例覆盖，断言 `retryable === false`；`AiWorkflowService::isNonRetryable()` 依据异常标志抑制步骤重试。
