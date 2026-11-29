# Phase 6 · AI Provider 与业务幂等性报告

## 已复核实现

- `AiWorkflowService::process()`：状态 CAS、worker_id/lock_version/lease/deadline 校验、步骤级 execution_id、取消后拒绝写入；重复提交由 `create()` 幂等键（sha256 family|type|key）保证只生成一条工作流。
- Provider 结果写入与步骤终态在同一事务；提交失败整体回滚，不产生重复事实/计费记录。
- AI 事实保持 pending，人工审核需权限并写版本/修订历史（`reviewFact()`）。
- `app/Services/Ai/ProcessingClient.php`：CURLOPT_TIMEOUT 5..120s、CURLOPT_CONNECTTIMEOUT=10s；`OpenAiClient` 使用 stream timeout（配置 `ai.timeout` 默认 120s）。
- 测试：Provider 超时/500/非法 JSON/取消后返回/重试已有产物等场景以 Mock 与本地可控服务验证；CI 不调用真实收费 Provider。

## 限制（诚实声明）

- `OpenAiClient` 未显式设置独立连接超时（仅 stream timeout），PHP 进程级最大执行时间由部署环境控制；Provider 客户端断开后的服务端继续处理属于外部服务行为，无法在本仓库单方面证明。
- 未进行真实扣费测试；涉及收费 Provider 的验证均使用 Mock/沙箱。
- 详见 `16_KNOWN_LIMITATIONS.md`。
