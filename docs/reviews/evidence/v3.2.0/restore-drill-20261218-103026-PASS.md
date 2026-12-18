# 灾备恢复演练报告

- 状态：PASS
- 备份：`20261218-103026`
- 隔离库：`jidian_restore_drill_audit_v320`
- 总耗时：1839 ms（RTO 实测 2 秒 / 目标 14400 秒，达标：是）
- RPO 实测：28 秒 / 目标 86400 秒，达标：是
- 故障注入：无
- 文件哈希匹配：100%

## 阶段耗时

| 阶段 | 结果 | 耗时(ms) |
|---|---|---|
| source_snapshot | ok | 3 |
| backup_authentication | ok | 158 |
| decrypt_artifacts | ok | 151 |
| database_import | ok | 610 |
| file_restore | ok | 854 |
| file_hash_check | ok | 6 |
| doctor | ok | 25 |
| migration_status | ok | 24 |
| business_snapshot | ok | 1 |

## 业务统计

| 项目 | 源库 | 恢复库 |
|---|---|---|
| 用户账户 | 4 | 4 |
| 家庭 | 2 | 2 |
| 家庭成员 | 3 | 3 |
| 纪念人物 | 8 | 8 |
| 档案 | 2 | 2 |
| 档案版本 | 0 | 0 |
| 档案文件 | 2 | 2 |
| AI 工作流 | 0 | 0 |
| 订单 | 0 | 0 |
| 通知 | 1 | 1 |
| 订单金额汇总(分) | 0 | 0 |
| 支付记录 | NULL | NULL |
| 退款记录 | NULL | NULL |
