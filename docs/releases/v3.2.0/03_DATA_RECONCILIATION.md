# 03 · 升级前后数据对账

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 执行工具：OpenCode

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_AUTHENTIC_PRODUCTION_SNAPSHOT
```

无真实 v3.1.0 生产脱敏快照，**未执行**升级前后逐项对账。下表为模板，数据列待真实快照到位后填写，不填写任何合成/推测数值。

## 2. 对账表（待填）

| 数据类别 | 升级前 | 升级后 | 差异原因 | 结论 |
|---|---:|---:|---|---|
| persons | — | — | — | BLOCKED |
| family_persons | — | — | — | BLOCKED |
| families | — | — | — | BLOCKED |
| memorials | — | — | — | BLOCKED |
| archives | — | — | — | BLOCKED |
| archive_files | — | — | — | BLOCKED |
| memory_facts | — | — | — | BLOCKED |
| oral_history_sessions | — | — | — | BLOCKED |
| person_relationships | — | — | — | BLOCKED |

## 3. 其他待对账项（任务书 §3.3 / §3.5）

- 关联表：person_branch_members、person_memorial_links、archive_person_links、archive_photo_tags、family_event_persons、oral_history_session_persons。
- 合并记录：person_merge_candidates、person_merge_log（撤销快照）。
- 异常态：软删除、待审核、待绑定、争议数据数量。
- 完整性检查：`php bin/check-person-integrity.php --json` → exit 0、failures=0。
- 业务抽样：普通家族人物、多家族共享人物、已合并/已撤销合并、软删可恢复、纪念馆/档案/口述历史关联、争议事实。

## 4. 参照：合成库上的完整性实测（非本门禁依据）

| 库 | 命令 | 结果 |
|---|---|---|
| `jidian_upgrade_v320`（合成 v3.1.0 结构） | `check-person-integrity.php --json`（上一轮） | `ok=true, failures=0` |
| `jidian_test_perf_v320`（合成规模种子） | `DB_DATABASE=jidian_test_perf_v320 php bin/check-person-integrity.php --json`（本轮只读） | `ok=false, failures=4750`（`active_family_persons_missing_person_id=4750`，系 `bin/seed-performance.php` 绕过 `FamilyPersonService` 直接插入 `family_persons` 的种子形态，不反映生产数据） |

## 5. 是否影响发布

**是**（门禁 G1 BLOCKED）。
