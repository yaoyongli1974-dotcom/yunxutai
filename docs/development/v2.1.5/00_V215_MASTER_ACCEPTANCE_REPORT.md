# 云叙台 v2.1.5 主验收报告（00）

版本：v2.1.5｜基线：v2.1.4（`ea95589d11287c02dcea5903359b33ba29477b07`）｜日期：2026-11-29

## 1. 最终结论：CONDITIONAL GO

本轮 P0 安全问题均已修复并通过本地实测；P1 生产闭环项均已实现且有本地证据。以下外部条件本地不可验证，需在 CI 与生产环境完成，故**不发布 Tag**，给出有条件放行：

- CI 四矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）需由 GitHub Actions 实跑；本地仅 MariaDB 11.8.9 + PHP 8.4.28。
- 生产 Webhook 真实地址投递、生产环境容量验证、生产数据库恢复演练（本轮仅在隔离库完成）。
- 415 个孤儿文件的逐个人工审批（本轮默认不删除任何文件）。
- 外部 Provider 真实账单对账（本轮使用 Mock Provider 模拟扣费后读取超时）。

## 2. 交付范围

| 专项 | 结论 | 证据 |
| --- | --- | --- |
| Provider 通信安全 | 通过 | 17 项协议/超时新测试，232/232 Provider 阶段通过 |
| Provider 重试治理 | 通过 | `read_timeout`/`total_timeout`/`unknown_result` 均不可重试；死配置已移除 |
| 工作流终态与迁移安全 | 通过 | 迁移门禁 + Doctor BLOCKED 实测（stale DB 3 项阻断） |
| 文件资产治理 | 通过（只读） | 重新扫描 1337 文件；415 孤儿，0 删除；隔离/回滚需审批 |
| 生产告警闭环 | 通过（本地 E2E） | Webhook 6 项真实 HTTP 测试；去重/恢复/退避/失败不阻塞业务 |
| 安全与兼容回归 | 部分 | 本地 247/247、PHPStan L5 干净、Doctor 无阻断；四矩阵待 CI |

## 3. 关键实测数据

- 基线测试：215/215（`storage/logs/v215_baseline_tests.log`）。
- 最终测试：247/247（`storage/logs/v215_full_tests.log`）。
- PHPStan level 5：`[OK] No errors`（`storage/logs/v215_phpstan.log`）。
- Secret Scan：通过（`storage/logs/v215_secret_scan.log`）；Gitleaks 本地未安装，CI 执行。
- Doctor：`jidian_test` 退出 0、无阻断；故意缺迁移的 `jidian` 退出 1、3 项阻断。
- 文件资产：当前孤儿 415（历史记录 411 已被重新扫描取代）。
- 恢复演练：PASS，9 阶段全 ok，文件哈希 5/5 = 100%，快照差异 0，988 ms。

## 4. 放行条件（CONDITIONAL GO）

负责人与期限须由发布管理人在正式审批时填写；技术侧临时防护措施为：不创建 Tag、不执行任何自动永久删除、不确定收费请求保持不可重试、生产 Webhook 未验证前保持 `ALERT_CHANNEL=log`。详见 `17_RELEASE_ACCEPTANCE_REPORT.md` 与 `18_KNOWN_LIMITATIONS.md`。

---

## CI 实跑回填（2026-11-29）

GitHub Actions `CI` 运行 `46250803965`（push 事件，head commit `9d76929b6e4560841c98f21344b8642a7a2aae57`），`conclusion=success`。Job 结论：

- `tests (8.4, mysql:8.4)` — success
- `tests (8.5, mysql:8.4)` — success
- `tests (8.4, mariadb:11)` — success
- `tests (8.5, mariadb:11)` — success
- `load-matrix` — skipped（该 job 仅在 `workflow_dispatch` 触发，属容量验证，非四矩阵门禁）

每个 `tests` job 均执行 gitleaks、`bin/secret-scan.sh`、PHP/JS 语法检查、PHPStan level 5、247 项集成测试、迁移状态与可重复执行、Doctor，全部通过。四矩阵门禁已完成；`load-matrix` 容量验证待发布窗口以 `workflow_dispatch` 触发。
