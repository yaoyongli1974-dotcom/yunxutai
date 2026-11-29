# 阶段 2：AI 请求幂等性与收费结果一致性（专项 B）

## 状态：已实施（代码 + 自动化测试）；真实 Provider 对账仍为生产阻断项

### 已核实的既有能力（v2.1.5，未重写）
- `AiWorkflowService::create()` 工作流幂等键（family + type + key）与唯一索引；`claimStrict()` 的租约/fencing/步骤执行标识已有并发测试。
- `ai_orders` 的 `idempotency_key` 唯一约束与订单确认事务；项目没有余额/积分/退款账本，Provider 实际成本未进入用户账务。因此本轮**不虚构扣费或退款**。

### 本轮实现
1. Migration `20261130_003_provider_request_state.php`（可重复执行、不删历史数据）：
   - `ai_provider_requests`：独立 `request_id`、稳定 `business_key`、`workflow_id/step_id/execution_id`、`provider/kind`、`status`、`http_status`、`error_class`、`remote_task_id`、`cost_status/cost_reference`、`version`。
   - `ai_provider_request_ops`：状态转换与人工对账审计。
2. `app/Services/Ai/ProviderRequestRegistry.php`：
   - 状态：`NOT_SENT / SENT_UNKNOWN / ACCEPTED / SUCCEEDED / FAILED_FINAL / RETRYABLE / RECONCILIATION_REQUIRED`。
   - `start()` 使用数据库命名锁按业务键串行预约；已有成功/未决请求时抛不可重试异常，**不发起网络请求**；确认为 RETRYABLE 后才允许新 `request_id`，业务键保持不变。
   - `transition()` 在单事务中 `FOR UPDATE` + version 乐观锁写入状态与审计。
   - `classify()` 覆盖超时、408、5xx、部分写入、429、认证失败；5xx 优先于遗留 `retryable` 布尔标志，一律进入待对账。
   - `reconcile()` 人工对账，重复同一结论不产生二次状态变更；`pendingReconciliation()` 暴露积压。
3. `AiWorkflowService`：Provider 调用（OCR/ASR 与文本生成）统一经 `guardedProviderCall()` 登记；`isNonRetryable()` 改用 registry 分类，避免把 5xx 当成安全重试；新迁移加入必需闸门。
4. `bin/ai-provider-reconcile.php`：`--pending` 与 `--resolve=... --status=... --actor --reason`。

### 兼容处理
- 既有测试直接构造 `ProcessingException('server_error', …, true)` 断言 `retryable=true`：客户端的遗留布尔标志保持不变，避免修改既有断言；实际重试决策由 registry 覆盖，不改变 API 响应格式。

### 验证（真实执行）
- `tests/integration/provider-idempotency.php` 8 项，含 10 进程真实并发预约，仅 1 个请求成功、9 个被显式拒绝。
- `bash bin/test.sh` → 284/284 通过；PHPStan L5 `[OK] No errors`；Secret Scan 通过。

### 未验证 / 生产阻断
- 无真实 Provider 凭证与对账接口，无法核实远端是否实际扣费；`cost_status` 只记录 `not_tracked/unknown/reconciled`，不生成用户账务流水。
- 请求发送前断网、发送一半断网、真实 Provider 已处理后客户端超时、真实回调重复到达：仅通过异常分类与状态机做本地替代验证，生产 Provider 契约需实测试。
- Provider 若支持幂等键，本轮未声称已实现远端幂等；重发仅在 registry 明确确认 RETRYABLE 时发生。

**判定：专项 B 本地实现与验证完成；真实 Provider 对账列为发布阻断项。**
