# Phase 3 · 真实灾备恢复演练报告

## 演练环境（隔离）

- 源：`jidian_test`（测试库），备份 `storage/backups/20261129-120441`；演练密钥由运维临时提供（仅用于本次演练，明文不写入日志、报告或版本库）。
- 目标库：`jidian_restore_drill_v213`（名称含 restore_drill；与源库不同）。
- 文件恢复目录：`/tmp/yunxutai-restore-drill-v213`（名称含 restore-drill；非生产目录）。
- 未连接生产支付、未发送真实通知、未调用收费 Provider、未修改生产备份。

## 执行命令

```bash
DB_DATABASE=jidian_test BACKUP_ENCRYPTION_KEY=... php bin/backup.php --keep=20
DB_DATABASE=jidian_test BACKUP_ENCRYPTION_KEY=... php bin/restore-drill.php \
  --backup=storage/backups/20261129-120441 \
  --database=jidian_restore_drill_v213 \
  --restore-dir=/tmp/yunxutai-restore-drill-v213 --recreate
```

## 结果：PASS（退出码 0）

| 指标 | 实测 |
|---|---|
| 备份创建时间 | 2026-11-29T12:04:42+08:00 |
| 总恢复耗时（RTO 实测） | 1631 ms ≈ 1 秒（本演练环境） |
| RPO 实测 | 演练时最近成功备份距恢复演练 < 1 分钟（该环境实测） |
| 文件哈希匹配率 | 100%（5/5） |
| Doctor | 无阻断项（6 条环境警告） |
| 迁移状态 | 全部就绪 |

阶段耗时（ms）：source_snapshot 1、backup_authentication 89、decrypt_artifacts 71、database_import 1218、file_restore 203、file_hash_check 2、doctor 23、migration_status 21、business_snapshot 1。

业务抽查（源库=恢复库）：用户 122、家庭 95、家庭成员 99、纪念人物 23、档案 19、档案版本 3、档案文件 5、工作流 50、订单 1、通知 24、订单金额汇总 100 分；支付/退款表在该库不存在（记为 NULL，非遗漏）。

报告路径：`/tmp/yunxutai-restore-drill-v213/restore-drill-report.md` 与 `.json`（保留为审计证据）。

## 故障注入（全部非零退出）

错误密钥 → E_AUTH；manifest 篡改 → E_AUTH；密文截断 → E_AUTH；缺少 database.sql.gz.enc → E_AUTH。演练中曾触发 `E_SNAPSHOT_MISMATCH`（通知 24 vs 23，因备份后测试新增通知），说明快照一致性校验真实有效；重新生成备份后通过。

## 结论

真实数据库导入与文件恢复已完成，非仅 restore-check；恢复前后关键统计一致，哈希匹配率 100%，恢复过程无生产写入。RPO≤24h / RTO≤4h 为生产目标，本数字仅代表本机演练，不直接外推生产。
