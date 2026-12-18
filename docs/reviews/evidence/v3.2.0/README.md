# v3.2.0 验收证据归档说明

本目录持久化保存 v3.2.0 发布前验收的原始证据（原本仅存在于易失的 `/tmp` 目录）。
清理任何临时目录或测试数据库前，请先确认本目录内容已提交。

| 文件 | 来源 | 说明 |
|---|---|---|
| `restore-drill-20261218-103026-PASS.json/.md` | `/tmp/yunxutai-restore-drill-audit3/` | 合成 v3.1.0 结构库升级至 v3.2.0 后，备份 `20261218-103026` 的恢复演练报告：9/9 阶段 ok，RTO 1839 ms，RPO 28 s |
| `restore-drill-20261218-124054-perf-PASS.json/.md` | `/tmp/yunxutai-restore-drill-perf/` | 生产规模合成数据（persons 6215 / relations 50005）备份 `20261218-124054` 的恢复演练报告：9/9 阶段 ok，RTO 3916 ms，RPO 17 s |
| `restore-drill-inject-HASH_MISMATCH-FAIL.json` | `/tmp/yunxutai-restore-drill-inject/` | 故障注入（HASH_MISMATCH）演练失败证据：`E_FILE_HASH` 精确检出，源备份未被篡改 |
| `restore-check-20261218-124054.txt` | `bin/restore-check.php` 实测输出 | 备份产物 sha256/字节校验（4 产物全匹配） |
| `php-test-suite-summary.txt` | `/tmp/opencode/jidian_test1.log`、`jidian_test2.log` 尾部 | 全量集成测试结果：各 592 通过 / 0 失败 |
| `ci-run-50225567744-summary.md` | GitHub Actions run 50225567744 @cb96625 | 6/7 Job success，唯一红色为 `release_gate` exit 2（CONDITIONAL_GO，发布授权证据缺失） |

## 未随仓库归档（体积过大，按路径可复现）

- 备份实体：`storage/backups/20261218-103026`、`storage/backups/20261218-124054`（本地，含 AES-256-GCM 产物；密钥不入库）
- 完整 CI 日志：`/tmp/opencode/jidian_ci_50225567744.log`（156 KB）
- 性能探针脚本：`/tmp/opencode/perf_probe.php`（一次性，未提交）

## 归档后仍保持 BLOCKED 的三项（外部环境准入）

1. 真实 v3.1.0 生产快照升级演练
2. 真实云对象存储验证
3. 生产环境端到端

CI 全绿**不会**自动解除上述门禁。
