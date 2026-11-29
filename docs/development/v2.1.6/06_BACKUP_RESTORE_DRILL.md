# 阶段 6：备份恢复与灾难恢复验证（专项 F）

## 状态：本地真实数据库 + 文件联合恢复已执行，生产窗口验证仍为阻断项

### 本轮实现
- `app/Services/Backup/BackupInventory.php`：统一备份对象清单，覆盖数据库结构与数据、用户上传、核验材料、AI 生成文件、文件资产元数据、非敏感配置快照；清单只记录相对路径、大小与 SHA-256，密钥与 `.env` 不入库。
- `bin/backup.php`：manifest 新增 `database_type`、`schema_version`、`backup_objects`、`file_manifest`、`file_count`、`total_bytes`、`backup_status`，并新增经过 HMAC/加密保护的 `config-snapshot.json` 产物；旧字段保持不变，v2.1.5 备份仍可读取。
- `app/Services/Backup/ArchiveSafety.php`：tar 归档在解压前做纯内存安全校验（路径穿越、绝对路径、盘符、符号/硬链接、设备与扩展头、重复条目、头部校验和、数量/单文件/总量上限、压缩炸弹上限），解压只创建普通文件与目录并逐文件核对哈希。仓库没有 ZIP 实现，故针对实际使用的 tar 通道落地等价防护。
- `bin/restore-drill.php`：恢复路径改用 `ArchiveSafety` 校验后隔离解压；gzip 解压增加 8 GiB 上限；新增迁移版本与 `backup_status` 比对；新增 `BEFORE_DB/AFTER_DB/AFTER_FILES/MISSING_FILE/HASH_MISMATCH/MIGRATION_MISMATCH/MISSING_KEY/DISK_FULL/CORRUPT_BACKUP` 故障注入，全部只作用于隔离副本，源备份保持只读。
- 报告新增实测 `rpo_seconds_measured`、`rpo_target_seconds`、`rpo_met`、`rto_seconds`、`rto_target_seconds`、`rto_met`、`backup_objects.archive_inspection`。目标值默认 RPO 24h / RTO 4h，可由 `--rpo-hours/--rto-hours` 或 `BACKUP_RPO_MAX_HOURS`/`BACKUP_RTO_MAX_HOURS` 覆盖；达标结论只来自本次实测，不使用历史报告。

### 本轮真实测试结果（MariaDB 11.8.9 / PHP 8.4.28，隔离库 `jidian_restore_drill_v216*`）
- 联合恢复演练：PASS，9 个阶段全部通过；业务快照差异 0；恢复文件哈希 5/5 = 100%。
- 归档校验：uploads.tar.gz 1493 条目（1478 个普通文件）、verifications.tar.gz 226 条目（222 个普通文件），均在隔离目录安全解压。
- RPO 实测：107 秒（备份创建时刻至本次演练开始的数据年龄），目标 86400 秒，达标=true。
- RTO 实测：2 秒（演练总耗时），目标 14400 秒，达标=true。
  - 说明：这是测试库 fresh backup 的演练数字，**不代表生产环境真实故障的数据丢失范围或恢复时长**。
- 故障注入：7 个场景全部产生非 PASS 报告，错误码分别为 `E_INJECTED`（BEFORE_DB/MIGRATION_MISMATCH/DISK_FULL）、`E_AUTH`（MISSING_KEY/CORRUPT_BACKUP）、`E_FILE_HASH`（MISSING_FILE/HASH_MISMATCH）；注入后源备份 `manifest.json` 的 SHA-256 未改变。
- 自动化：`tests/integration/backup-archive-safety.php`（6 项）与 `tests/integration/restore-drill-faults.php`（3 项）已接入 `tests/run.php`，随四矩阵 `bash bin/test.sh` 执行。

### 仍未验证 / 发布阻断项
- 未在 MySQL 8.4 上执行恢复演练（本地仅 MariaDB 11.8.9）；四矩阵由 GitHub Actions 执行，本轮未获得本轮代码的真实 Run ID。
- 生产数据库恢复、生产文件资产联合恢复、异地备份与真实故障时间点的 RPO 复核必须在预发/生产窗口由运维执行并留档；本地隔离证据不能替代。
- 512 MiB 以上的 tar 出于内存安全上限拒绝解压；超大生产备份需先分片或扩展流式校验，属于已知限制（见 12）。
- 备份加密密钥必须通过独立密钥托管恢复，本仓库与备份包均不保存密钥明文。

**判定：专项 F 的代码与本地验证已完成；生产灾备验证仍为发布阻断项。**
