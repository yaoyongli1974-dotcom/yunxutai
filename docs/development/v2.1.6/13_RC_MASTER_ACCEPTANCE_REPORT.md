# 云叙台 v2.1.6 RC 主验收报告（13）

日期：2026-11-29｜基线：`86374495b1007e9a72e670d83170cbefe0cc740d`

## 最终判定：NO-GO（阶段性交付，非完整 v2.1.6 发布）

本轮为“专项 A + C + D + B + E + F 实施 + 基线审查 + 诚实记录剩余缺口”的阶段性交付。代码已实际修改、测试已真实执行、并发缺陷已定位并修复，但任务书要求的 P0 专项 H、P1 专项 G、生产窗口灾备验证与真实 Provider 对账未完成，禁止创建正式生产 Release。

## 本轮实际交付

| 项 | 结果 | 证据 |
|---|---|---|
| 基线审查 | 完成 | `00_BASELINE_AUDIT.md` |
| 专项 A：统一出站安全策略 | 完成 | `01_PROVIDER_NETWORK_SECURITY.md` |
| 专项 B：Provider 请求状态与幂等预约 | 完成（10 进程并发实测，对账 CLI 已验证） | `02_AI_IDEMPOTENCY_AND_BILLING.md` |
| 专项 E：资产状态机与一次性审批 | 完成（8 项测试、10 进程并发实测） | `05_FILE_ASSET_LIFECYCLE.md` |
| 集成测试 | 301/301 通过 | `storage/logs/v216_phase_f_tests5.log` |
| PHPStan level 5 | 无错误 | `storage/logs/v216_phase_e_phpstan.log` |
| Secret Scan | 通过 | `storage/logs/v216_secret_scan.log` |
| 新增安全测试 | 11 项（A）+ 9 项（C）+ 10 项（D）+ 8 项（B）+ 8 项（E）+ 9 项（F）全部通过 | `tests/integration/provider-ssrf-policy.php`、`tests/concurrency/alert-db-state-machine.php`、`tests/integration/file-path-security.php`、`tests/integration/provider-idempotency.php`、`tests/integration/file-asset-lifecycle.php`、`tests/integration/backup-archive-safety.php`、`tests/integration/restore-drill-faults.php` |
| 专项 C：告警状态机 + Outbox | 完成（20 进程实测，事务缺陷已修复） | `03_ALERT_CONCURRENCY_AND_OUTBOX.md` |
| 专项 D：文件路径与响应安全 | 完成（9 项安全测试） | `04_FILE_ACCESS_SECURITY.md` |
| 专项 F：统一备份清单、tar 安全与联合恢复 | 本地完成（PASS + 7 类故障注入） | `06_BACKUP_RESTORE_DRILL.md` |
| 迁移 | 新增告警状态机、Provider 请求状态与资产生命周期迁移，重复执行通过 | `09_DATABASE_MIGRATION_AUDIT.md` |

## 验收清单状态（不得将未运行标记为 PASS）

- 安全验收：Provider SSRF / DNS Rebinding / IPv4·IPv6 特殊地址 / TLS / 禁重定向 / 8 MiB / 图片格式 / 密钥脱敏 — **本轮专项 A 覆盖**；文件路径穿越、符号链接逃逸、上传图片内容校验、文件响应 nosniff/no-store — **本轮专项 D 覆盖**；审批一次性消费、资产状态机与只读引用核对 — **本轮专项 E 本地覆盖**；归档路径穿越/链接/压缩炸弹/重复条目防护 — **本轮专项 F 覆盖（tar 通道）**。
- 业务一致性：告警并发一致、Webhook 失败恢复/积压暴露 — **本轮专项 C 覆盖**；AI 幂等、不确定结果隔离、人工对账 — **本轮专项 B 本地覆盖（真实 Provider 对账未验证）**；隔离回滚、令牌撤销与哈希复核 — **本轮专项 E 本地覆盖**。
- 灾备：MariaDB 11.8.9 隔离库 + 文件联合恢复 PASS、RPO 107 秒 / RTO 2 秒实测、7 类故障注入 — **本轮专项 F 本地覆盖**；MySQL 8.4 与生产窗口异地备份验证未完成。
- 自动化：四矩阵 CI、Gitleaks、Secret Scan、容量门禁 — **本轮未执行/未改造**。
- 兼容性：既有 247 项测试保留且全部通过，API 无破坏性变更，未删数据 — **保持**。

## 转入下一轮的最低要求
按阶段补齐 G/H，并在生产窗口完成真实 Provider 对账、生产联合恢复演练、MySQL 8.4 兼容验证与容量压测后再重新评估 GO/CONDITIONAL GO。

## Git 提交
本阶段代码与文档形成一个可审查提交（见提交记录）。
