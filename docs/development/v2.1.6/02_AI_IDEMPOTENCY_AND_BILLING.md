# 阶段 2：AI 请求幂等性与收费结果一致性（专项 B）

## 状态：未实施（本轮范围外），不标记 PASS

### 已核实的既有能力（v2.1.5，不重复开发）
- `ProcessingException` 已区分 `read_timeout` / `total_timeout` / `unknown_result` / `server_error` / `rate_limited` 等类别。
- `AiWorkflowService::isNonRetryable()` 对不确定类别一律禁止自动重试；`bin/ai-workflow-reconcile.php` 提供对账入口。
- 工作流步骤状态机、租约、崩溃恢复已有自动化并发测试。

### 本轮实测确认的缺口
- 尚无显式的 `NOT_SENT / SENT_UNKNOWN / ACCEPTED / SUCCEEDED / FAILED_FINAL / RETRYABLE / RECONCILIATION_REQUIRED` 状态落库。
- Provider request_id、远端任务 ID、费用核对状态未形成独立可查询记录。
- HTTP 429 / 500 / 502 / 503 / 504 的分类仍沿用异常布尔 `retryable`，未完全按任务书 B.3 的语义细分。
- 账务侧（积分/额度/订单）预占与不确定结果的隔离关系未在 Provider 层形成可审计字段。

### 本轮未运行/未验证
- 请求发送前/中断网、Provider 已处理但客户端超时、同一幂等键重复执行、并发 Worker 重试同一章节等 11 项场景未新增自动化用例。
- 未引入新 Migration，未改动账务模型。

### 后续实施前置条件
需要 DB 迁移（provider 请求关联字段/不确定请求表）与账务模型 owner 评审；不得在没有真实 Provider 对账契约前虚构用户扣费或退款能力。

**判定：不计入 GO；列入发布阻断项。**
