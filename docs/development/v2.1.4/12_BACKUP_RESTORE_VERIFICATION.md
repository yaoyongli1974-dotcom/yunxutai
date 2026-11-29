# v2.1.4 备份与恢复演练验证（复用 v2.1.3 流程）

## 1. 复用与边界

本轮**未重新开发备份引擎**，直接复用 `bin/backup.php`、`bin/restore-drill.php`、`bin/restore-check.php`。演练密钥由本轮临时生成，仅存放于 `/tmp/v214-backup-key`，未写入仓库、日志或报告。未连接生产支付/通知，未修改生产备份文件。

命令：

```bash
DB_DATABASE=jidian_test BACKUP_ENCRYPTION_KEY=<临时密钥> php bin/backup.php --keep=20
DB_DATABASE=jidian_test BACKUP_ENCRYPTION_KEY=<临时密钥> php bin/restore-drill.php \
  --backup=storage/backups/20261129-131038 \
  --database=jidian_restore_drill_v214 \
  --restore-dir=/tmp/yunxutai-restore-drill-v214 --recreate
```

## 2. 实测结果：PASS（退出码 0）

| 项 | 实测 |
|---|---|
| 备份 | `storage/backups/20261129-131038` |
| 隔离目标库 | `jidian_restore_drill_v214` |
| 总恢复耗时（本机 RTO） | 926 ms |
| 文件哈希匹配率 | 100% |
| manifest HMAC | 通过（阶段 `backup_authentication` ok，85ms） |
| AES-256-GCM 解密 | 通过（阶段 `decrypt_artifacts` ok，74ms） |
| 数据库导入 | 通过（490ms） |
| Doctor | 通过（27ms，无阻断项） |
| 迁移状态 | 通过（28ms） |

阶段耗时：source_snapshot 2ms、backup_authentication 85ms、decrypt_artifacts 74ms、database_import 490ms、file_restore 215ms、file_hash_check 3ms、doctor 27ms、migration_status 28ms、business_snapshot 1ms。

## 3. 业务与工作流数据一致性（源库 vs 恢复库）

| 表 | 源库 | 恢复库 |
|---|---:|---:|
| AI 工作流 | 554 | 554 |
| ai_workflow_steps | 1662 | 1662 |
| ai_workflow_status_history | 876 | 876 |
| ai_workflow_step_transitions | 1142 | 1142 |

工作流步骤与历史计数一致，证明恢复后工作流数据可读取、步骤历史完整。该计数校验为本轮额外用只读 SQL 执行（脚本自身快照仅覆盖 10 张业务表，故补充验证），证据：`storage/logs/v214/restore-drill-workflow-history.txt`。

其他业务表：用户 127、家庭 100、家庭成员 104、人物 23、档案 19、版本 3、文件 5、订单 1、通知 125、订单金额 100 分，源库与恢复库一致。

## 4. 报告与证据

- `storage/logs/v214/backup-v214.log`、`backup-v214-path.txt`
- `storage/logs/v214/restore-drill.log`（PASS + EXIT=0）
- `/tmp/yunxutai-restore-drill-v214/restore-drill-report.md` / `.json`
- `storage/logs/v214/restore-drill-workflow-history.txt`
- 加密/篡改故障注入由既有测试 `tests/run.php`（备份加密、错误密钥、manifest 篡改、密文截断）覆盖，本轮未改动。

## 5. 限制

演练环境为本机 MariaDB 11 / PHP 8.4；生产 RTO/RPO 目标（≤4h / ≤24h）需在生产环境按运维手册执行验证，本机数字不外推。
