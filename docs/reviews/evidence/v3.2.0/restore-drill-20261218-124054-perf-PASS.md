# 灾备恢复演练报告

- 状态：PASS
- 备份：`20261218-124054`
- 隔离库：`jidian_restore_drill_perf_v320`
- 总耗时：3916 ms（RTO 实测 4 秒 / 目标 14400 秒，达标：是）
- RPO 实测：17 秒 / 目标 86400 秒，达标：是
- 故障注入：无
- 文件哈希匹配：100%

## 阶段耗时

| 阶段 | 结果 | 耗时(ms) |
|---|---|---|
| source_snapshot | ok | 4 |
| backup_authentication | ok | 173 |
| decrypt_artifacts | ok | 155 |
| database_import | ok | 2643 |
| file_restore | ok | 864 |
| file_hash_check | ok | 6 |
| doctor | ok | 29 |
| migration_status | ok | 30 |
| business_snapshot | ok | 5 |

## 业务统计

| 项目 | 源库 | 恢复库 |
|---|---|---|
| 用户账户 | 6 | 6 |
| 家庭 | 104 | 104 |
| 家庭成员 | 106 | 106 |
| 纪念人物 | 6215 | 6215 |
| 档案 | 3212 | 3212 |
| 档案版本 | 0 | 0 |
| 档案文件 | 2 | 2 |
| AI 工作流 | 500 | 500 |
| 订单 | 0 | 0 |
| 通知 | 5001 | 5001 |
| 订单金额汇总(分) | 0 | 0 |
| 支付记录 | NULL | NULL |
| 退款记录 | NULL | NULL |
