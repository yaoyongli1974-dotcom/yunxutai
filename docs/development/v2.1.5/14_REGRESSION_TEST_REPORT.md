# 回归测试报告（14）

## 1. 执行命令与结果

项目无 PHPUnit / package.json，测试入口为自定义框架（见 01 号报告）。

| 阶段 | 命令 | 结果 | 日志 |
| --- | --- | --- | --- |
| 基线 | `bash bin/test.sh` | 通过 215 / 失败 0 | `storage/logs/v215_baseline_tests.log` |
| Provider 完成后 | `bash bin/test.sh` | 通过 232 / 失败 0 | `storage/logs/v215_provider_tests.log` |
| 最终 | `bash bin/test.sh` | 通过 **247** / 失败 **0** | `storage/logs/v215_full_tests.log` |

## 2. 新增测试文件（均接入 `tests/run.php` 的 v2.1.5 段）

- `tests/integration/provider-http-security.php`（17 项）：正常 JSON、Content-Length 超限/非法/不一致、重复 CL、CL+TE 冲突、非法 chunk、chunked 累计超限、缺终止块、connection-close 超限、头数量/长度超限、非法状态行、408、超时不可重试、远程明文 HTTP 拒绝、脱敏。
- `tests/integration/workflow-migration-safety.php`（3 项）：门禁通过、迁移标记 failed 后阻断并可恢复、reconcile 只读。
- `tests/integration/file-asset-audit.php`（3 项）：只读强制、A–H 报告结构、审计前后哈希快照一致。
- `tests/integration/file-quarantine.php`（3 项）：计划只读、无审批拒绝、审批后隔离哈希一致且可回滚。
- `tests/integration/webhook-e2e.php`（6 项）：真实 HTTP 送达、HMAC、500、429+Retry-After、连接失败限时、策略源码断言与业务不阻塞。
- 支撑：`tests/integration/http-protocol-server.php`（原始 TCP 协议异常 Mock）、`tests/integration/webhook-echo-server.php`（Webhook 接收端）。

## 3. 既有能力回归

v2.1.4 并发矩阵（step-transition、crash-recovery、web-claim-single、step-atomicity、race-matrix、load-matrix 脚本、workflow-security-regression、provider-timeout-matrix、alert-closure）全部保留并通过；未删除、未 skip、未弱化断言。取消与提交竞争、fencing token、execution_id 校验、租约恢复、终态一致性均通过。

---

## CI 实跑回填（2026-11-29）

GitHub Actions `CI` 运行 `46250803965`（push 事件，head commit `9d76929b6e4560841c98f21344b8642a7a2aae57`），`conclusion=success`。Job 结论：

- `tests (8.4, mysql:8.4)` — success
- `tests (8.5, mysql:8.4)` — success
- `tests (8.4, mariadb:11)` — success
- `tests (8.5, mariadb:11)` — success
- `load-matrix` — skipped（该 job 仅在 `workflow_dispatch` 触发，属容量验证，非四矩阵门禁）

每个 `tests` job 均执行 gitleaks、`bin/secret-scan.sh`、PHP/JS 语法检查、PHPStan level 5、247 项集成测试、迁移状态与可重复执行、Doctor，全部通过。四矩阵门禁已完成；`load-matrix` 容量验证待发布窗口以 `workflow_dispatch` 触发。
