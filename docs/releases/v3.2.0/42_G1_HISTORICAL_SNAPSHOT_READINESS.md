# 42 · G1 历史快照升级演练准备与差距（Phase 1 · 工作包 B）

- 执行时间：2026-12-19（+08:00）
- 基线 HEAD：`46c72db977bdf48ff9b32074b3247be767d4ed73`
- 分支：`audit/v3.2.0-release-readiness`
- 性质：只读盘点与演练准备差距评估；**未执行任何升级、导入、回滚或生产操作**

---

## 1. 当前状态

```text
G1 = BLOCKED
REASON = NO_AUTHENTIC_PRODUCTION_SNAPSHOT
```

- 无真实 v3.1.0 生产脱敏快照（SQL 转储）、无对应附件/验证文件脱敏副本、无来源证明/SHA-256/脱敏记录；无生产库只读凭据。
- 任何本地数据库（`jidian`、`jidian_upgrade_v320`、`jidian_test_v320*`、`jidian_test_perf_v320`）均为开发/测试/合成库，**不得作为真实历史快照**。
- 已有材料：`28_G1_REAL_V310_SNAPSHOT_UPGRADE_REPORT.md`、`29_G1_ROLLBACK_AND_RESTORE_EVIDENCE.md`、`docs/releases/v3.2.0/tools/g1_real_snapshot_drill.sh`、`docs/releases/v3.2.0/37_PRODUCTION_READINESS_OPERATOR_RUNBOOK.md`。

## 2. 现有工具与代码盘点（真实文件）

| 组件 | 路径 | 现状 |
|---|---|---|
| 迁移执行器 | `bin/migrate-v2.php` | 支持 `--status`；74 个迁移；`schema_migrations`（version/name/checksum/executed_at/status/error）；重复执行幂等，failed 可重试 |
| 人物回填 | `bin/migrate-persons.php` | `--dry-run`、`--batch`、`--resume`；deceased→persons、memorials.person_id、family_persons→persons、歧义注册 `person_merge_candidates` |
| 完整性检查 | `bin/check-person-integrity.php` | 硬性检查（缺 `person_id`、孤儿、跨表引用等）+ 警告（待人工绑定候选、无快照合并日志、同族重复）；`--json`；exit 0/1 |
| 备份 | `bin/backup.php` | `--keep`、`--no-uploads`；AES-256-GCM（需 `BACKUP_ENCRYPTION_KEY`）+ manifest HMAC；产出 `database/uploads/verifications/config` 四产物 |
| 备份校验 | `bin/restore-check.php` | 校验产物 sha256/bytes、manifest、可解密性 |
| 恢复演练 | `bin/restore-drill.php` | `--backup --database --restore-dir`；9 阶段（source_snapshot/backup_authentication/decrypt_artifacts/database_import/file_restore/file_hash_check/doctor/migration_status/business_snapshot）；目标库名须含 `restore_drill`；输出 JSON/MD 报告 |
| 自检 | `bin/doctor.php` | 必需表/迁移缺失阻断；生产配置/定时任务警告 |
| 预检 | `bin/production-preflight.php` | `--expected-sha --app-env --worker-pid-file --cron-file --cron-check --provider-probe` 等 |
| 演练脚本 | `docs/releases/v3.2.0/tools/g1_real_snapshot_drill.sh` | 默认 `DRY_RUN=1` 仅校验环境与快照 SHA；`DRY_RUN=0 CONFIRM=YES` 才建隔离库、导入、备份、迁移、完整性检查；要求 `DRILL_DB` 含 `drill`、禁止 `jidian`；`sh -n` 通过 |
| 升级相关迁移 | `database/migrations/20261215_001/002/003`、`20261216_001`、`20261217_001/002`、`20261218_001` | persons 主表/person_directory/全文索引/匿名化/archive links/person_directory 去重 等（具体以迁移文件为准） |

## 3. 现有演练脚本已具备 / 缺失能力

**已具备**：

- 环境变量必填校验、`DRILL_DB` 含 `drill` 且非 `jidian` 的保护；
- 快照 SHA-256 校验；
- `DRY_RUN=1` 默认只读；
- 建隔离库、导入 SQL、升级前备份、`migrate-v2 --status/执行/重复执行`、`check-person-integrity --json` 的串行步骤；
- 输出恢复演练命令提示（`restore-drill.php`）。

**Phase 2 需补齐（差距）**：

1. **附件与验证文件缺失**：脚本只处理 `SNAPSHOT_SQL`，未导入/校验与数据库同一时间点的 `uploads` / `verifications` 脱敏副本，也无附件清单与 SHA-256 校验；无法满足“数据库与附件作为整体验证”。
2. **结构化前后对账缺失**：未产出统一 JSON 的升级前/后逐表行数、关键业务计数、软删/待审核/待绑定/争议数量对比；目前仅输出表数量与迁移版本。
3. **升级前完整备份的加密要求**：`bin/backup.php` 需 `BACKUP_ENCRYPTION_KEY` 才加密；脚本未强制要求或记录加密状态。
4. **回滚编排缺失**：脚本仅打印 `restore-drill.php` 提示，未自动执行隔离库恢复、前后计数对照与完整性复核。
5. **业务抽样验证缺失**：未自动抽样普通/多家族共享/已合并/撤销/软删可恢复/纪念馆-档案-口述关联/争议事实人物并验证身份未错配。
6. **失败矩阵**：未演练迁移中断恢复（坏 SQL → failed → 修正重跑）、checksum 不一致、附件缺失等场景在真实快照上的表现。
7. **敏感信息保护**：未检查快照中是否残留明文敏感数据（需依赖负责人提供的脱敏记录与抽样检查）。
8. **执行环境**：本机可用 CLI/DB，但无真实快照；本机存在 MariaDB 11.8.9、PHP 8.4.29（与生产版本一致性待确认）。

## 4. 真实快照资源前置清单（负责人需提供）

| 资源 | 要求 | 当前 |
|---|---|---|
| v3.1.0 生产数据库脱敏快照 | `mysqldump --single-transaction --no-tablespaces`；含表结构 + `schema_migrations` 版本记录；文件名/路径可读 | 无 |
| 快照元信息 | 来源环境、生成时间、数据库版本/字符集、SHA-256、脱敏操作记录、合法测试授权 | 无 |
| 附件副本 | 与快照同一时间点的 `uploads`（及 `verifications`）脱敏副本，或独立目录 + 清单/SHA-256 | 无 |
| 隔离环境 | 独立数据库实例/库名含 `drill`、独立附件目录、禁止访问生产库、关闭外部通知/支付/邮件/生产定时任务 | 可自建本地隔离库；无授权执行真实数据演练 |
| 执行授权 | 负责人明确授权真实快照在隔离环境升级与回滚 | 未授权 |

## 5. Phase 2 准备动作（不依赖真实快照即可先做）

1. 扩展 `tools/g1_real_snapshot_drill.sh`（或配套 PHP 脚本）支持 `--uploads-archive` / `--uploads-sha256`、逐表基线 JSON、前后对账 JSON、业务抽样报告、恢复演练编排、退出码与日志归档；**不修改 `bin/` 生产脚本**（除非发现真实缺陷并单独评审）。
2. 准备 42/43/44 证据模板与混合字段（环境、SHA、快照哈希、耗时、失败/恢复）。
3. 在本地合成库上回归脚本（仅作为脚本健壮性测试，报告中明确标注“合成”，不替代真实快照）。

## 6. 结论

- **G1 维持 BLOCKED**（`NO_AUTHENTIC_PRODUCTION_SNAPSHOT`）。
- 现有工具链可复用，主要差距为真实快照+附件资源、演练脚本的附件/对账/回滚编排与业务抽样能力。
- 未执行任何真实升级/恢复操作；未使用合成数据冒充真实快照。
