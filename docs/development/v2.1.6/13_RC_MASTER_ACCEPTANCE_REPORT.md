# 云叙台 v2.1.6 RC 主验收报告（13）

日期：2026-11-30｜基线：`86374495b1007e9a72e670d83170cbefe0cc740d`

## 最终判定：NO-GO（外部发布证据缺失；代码与本地验证已完成）

本轮已完成专项 A、B、C、D、E、F、G、H 的全部代码与本地自动化验证：统一出站安全、Provider 请求幂等/对账、告警并发状态机、文件访问与资产生命周期、联合灾备与故障注入、1000 任务/8 Worker/30 分钟真实容量运行、CI 分层门禁与发布门禁。本地门禁 12 项检查 9 项 PASS；剩余 3 项为真实 GitHub Actions Run ID、四矩阵证据与生产窗口确认，均无法在本地伪造。生产联合恢复演练与真实 Provider 对账亦未完成。故禁止创建正式生产 Release。

## 本轮实际交付

| 项 | 结果 | 证据 |
|---|---|---|
| 基线审查 | 完成 | `00_BASELINE_AUDIT.md` |
| 专项 A：统一出站安全策略 | 完成 | `01_PROVIDER_NETWORK_SECURITY.md` |
| 专项 B：Provider 请求状态与幂等预约 | 完成（10 进程并发实测，对账 CLI 已验证） | `02_AI_IDEMPOTENCY_AND_BILLING.md` |
| 专项 E：资产状态机与一次性审批 | 完成（8 项测试、10 进程并发实测） | `05_FILE_ASSET_LIFECYCLE.md` |
| 专项 G：1000 任务 / 8 Worker / 30 分钟容量运行 | 完成（1801 秒、46656 任务、0 失败、不变量全通过、Worker 崩溃注入） | `storage/logs/v216/long-running-v216-long/long-running-report.json` |
| 专项 H：CI 分层容量门禁 + 证据采集 + 发布门禁 | 代码与本地验证完成（本地门禁 9/12 PASS） | `.github/workflows/ci.yml`、`bin/release-gate.php`、`storage/logs/v216/release-gate-final.json` |
| 集成测试（最终） | 301/301 通过 | `storage/logs/v216_phase_gh_tests.log` |
| PHPStan level 5（最终） | 无错误 | `storage/logs/v216_phase_gh_phpstan.log` |
| Secret Scan（最终） | 通过 | 命令输出 |
| 新增安全测试 | 11 项（A）+ 9 项（C）+ 10 项（D）+ 8 项（B）+ 8 项（E）+ 9 项（F）全部通过 | `tests/integration/provider-ssrf-policy.php`、`tests/concurrency/alert-db-state-machine.php`、`tests/integration/file-path-security.php`、`tests/integration/provider-idempotency.php`、`tests/integration/file-asset-lifecycle.php`、`tests/integration/backup-archive-safety.php`、`tests/integration/restore-drill-faults.php` |
| 专项 C：告警状态机 + Outbox | 完成（20 进程实测，事务缺陷已修复） | `03_ALERT_CONCURRENCY_AND_OUTBOX.md` |
| 专项 D：文件路径与响应安全 | 完成（9 项安全测试） | `04_FILE_ACCESS_SECURITY.md` |
| 专项 F：统一备份清单、tar 安全与联合恢复 | 本地完成（PASS + 7 类故障注入） | `06_BACKUP_RESTORE_DRILL.md` |
| 迁移 | 新增告警状态机、Provider 请求状态与资产生命周期迁移，重复执行通过 | `09_DATABASE_MIGRATION_AUDIT.md` |

## 验收清单状态（不得将未运行标记为 PASS）

- 安全验收：Provider SSRF / DNS Rebinding / IPv4·IPv6 特殊地址 / TLS / 禁重定向 / 8 MiB / 图片格式 / 密钥脱敏 — **本轮专项 A 覆盖**；文件路径穿越、符号链接逃逸、上传图片内容校验、文件响应 nosniff/no-store — **本轮专项 D 覆盖**；审批一次性消费、资产状态机与只读引用核对 — **本轮专项 E 本地覆盖**；归档路径穿越/链接/压缩炸弹/重复条目防护 — **本轮专项 F 覆盖（tar 通道）**。
- 业务一致性：告警并发一致、Webhook 失败恢复/积压暴露 — **本轮专项 C 覆盖**；AI 幂等、不确定结果隔离、人工对账 — **本轮专项 B 本地覆盖（真实 Provider 对账未验证）**；隔离回滚、令牌撤销与哈希复核 — **本轮专项 E 本地覆盖**。
- 灾备：MariaDB 11.8.9 隔离库 + 文件联合恢复 PASS、RPO 107 秒 / RTO 2 秒实测、7 类故障注入 — **本轮专项 F 本地覆盖**；MySQL 8.4 与生产窗口异地备份验证未完成。
- 自动化：Secret Scan、PHPStan、PHP/JS 语法、迁移检查、Doctor、301/301 集成测试、30 分钟容量长跑 — **本地 PASS**；四矩阵 CI 与 Gitleaks **未取得本次 Run ID/证据，门禁 FAIL**；容量门禁已分层（PR 轻量 / main 定期 / dispatch 完整 / RC 完整）。
- 兼容性：既有 247 项测试保留且全部通过，API 无破坏性变更，未删数据 — **保持**。

## 转入下一轮的最低要求
1. 在 GitHub Actions 对本轮代码实跑四矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）与 Gitleaks，回填真实 Run ID、退出码与数据库版本。
2. 在生产/预发窗口完成真实 Provider 费用对账、联合恢复演练、异地备份验证，提供变更单号与时间窗，重新运行 `bin/release-gate.php`。
3. 补齐 MySQL 8.4 恢复演练、长跑 `not_exercised` 中列出的生产 Webhook 风暴/存储故障/真实 Provider 超时场景。
4. 上述证据齐全且门禁 GO 后，经用户批准方可创建正式 Release。

## Git 提交
本轮分阶段提交：`e3129ff`（A）、`604de40`（C）、`35106d4`（D）、`5b2fbd1`（B）、`0a7cf46`（E）、`943d662`（F）、`c4fa4e5`（G/H）；验收文档在最终提交中同步。
