# 02 · 真实 v3.1.0 生产数据升级演练

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 执行工具：OpenCode

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_AUTHENTIC_PRODUCTION_SNAPSHOT
```

**未执行**真实 v3.1.0 生产快照的隔离升级。仓库与运行环境中无真实脱敏快照（见 `01_DATABASE_PRE_UPGRADE_BASELINE.md` §1–§3）。按任务书 §3.1，不得以合成库报告替代真实生产数据演练，本节不给出 PASS。

## 2. 本轮仅完成的只读核实

| 检查 | 结果 |
|---|---|
| 仓库是否存在真实 v3.1.0 转储文件 | 否（`docs/releases/v3.2.0/` 新建；`storage/backups/` 仅有本机合成库备份 `20261218-103026`、`20261218-124054`） |
| 环境变量中是否有生产快照 / 生产库只读凭证 | 否（仅检测到无 AWS/S3/COS/R2/MINIO/OSS 凭证；无生产 DB 配置） |
| 生产库连接 | **未尝试**（遵守任务书“不得自行连接生产数据库获取快照”） |
| 合成库 `jidian_upgrade_v320` | 上一轮已用于合成结构升级演练（`20261218_001` 幂等、integrity failures=0），**不是本次真实演练** |

## 3. 已完成的合成替代验证（仅供参照，非本门禁 PASS 依据）

来自 `docs/reviews/V3.2.0_DATABASE_UPGRADE_DRILL.md`：

- `jidian_upgrade_v320`：v3.1.0 结构 + demo 数据的**合成**库，73 条迁移至 `20261217_002`，再升级至 `20261218_001`（0.040s，重复 0.037s 幂等），`check-person-integrity` `ok=true failures=0`，`person_directory` 1:N 去重 9→7。

## 4. 未执行的升级步骤（待真实快照到位后执行）

1. 建隔离环境 `v320-production-upgrade-drill`（库 `jidian_v320_prod_drill`，独立附件目录，外部通知/支付/邮件/生产定时任务全部关闭，记录隔离证明）。
2. 记录升级前基线（见 01 报告 §4）。
3. `php bin/migrate-v2.php --status` + `php bin/doctor.php`。
4. 按仓库正式迁移入口升级至 head（`bin/migrate-v2.php`；如涉及 persons 回填则按 `bin/migrate-persons.php` 文档流程）。
5. 升级后完整性检查、对账与业务抽样（见 03 报告）。

## 5. 是否影响发布

**是**（门禁 G1 BLOCKED）。解除条件：真实脱敏快照到位并完成上述步骤，结果写入本报告与 `03_DATA_RECONCILIATION.md`。
