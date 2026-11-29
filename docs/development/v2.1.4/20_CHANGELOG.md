# v2.1.4 Changelog

发布日期：2026-11-29（本地验收完成日；发布 Tag 待放行确认后创建）

## 核心可靠性

- `AiWorkflowService::process()` 重构为步骤级原子提交：领取、执行、结果提交、工作流推进分事务边界；每个步骤完成立即持久化，不再等待整个工作流结束统一写入。
- 单活动步骤约束：新增 `assertSingleActiveStep()`，检查 processing 数量、awaiting_review 冲突、步骤顺序；非法状态写审计 `ai.workflow.illegal_step_state` 并拒绝提交，不自动修正。
- 所有步骤状态变更收敛至 `applyStepTransition()`：清理 `resetStaleProcessingSteps()`、`process()` 异常、`cancel()`、`cancelOpenSteps()`、`reviewStep()`、`revokeSessionConsent()` 的直接写入。
- 强化 `execution_id` fencing：提交时校验 workflow_id / step_id / worker_id / lock_version / execution_id / 当前状态；旧执行结果不可覆盖新结果。
- 异常分类细化：输入/权限、取消、超时、Provider 类别（连接/读取/总超时、限流、服务端、鉴权、非法响应、空响应）、数据库异常、Worker 冲突。
- 撤销口述授权时，受影响工作流的步骤经统一状态机进入 cancelled 并写入历史，避免 cancelled 工作流残留 processing 步骤。

## Provider 超时与可靠性

- 新增统一配置：连接 10s / 读取 60s / 总 90s（受步骤预算约束）/ 最大重试 2 / 退避基数 2s，支持 `AI_PROVIDER_*` 环境变量。
- `OpenAiClient` 使用显式连接超时（含 TLS）、读取超时、总预算；支持 Content-Length 与 chunked 响应；异常消息不携带密钥或隐私正文。
- `ProcessingClient` 统一 curl 超时与低速检测，curl errno 28 区分连接/读取超时。

## 测试与并发证据

- 新增 `workflow-step-atomicity.php`、`workflow-race-matrix.php`（5 类 ×100 次）、`workflow-load-worker.php`、`workflow-load-matrix.php`、`provider-timeout-matrix.php`、`workflow-security-regression.php`。
- 真实压测：1W/100、2W/200、4W/500、8W/1000 全部完成，0 失败、0 重复领取、0 非法转换、0 多 processing、0 历史丢失。
- 完整测试套件：215 项通过、0 失败（`storage/logs/v214/tests-final5.log`，版本常量更新后的最终复核）。

## 监控与 API

- 新增告警规则：Provider 超时率、processing 长期运行、数据库死锁；阈值可配置。
- `monitor-snapshot.php` 新增 `ai_workflow_deadlock_total`。
- API 步骤响应改为字段白名单，移除 `execution_id` 等内部字段；`can_cancel` 与服务端权限一致。
- Web 工作流状态显示中文标签；Web 手动执行失败改为通用提示；小程序显示工作流级错误信息。

## 版本与交付

- 版本号统一更新至 v2.1.4：`app/bootstrap.php`、`config/config.php`、`.env.example`、`README.md`、`SECURITY.md`、测试页脚断言。
- 交付 `docs/development/v2.1.4/` 共 21 份报告；无新增数据库迁移，无 CI 门禁降级。
- CI 新增手动触发的 8 Worker / 1000 任务压测作业，PR/main 原有门禁保持不变。
- CI push Run `46229043623` 四矩阵 success；手动压测 Run `46229280301` 两组合 8W/1000 全部通过；生产放行结论 GO（见 `16_RELEASE_ACCEPTANCE_REPORT.md`）。
