# 29 · G1 回滚与恢复证据（真实 v3.1.0 快照）

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`096f140194407dc5a496e1acb0b3a849e47339a5`
- 执行工具：OpenCode（只读代码审查 + 环境核验；未执行真实快照恢复）

---

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_AUTHENTIC_PRODUCTION_SNAPSHOT
```

无真实 v3.1.0 生产快照，无法对真实历史数据执行“升级前备份 → 隔离恢复 → 完整性核对”的 G1 回滚验证。**本轮未用合成备份结果替代真实快照回滚证据**；G1 保持 **BLOCKED**。

回滚策略：项目采用**升级前整库+文件备份 + 隔离恢复**策略，而非逐条反向执行迁移（`docs/releases/v3.2.0/04_DATABASE_ROLLBACK_DRILL.md` 已明确）。

## 2. 回滚/恢复工具链（当前代码审查）

| 工具 | 关键能力 | 关键约束 |
|---|---|---|
| `bin/backup.php` | 备份数据库 + `storage/uploads` + `storage/verifications` + `config-snapshot.json`；`manifest.json` 记录每产物 SHA-256/字节数；配置 `BACKUP_ENCRYPTION_KEY` 时 AES-256-GCM 认证加密（PBKDF2 派生）+ manifest HMAC；`--keep=14` | 只写 `storage/backups/YYYYmmdd-HHMMSS`；不自动上传异地 |
| `bin/restore-check.php` | 按 manifest 校验产物 sha256/bytes，解压 gz 确认含建表/数据；支持 v2 加密备份并兼容旧 CBC；只读 | 密钥仅从 `BACKUP_ENCRYPTION_KEY` 读取 |
| `bin/restore-drill.php` | 真实创建隔离库并导入 SQL、解密恢复文件、校验文件哈希、执行 Doctor 与只读业务抽查、输出 JSON/Markdown 报告；9 阶段；`--inject=BEFORE_DB\|AFTER_DB\|AFTER_FILES\|MISSING_FILE\|HASH_MISMATCH\|MIGRATION_MISMATCH\|MISSING_KEY\|DISK_FULL\|CORRUPT_BACKUP`；记录 RTO/RPO | 目标库名必须含 `restore_drill` 且不得等于当前配置库；恢复目录限定系统临时目录或独立 restore-drill 子目录；不修改源备份/生产库；`ArchiveSafety` 解压前校验 |
| `bin/doctor.php` | 恢复后检查必需表、v3.2 迁移版本、扩展、目录、配置、定时任务 | 缺表/缺迁移阻断 exit 1 |

## 3. 历史合成库恢复演练证据（**非真实快照**，仅作工具链可用性参照）

| 项 | 备份 `20261218-103026`（小数据集） | 备份 `20261218-124054`（合成规模库） |
|---|---|---|
| 源库性质 | 合成 v3.1.0 结构库升级后 | `jidian_test_perf_v320`（合成种子） |
| 结果 | PASS，9/9 阶段 | PASS，9/9 阶段 |
| RTO | 1839 ms（目标 14400 s） | 3916 ms（目标 14400 s） |
| RPO | 28 s（目标 86400 s） | 17 s（目标 86400 s） |
| 故障注入 | `HASH_MISMATCH` → `E_FILE_HASH` 精确检出（1715 ms） | 同左 |
| 证据位置 | `docs/reviews/evidence/v3.2.0/restore-drill-20261218-103026-PASS.{json,md}` | `docs/reviews/evidence/v3.2.0/restore-drill-20261218-124054-perf-PASS.{json,md}`、`restore-check-20261218-124054.txt` |

**边界**：以上为本地合成数据演练，不能表述为真实历史快照的 RTO/RPO 或回滚通过。

## 4. 真实快照到位后的回滚/恢复验收步骤（T02.4，待执行）

1. 在隔离环境对 `jidian_v320_prod_drill` 执行升级前备份（`BACKUP_ENCRYPTION_KEY` 注入）：`DB_DATABASE=jidian_v320_prod_drill php bin/backup.php --keep=2`。
2. 完成升级与升级后检查（`28` 报告 §7）。
3. 校验备份：`BACKUP_ENCRYPTION_KEY=*** php bin/restore-check.php storage/backups/<stamp>`（exit 0）。
4. 隔离恢复：`BACKUP_ENCRYPTION_KEY=*** php bin/restore-drill.php --backup=storage/backups/<stamp> --database=jidian_restore_drill_prod_v320 --restore-dir=/tmp/yunxutai-restore-drill-prod-g1`。
5. 要求：
   - backup_authentication / decrypt_artifacts 成功；
   - 恢复后关键表记录数与升级前基线逐项一致；
   - 核心文件 SHA-256 一致（file_hash_check）；
   - `doctor` 与 `migration_status` 通过；业务抽样只读查询正常；
   - 记录实际 RTO/RPO（目标 RTO ≤ 4 h、RPO ≤ 24 h，按业务连续性要求确认）；
   - 可选故障注入（`HASH_MISMATCH`/`CORRUPT_BACKUP` 等）验证检测能力。
6. 记录：备份 ID、恢复库、隔离目录、开始/结束时间、产物校验结果、差异说明；写入本报告与 `28` 报告。

## 5. 未执行/未验证项

| 项 | 状态 |
|---|---|
| 真实 v3.1.0 快照回滚/恢复 | **BLOCKED**（无快照） |
| 真实附件/验证文件脱敏副本恢复 | **BLOCKED**（无副本） |
| 真实生产备份调度（systemd timer/cron） | 未验证（本地无 cron 运行记录） |
| 生产网络/对象存储下的恢复耗时 | **BLOCKED**（无生产等价环境） |

## 6. 是否影响生产发布

**是**。G1 保持 **BLOCKED**。
