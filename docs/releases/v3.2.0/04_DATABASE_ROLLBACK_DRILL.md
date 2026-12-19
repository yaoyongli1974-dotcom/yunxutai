# 04 · 数据库回滚演练（真实 v3.1.0 快照）

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 执行工具：OpenCode

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_AUTHENTIC_PRODUCTION_SNAPSHOT
```

真实生产快照未提供，故未对其执行“升级前备份 → 隔离恢复 → 完整性核对”的回滚演练。回滚策略沿用项目既有整库恢复策略（非逐条反向迁移），见 `docs/reviews/V3.2.0_PUBLISH_GATE_CLOSURE.md` 与 `docs/reviews/V3.2.0_PRODUCTION_READINESS.md`。

## 2. 参照：上一轮合成库备份恢复演练（非本门禁依据）

| 项 | 备份 `20261218-103026`（小数据集） | 备份 `20261218-124054`（合成规模库） |
|---|---|---|
| 恢复演练 | PASS 9/9 阶段 | PASS 9/9 阶段 |
| RTO | 1839 ms（目标 14400 s） | 3916 ms（目标 14400 s） |
| RPO | 28 s（目标 86400 s） | 17 s（目标 86400 s） |
| 产物校验 | 4 产物 sha256/bytes 匹配 | `restore-check` exit 0，4 产物匹配 |
| 故障注入 | `HASH_MISMATCH` → `E_FILE_HASH` 精确检出（1715 ms） | 同左 |
| 原始报告 | `docs/reviews/evidence/v3.2.0/restore-drill-20261218-103026-PASS.{json,md}` | `docs/reviews/evidence/v3.2.0/restore-drill-20261218-124054-perf-PASS.{json,md}`、`restore-check-20261218-124054.txt` |

## 3. 真实快照到位后需执行的回滚演练步骤

1. 升级前：`BACKUP_ENCRYPTION_KEY=*** php bin/backup.php --keep=2`（产出 AES-256-GCM + manifest HMAC）。
2. 升级至 head 并完成升级后验证。
3. 隔离环境执行：`php bin/restore-drill.php --backup=storage/backups/<stamp> --database=jidian_restore_drill_prod_v320 --restore-dir=<隔离目录>`。
4. 核对：恢复后关键表行数与升级前基线一致、核心文件 SHA-256 一致、`check-person-integrity` 通过、应用可启动；记录恢复时间（RTO）与可恢复数据时间点（RPO）。

## 4. 是否影响发布

**是**（门禁 G1 BLOCKED）。
