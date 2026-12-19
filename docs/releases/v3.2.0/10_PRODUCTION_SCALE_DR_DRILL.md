# 10 · 生产规模灾备（RPO/RTO）演练

- 执行时间（证据）：2026-12-18 12:41（+08:00），本轮 2026-12-19 复核引用
- 基线 SHA（证据记录）：`cb96625c9ae681c021498a0370078e36fd4662a7`（当前 HEAD `71c5a9c` 为纯文档后继，代码相同）
- 执行工具：`bin/backup.php`、`bin/restore-drill.php`、`bin/restore-check.php`

## 1. 结论

**CONDITIONAL PASS（合成规模）**：合成“生产规模”数据集（persons 1216 / family_persons 6215 / person_relationships 50005 / archives 3212 / ai_workflows 500，库 32.78 MB，uploads 44.28 MB）上备份、加密、manifest HMAC、隔离恢复 9/9 阶段全部通过；RTO 3916 ms、RPO 17 s，均远低于建议目标（14400 s / 86400 s）。**非真实生产数据**，且本机单实例环境，不能等同生产 RPO/RTO 承诺。

## 2. 数据规模与环境

| 项 | 值 |
|---|---|
| 源库 | `jidian_test_perf_v320`（106 表，`schema_migrations` 最大 `20261218_001`） |
| 主要行数 | users 6、families 104、family_members 106、persons 1216、family_persons 6215、person_relationships 50005、archives 3212、archive_files 2、family_events 1214、ai_workflows 500、notifications 5001 |
| 数据库大小 | 32.78 MB（本轮只读 `information_schema` 复核） |
| 备份实体 | `storage/backups/20261218-124054/`（database 12,078,441 B、uploads 44,281,293 B、verifications 19,796 B、config 652 B；AES-256-GCM + manifest HMAC，0600） |

## 3. 演练结果（原始证据 `docs/reviews/evidence/v3.2.0/`）

| 项 | 值 |
|---|---|
| 报告文件 | `restore-drill-20261218-124054-perf-PASS.json` / `.md` |
| 状态 | **PASS**，9/9 阶段 ok |
| 记录 SHA | `cb96625c9ae681c021498a0370078e36fd4662a7` |
| 开始/结束 | 2026-12-18T12:41:09+08:00 → 12:41:13+08:00 |
| 阶段耗时 | source_snapshot 4 ms、backup_authentication 173 ms、decrypt_artifacts 155 ms、database_import 2643 ms、file_restore 864 ms、file_hash_check 6 ms、doctor 29 ms、migration_status 30 ms、business_snapshot 5 ms |
| RTO | **3916 ms**（目标 14400 s，达标） |
| RPO | **17 s**（目标 86400 s，达标） |
| restore-check | exit 0，4 产物 sha256/bytes 全匹配（`restore-check-20261218-124054.txt`） |
| 故障注入 | `HASH_MISMATCH` 运行 1715 ms 被 `E_FILE_HASH` 精确检出，源备份未被篡改（`restore-drill-inject-HASH_MISMATCH-FAIL.json`） |
| 小数据集对照 | 备份 `20261218-103026`：RTO 1839 ms、RPO 28 s（`restore-drill-20261218-103026-PASS.json`） |

## 4. 数据写入边界说明

- 演练使用隔离目标库 `jidian_restore_drill_perf_v320`；未触碰 `jidian`（开发库）、`jidian_upgrade_v320`。
- 备份为当时时点快照；RPO 计算基于备份 `created_at` 与演练开始时间差（17 s）。

## 5. 未验证 / BLOCKED

| 项 | 状态 | 原因 |
|---|---|---|
| 真实生产数据规模与分布下的 RTO/RPO | BLOCKED | 无真实生产快照与生产环境 |
| 真实生产网络/对象存储/多实例下的恢复耗时 | BLOCKED | 无生产主机 |
| 生产备份调度（cron/systemd timer）实测 | 未实测 | 仅本地 CLI 执行 |

## 6. 是否影响发布

影响 G3：合成规模 RTO/RPO 达标，但**生产规模 RPO/RTO 未在生产等价环境实测**，需在生产环境准入后补测（见 12 报告）。
