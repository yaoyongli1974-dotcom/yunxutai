# 75 · Phase 2.2 恢复演练、备份验证与 RPO/RTO 口径复核（G7）

- 执行时间：2026-12-22T14:49+08:00
- 环境类型：LOCAL（无真实 COS 测试前缀；无生产等价环境）
- 代码 SHA：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`
- 测试运行 ID：无（真实 COS DR 演练 `NOT_RUN`）
- 执行工具：OpenCode

## 1. 结论

```text
G7 = NOT_RUN（BLOCKED，缺真实 COS 测试环境与独立演练资源）
dr_restore_test = NOT_RUN
```

Phase 2.2 要求的真实 COS + 独立测试库恢复演练未执行；本轮未产生新的 RPO/RTO 数值。

## 2. 历史 RPO 口径纠正（必须保留说明）

此前 Phase 1 报告中的两组数字：

- 小数据集（备份 `20261218-103026`）：RTO 1839 ms / RPO 28 s；
- 合成规模库 `jidian_test_perf_v320`（备份 `20261218-124054`）：RTO 3916 ms / RPO 17 s。

复核原报告与证据文件（`docs/reviews/evidence/v3.2.0/restore-drill-20261218-*-PASS.json`）：

- 这两次均为**本地合成数据**演练，**无真实 COS 参与**；`rpo_seconds_measured` 按“备份创建时间到演练开始时间”的差值计算（即备份年龄/时点差），**不是**“最后一笔已确认业务提交丢失窗口”的实测数据；不得沿用为 Phase 2.2 的真实 RPO。
- 原报告的“RTO”为 `bin/restore-drill.php` 9 个阶段耗时之和（至数据库/文件恢复与校验完成），未包含生产等价应用可用验证。
- 历史数值保留为本地合成基准，仅作参考，不得作为生产或真实 COS 承诺。

## 3. Phase 2.2 要求的测量方法（已定义，待执行）

在独立测试库 + 真实 COS 测试前缀下：

```
T1 = 最后一笔已确认提交的业务写入时间
T2 = 备份开始时间
T3 = 备份完成时间
T4 = 恢复操作开始时间
T5 = 恢复完成时间
T6 = 恢复后最后一笔可确认存在的业务写入时间
实际 RPO = T1 - T6（若 T6 >= T1 则记录实际丢失为 0）
```

无法精确测量时必须标记 `RPO_NOT_MEASURED`，不得用备份年龄代替。

RTO 以“业务恢复可用”为终点（数据库恢复完成 + 应用恢复完成 + 文件访问验证完成），并至少执行两轮独立演练，不选择性只报最好一次。

## 4. 待执行演练内容（NOT_RUN）

| 项 | 状态 |
|---|---|
| 独立测试数据库备份/完整性验证/恢复 | **NOT_RUN（真实 COS 环境）**（本地历史合成演练见上，不计入） |
| 恢复后 COS 档案对象读取 | **NOT_RUN** |
| Multipart 未完成任务恢复 | **NOT_RUN** |
| 已登记档案文件核验（SHA-256/大小/对象存在） | **NOT_RUN** |
| 迁移任务恢复 | **NOT_RUN** |
| 审计记录核验 | **NOT_RUN** |
| 两轮独立 RPO/RTO 测量 | **NOT_RUN** |

## 5. 现有本地备份/恢复能力核查（历史证据，非本轮真实 COS）

- `bin/backup.php`：AES-256-GCM + manifest HMAC + 0600；本地合成备份 `storage/backups/20261218-124054`。
- `bin/restore-drill.php`：9 阶段恢复演练（source_snapshot/backup_authentication/decrypt_artifacts/database_import/file_restore/file_hash_check/doctor/migration_status/business_snapshot）；历史本地 PASS。
- 本轮 `bin/test.sh` 605 通过 / 0 失败包含备份恢复相关测试（FAKE/本地）。

## 6. 缺陷与验收结论

- 新增 P0/P1：无（未执行真实 COS 操作）。
- 口径缺陷：历史 RPO 定义不满足 Phase 2.2 的 `T1-T6` 要求，本报告已明确纠正并禁止沿用；待真实环境按新方法重测。
- **G7 NOT_RUN / BLOCKED**。
