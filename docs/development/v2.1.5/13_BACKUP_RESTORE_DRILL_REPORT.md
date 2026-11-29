# 备份与恢复演练报告（13）

## 1. 执行范围

仅在**隔离测试环境**执行，未在生产数据库执行任何破坏性恢复或压力测试。

- 新备份：`DB_DATABASE=jidian_test BACKUP_ENCRYPTION_KEY=<测试专用密钥> php bin/backup.php --keep=2`，产物 `storage/backups/20261129-145623/`（AES-256-GCM 加密）。
- 演练：`DB_DATABASE=jidian_test BACKUP_ENCRYPTION_KEY=<同密钥> php bin/restore-drill.php --backup=storage/backups/20261129-145623 --database=jidian_restore_drill_v215 --restore-dir=/tmp/yunxutai-restore-drill-v215`。

## 2. 实测结果

- 状态：**PASS**；error_code 为空。
- 开始：2026-11-29T14:56:24+08:00；完成：2026-11-29T14:56:25+08:00。
- 总耗时：988 ms（工具记录 `rto_seconds=0`，单位为整秒向下取整）。
- 九阶段全部 ok：source_snapshot(1ms)、backup_authentication(88ms)、decrypt_artifacts(78ms)、database_import(519ms)、file_restore(226ms)、file_hash_check(3ms)、doctor(37ms)、migration_status(32ms)、business_snapshot(2ms)。
- 文件哈希：db_records=5，checked=5，matched=5，match_rate=**100%**，磁盘文件 1212。
- 业务快照差异：0（用户 132、家庭 104、成员 109、纪念人物 23、档案 19、版本 3、文件 5、工作流 558、订单 1、通知 125、订单金额 100 分，前后一致）。

## 3. RPO / RTO

- RTO：本轮实测 988 ms（隔离环境、小数据集）。工具明确记录 `rpo_note`：RPO 需由备份 created_at 与故障时间计算，演练不自动判定达标。
- 生产 RPO/RTO 未验证，列入 CONDITIONAL GO。

## 4. 证据文件

`/tmp/yunxutai-restore-drill-v215/restore-drill-report.json` 与 `.md`。仓库根目录的 `restore-drill-report.json` 是历史失败调用产物，不作为本轮证据。
