# v2.1.2 Worker 领取与租约治理报告

## 1. 结论

Worker 默认批量领取数量从 5 降为 1，消除了“先批量领取、再串行执行”导致后续任务在排队期间租约提前耗尽的问题；租约的领取、续租、fencing、回收、重试链路保持 v2.1.1 既有机制并补充状态历史。

## 2. 默认领取数量

`bin/ai-workflow-worker.php`：

```php
// v2.1.1: $limit = max(1, min(50, (int)($options['limit'] ?? 5)));
// v2.1.2: 默认 1；只有在显式确认租约/续租策略后才允许更大批量
$limit = max(1, min(50, (int) ($options['limit'] ?? 1)));
```

帮助文本同步说明该默认值与租约风险。Worker 仍支持 `--limit`、`--once`、SIGTERM/SIGINT 优雅退出。

## 3. 租约生命周期

| 阶段 | 机制 | 代码位置 |
|---|---|---|
| 领取 | `FOR UPDATE SKIP LOCKED`，状态 queued/failed，设 `lease_until = NOW() + worker_lease_seconds`，`lock_version + 1`，`locked_by` | `AiWorkflowService::claimStrict()` |
| 身份 | fencing token 为回读的 `lock_version` | `claimStrict()` 返回值 |
| 执行前校验 | `owns()` 校验 status/locked_by/lock_version/lease | `process()`、`heartbeat()` |
| 续租 | `pcntl_alarm` 周期 = `lease_seconds / 3`，SIGALRM 调用 `heartbeat()` 续租当前任务 | `bin/ai-workflow-worker.php` |
| 完成/失败 | 条件 UPDATE 带锁与版本，成功后清空 lease/locked_by | `process()` |
| 崩溃/失联 | `recoverExpired()` 找到 `lease_until < NOW()` 的 processing 任务，按授权/截止时间决定取消或退避重排，版本递增 | `AiWorkflowService::recoverExpired()` |
| 旧 Worker | 所有写入路径均校验 lock_version + lease；旧 token 写入影响 0 行并抛异常 | `process()`、`owns()` |
| 取消 | 清空 lease/locked_by 并递增版本，旧 Worker 后续提交被拒 | `cancel()` |

配置项（保持兼容）：`ai.worker_lease_seconds=900`（60–7200）、`ai.workflow_timeout_seconds=1800`、`ai.step_timeout_seconds=300`、`ai.max_retries=3`、`ai.retry_backoff_seconds=60`。

## 4. 外部 AI 调用超时

- `config/config.php` 的 `ai.provider_timeout_seconds` 控制 Provider HTTP 调用超时；Provider 客户端由 `AiClientFactory` 统一构造。
- 工作流级截止时间 `deadline_at` 在 `process()` 每步执行前检查；单步骤预算 `stepTimeout()` 在循环内检查。
- 重试上限 `maxRetries()` 阻止无限重试；退避有上限；通知通过 dedupe_key 幂等，避免重复计费/重复副作用。
- 注意：PHP 层时间预算不能中断阻塞中的 HTTP 调用；真正的网络超时由 HTTP 客户端选项控制（见 `AiClientFactory` / Provider 实现）。这是已记录的技术边界。

## 5. 测试与验收

- 既有测试覆盖：单 Worker、原子领取、租约心跳、过期回收、取消后旧 token 写回被拒（C2）、Provider 错误、重试。
- 新增 P1 测试覆盖旧 fencing token 在取消后提交失败。
- 验收：任务不丢失（超时后重排）、不重复产出（CAS + 幂等）、旧 Worker 无法提交（fencing）、租约可恢复（recoverExpired）。
- 未执行：8 Worker 独立压力基准；详见 `08_PERFORMANCE_REPORT.md`。
