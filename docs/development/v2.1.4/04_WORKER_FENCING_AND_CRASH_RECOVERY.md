# v2.1.4 Worker fencing 与崩溃恢复

## 1. 已有能力（复用，未重写）

| 能力 | 入口 | v2.1.4 处理 |
|---|---|---|
| Worker 批量领取 | `claimStrict()` L167 | 保留；增加多 Worker 重复领取竞争测试 |
| Web 单任务领取 | `claimOneById()` L224 | 保留；兼容旧调用 |
| 所有权 | `owns()` L377 / `lock_version` | 保留；领取、提交、失败、审核前均复查 |
| 续租 | `heartbeat()` L362 | 保留 |
| 租约恢复 | `recoverExpired()` L388 | 保留并测试；仅通过统一状态入口写步骤 |
| 取消 | `cancel()` L1008 | 保留事务/CAS/权限；所有开放步骤经 `applyStepTransition()` 取消 |

## 2. fencing 实现

- `claimStrict()` 使用条件更新抢占，写入新的 `lock_version` 与 `locked_by`；返回行中的 `lock_version` 是 Worker 后续所有写操作的凭据。
- `startStep()` 每步生成独立 `execution_id`（`bin2hex(random_bytes(16))`），`queued→processing` 时写入，`processing→queued` 时清除。
- `commitStepResult()` / `failStep()` 在行锁内校验 `workflow.status`、`locked_by`、`lock_version`、`step.status`、`execution_id`；不匹配立即回滚并抛错。
- 旧 Worker 恢复后返回、重复领取、取消后回写均无法覆盖新结果；已提交步骤不会重复执行。

## 3. 崩溃场景覆盖（v2.1.3 已有 + v2.1.4 验证）

| 场景 | 预期 | 证据 |
|---|---|---|
| A 领取后崩溃 | 租约过期后 `processing→queued`，历史完整 | `tests/concurrency/workflow-race-matrix.php` lease_recovery ×100 |
| B Provider 请求期间崩溃 | 事务外请求；过期后安全回队，不长期占锁 | 超时测试 + 压测采样持锁步骤峰值 0 |
| C Provider 成功、提交前崩溃 | 步骤仍为 `processing`，旧 `execution_id` 作废；不重复成功提交 | `workflow-step-atomicity.php` 旧执行标识被拒 |
| D 提交后崩溃 | 步骤终态与历史已持久化，恢复不重放 | 原子性测试历史顺序 |
| E 租约到期重新领取 | 新 Worker 获得新 `lock_version`/`execution_id` | lease_recovery ×100 |
| F 旧 Worker 恢复提交 | 被 fencing 拒绝 | old fencing ×100 + atomicity 测试 |
| G 用户取消后旧 Worker 返回 | 工作流 CAS 取消，旧提交冲突回滚 | cancel_race ×100 |

## 4. 统一转换入口收敛

v2.1.3 中 5 处直接 `Db::update('ai_workflow_steps', ...)`（异常路径、取消、取消开放步骤、审核、过期重置）已全部改为 `applyStepTransition()`。当前 `AiWorkflowService.php` 内除 `create()` 的 INSERT 外无直接步骤状态写入；`context['set']` 不能覆盖 `status`。非法转换抛错并写 `ai.workflow.illegal_step_state` 审计（由 `assertSingleActiveStep()` 写入）。

## 5. 真实并发验证

`tests/concurrency/workflow-race-matrix.php` 5 类场景 ×100 次：重复领取、取消竞争、租约恢复、旧 Worker 回写、步骤状态转换竞争，全部在隔离测试库中验证最终持久化状态。
`tests/concurrency/workflow-step-atomicity.php` 4 项：历史顺序、多 processing 被拒且写审计、旧 execution_id 被拒、伪造终态被拒。
完整结果见 `05_CONCURRENCY_TEST_REPORT.md`。

## 6. 未验证项（诚实边界）

- MySQL 8.4 与 PHP 8.5 本机不可用，无法本地实测；CI 矩阵配置保留，本地结果只能证明 MariaDB 11.8.9 + PHP 8.4.28 组合。见 `19_KNOWN_LIMITATIONS.md`。
- 真实网络层的 connect-timeout 事件因本机透明代理不可复现；连接失败分类用无监听回环端口验证，超时参数通过代码与读取/总超时实测覆盖。见 `08_PROVIDER_TIMEOUT_REPORT.md`。
