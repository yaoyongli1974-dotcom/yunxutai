# 生产放行验收报告（17）

## 1. 建议：CONDITIONAL GO（不创建 Tag）

### GO 项（本地实测通过）

1. Provider 总超时在连接前计算，读写共享 deadline（DNS 阶段限制见 18 号）。
2. 全部 HTTP 响应路径受统一 8 MiB 限制，协议异常有 17 项实测。
3. 收费请求结果不确定时 `retryable=false`，不会自动重发。
4. 不确定结果以 `unknown_result` 可追踪状态保留。
5. 缺迁移时新建工作流被阻断，Doctor 实测 3 项 BLOCKED；无生产静默放行。
6. 文件审计 `--scan --readonly` 实测通过，零删除。
7. 隔离需审批令牌，未审批无法执行，且无永久删除能力。
8. 私有文件权限测试通过（既有跨家族、软删除、角色限制测试）。
9. Webhook 真实本地 HTTP E2E 通过（stream 传输；curl 路径待 CI）。
10. 告警去重、恢复通知、退避与失败不阻塞业务测试通过。
11. Doctor 在完整迁移库无 BLOCKED。
12. 本地 PHP 8.4 + MariaDB 11 通过；其余三组合待 CI。
13. v2.1.4 工作流与并发回归通过（247/247）。
14. Secret Scan 通过；Gitleaks 待 CI。

### CONDITIONAL 项（非 P0 安全阻断）

| 未完成项 | 风险 | 临时防护 | 负责人/期限 |
| --- | --- | --- | --- |
| CI 四矩阵实跑 | 未覆盖 PHP 8.5/MySQL 8.4 | 暂不打 Tag，待 CI 全绿 | 发布管理人 / 发布前 |
| 生产 Webhook 真实投递 | 告警可能未真正送达 | 保持 `ALERT_CHANNEL=log` | 运维 / 上线前 |
| 生产恢复演练与容量 | RPO/RTO 未量化 | 隔离演练 PASS 作为参考 | 运维 / 上线后 7 日 |
| 415 个孤儿文件人工审批 | 资产误判风险 | 只读、零删除、隔离需审批 | 数据管理员 / 上线后 |
| 外部 Provider 账单对账 | 重复收费无法完全排除 | 不确定结果禁止重试 | 财务+技术 / 上线后 |

## 2. 禁止发布条件复核

无"结果不确定仍重试收费"、无"响应大小可绕过"、无"连接无限等待"、无"生产默认关闭 TLS 校验"、无误删用户资料路径、无跨家庭越权、无终态绕过、无关键告警失效、并发回归通过、无未处理凭据泄漏。

## 3. 版本

`app/bootstrap.php`、`config/config.php`、`.env.example`、`README.md`、`SECURITY.md`、页脚测试断言均已更新为 v2.1.5。只有 CI 四矩阵全绿且正式审批后才允许打 v2.1.5 Tag；既有 v2.1.4 Tag 不动。

---

## CI 实跑回填（2026-11-29）

GitHub Actions `CI` 运行 `46250803965`（push 事件，head commit `9d76929b6e4560841c98f21344b8642a7a2aae57`），`conclusion=success`。Job 结论：

- `tests (8.4, mysql:8.4)` — success
- `tests (8.5, mysql:8.4)` — success
- `tests (8.4, mariadb:11)` — success
- `tests (8.5, mariadb:11)` — success
- `load-matrix` — skipped（该 job 仅在 `workflow_dispatch` 触发，属容量验证，非四矩阵门禁）

每个 `tests` job 均执行 gitleaks、`bin/secret-scan.sh`、PHP/JS 语法检查、PHPStan level 5、247 项集成测试、迁移状态与可重复执行、Doctor，全部通过。四矩阵门禁已完成；`load-matrix` 容量验证待发布窗口以 `workflow_dispatch` 触发。
