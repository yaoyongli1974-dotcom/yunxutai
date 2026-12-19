# 01 · 真实 v3.1.0 生产快照升级演练 — 升级前基线

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`（当前 HEAD）
- 执行工具：OpenCode

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_AUTHENTIC_PRODUCTION_SNAPSHOT
```

本轮仓库与运行环境中**没有**真实 v3.1.0 生产数据库脱敏快照、对应附件/验证文件脱敏副本，也没有生产快照来源证明与 SHA-256。按任务书 §3.1，不得自行连接生产数据库获取快照，也不得以合成库代替。因此本阶段标记 **BLOCKED**，未建立 `v320-production-upgrade-drill` 隔离环境，未执行真实升级、对账与回滚演练。

## 2. 已核实的替代环境（合成库，不能替代真实快照）

| 库 | 性质 | 表数 | `schema_migrations` 最大值 | 说明 |
|---|---|---:|---|---|
| `jidian_upgrade_v320` | 合成 v3.1.0 结构库（`synthetic fixture`） | 106 | `20261218_001` | 上一轮合成升级演练所用，**不是**真实生产快照 |
| `jidian_test_perf_v320` | 生产规模合成库（`bin/seed-performance.php` 种子） | 106 | `20261218_001` | persons 1216、family_persons 6215、person_relationships 50005、archives 3212、ai_workflows 500、notifications 5001；库大小 32.78 MB |

发现：`jidian_test_perf_v320` 上执行 `bin/check-person-integrity.php --json` 返回 `ok=false, failures=4750`（`active_family_persons_missing_person_id=4750`）。原因：该库的 `family_persons` 由 `bin/seed-performance.php` 直接插入、绕过了 `FamilyPersonService` 的 persons 主表同步；**属于测试种子的合成数据形态，不是生产数据问题**，但该库不能被用作“完整性通过”的升级基线。该发现已记录，不影响本轮门禁结论。

## 3. 解除阻断所需的输入（任务书 §3.1）

1. 真实 v3.1.0 生产数据库脱敏快照（例如 `mysqldump --single-transaction --no-tablespaces`），含：
   - 数据库版本、字符集、表结构；
   - `schema_migrations` 迁移版本记录；
   - 附件/上传文件、验证文件的脱敏副本；
   - 快照生成时间、来源证明、SHA-256、脱敏操作记录。
2. 快照由用户或授权运维人员提供；OpenCode 不自行连接生产库。

## 4. 拿到快照后的验收步骤（待执行）

1. 建隔离环境 `v320-production-upgrade-drill`：库 `jidian_v320_prod_drill`、独立附件目录、禁止访问生产库、关闭外部通知/支付/邮件/生产定时任务。
2. 升级前基线：逐表行数（persons、family_persons、families、memorials、archives、archive_files、person_relationships、person_branch_members、person_memorial_links、archive_person_links、archive_photo_tags、family_event_persons、memory_facts、oral_history_sessions、person_merge_candidates、person_merge_log 等）+ 软删/待审核/待绑定/争议数量 + 外键/逻辑关联完整性。
3. `php bin/migrate-v2.php --status` → `php bin/doctor.php` → 正式迁移入口升级至 head。
4. 升级后对账 + `php bin/check-person-integrity.php --json`（exit 0，failures=0）+ 业务抽样 + 备份与隔离恢复回滚（整库恢复策略）。

## 5. 是否影响发布

**是**（门禁 G1 BLOCKED）。未提供真实生产快照前，v3.2.0 不具备正式生产发布条件。
