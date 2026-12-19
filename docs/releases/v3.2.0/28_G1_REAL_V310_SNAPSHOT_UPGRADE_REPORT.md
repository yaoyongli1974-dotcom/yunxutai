# 28 · G1 真实 v3.1.0 历史数据库快照升级报告

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`096f140194407dc5a496e1acb0b3a849e47339a5`（分支 `audit/v3.2.0-release-readiness`）
- 执行工具：OpenCode（只读代码审查 + 环境核验；未执行真实升级）

---

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_AUTHENTIC_PRODUCTION_SNAPSHOT
```

当前环境**没有**真实 v3.1.0 生产数据库脱敏快照（文件搜索、环境变量、挂载点均未发现；无生产库连接配置，且禁止自行连接生产库）。按任务书 §2.3 / §4 要求，未用合成库替代，G1 保持 **BLOCKED**。本轮完成了只读代码审查、验证脚本准备与执行手册（`37_PRODUCTION_READINESS_OPERATOR_RUNBOOK.md`）。

## 2. 历史快照检查（T02.1）

| 检查项 | 结果 |
|---|---|
| 本地/挂载路径是否存在 v3.1.0 快照文件 | 否（`find / -maxdepth 4` 查找 `*v310*snapshot*`、`*prod*snapshot*`、`*snapshot*.sql*` 等无结果） |
| 是否有快照来源/时间/SHA-256/脱敏记录 | 无 |
| 是否有生产库只读凭证或连接配置 | 无（`.env` 仅本地开发配置） |
| 本地现有数据库性质 | 全部为开发/测试/合成库（`jidian` 为 v3.1 结构开发库；`jidian_upgrade_v320`、`jidian_test_v320*`、`jidian_test_perf_v320` 为合成测试库），**均不得称为真实历史快照** |
| 是否连接生产库 | 未连接（遵守禁止事项） |

## 3. 当前代码审查清单（以当前仓库为准）

### 3.1 迁移体系

- 迁移目录：`database/migrations/*.php`，共 **74** 个迁移文件。
- 执行器：`bin/migrate-v2.php`（`php bin/migrate-v2.php --status` 只读；默认按版本号顺序执行）。
  - 迁移记录表 `schema_migrations(version,name,checksum,executed_at,status applied|failed,error)`；
  - 已 applied 且 checksum 一致跳过；failed 允许原样重试；MySQL DDL 隐式提交，迁移自身需 `IF NOT EXISTS`/前置检查保证可重跑。
- v3.1/v3.2 新增迁移：

| 迁移 | 作用 |
|---|---|
| `20261215_001_v310_persons_core.php` | 创建 `persons`、`person_merge_candidates`、`person_directory` 视图；`family_persons/memorials/deceased.person_id` |
| `20261215_002_v310_deceased_lunar_fields.php` | `deceased` 新增 6 个农历字段 |
| `20261215_003_v310_search_fulltext.php` | `persons/archives/family_events/family_heirlooms` FULLTEXT 索引（`information_schema.statistics` 守卫） |
| `20261216_001_v320_person_merge_snapshot.php` | 人物合并快照/撤销支持字段 |
| `20261217_001_v320_archive_links.php` | 档案与纪念馆/事件关联表 |
| `20261217_002_v320_family_contributions.php` | 家族贡献记录表 |
| `20261218_001_v320_person_directory_dedup.php` | `person_directory` 1:N 去重修复 |

### 3.2 人物主数据与相关服务（当前函数清单）

| 文件 | 函数 | 作用 |
|---|---|---|
| `bin/migrate-persons.php` | CLI（`--dry-run`、`--batch=500`、`--resume`、`--help`） | 幂等回填：`deceased→persons`、回写 `deceased.person_id`/`memorials.person_id`、`family_persons→persons`（唯一精确匹配才关联；冲突/歧义写入 `person_merge_candidates`，不自动合并） |
| `app/Services/FamilyPersonService.php` | `create`、`update`、`delete`、`restore`、`transfer`、`linkMemorial`、`getVisible`、`listVisible`、`visibleRows`、`timeline` | 家族人物写路径事务同步 `persons` 主表；删除/恢复/转移保护共享人物；`create`（L17）与 `transfer`（L491）为升级后行为关键点 |
| `app/Services/GenealogyService.php` | `submit`、`review`、`revoke`、`dispute`、`relations`、`tree`、`createBranch`、`branches`、`updateBranch`、`deleteBranch`、`assignBranch`、`mergePersons` | 关系提交/审核/撤销/异议、支系、人物合并（含快照与撤销） |
| `app/Services/PersonDetailService.php` | `extras` | 人物详情跨域聚合（关系/口述/事实来源/争议） |
| `app/Services/ContributionService.php` | `extras`、`record`、`forUser` | 家族贡献记录 |
| `bin/check-person-integrity.php` | CLI `--json` | 只读完整性检查：活跃 `family_persons` 缺 `person_id`、孤儿 `person_id`、关联表孤儿、待审/待人工绑定等 warning；exit 0/1 |
| `app/Core/Db.php` | `transaction`、`query`、`insert`、`update` 等 | 数据访问与事务（无 savepoint；外层不可嵌套服务事务） |

### 3.3 备份与恢复工具

`bin/backup.php`（AES-256-GCM + manifest HMAC，`--keep`）、`bin/restore-check.php`（校验 manifest/产物）、`bin/restore-drill.php`（隔离库恢复 + 9 阶段 + `--inject` 故障注入）、`bin/doctor.php`（必需表/迁移/配置/定时任务自检）。详见 `29` 报告。

## 4. 升级前基线要求（T02.2，待真实快照后执行）

对隔离导入的 `jidian_v320_prod_drill`（独立库、独立附件目录、关闭外部通知/支付/邮件/生产定时任务）执行并记录：

1. 表结构与索引（表数量、各表 DDL）；`schema_migrations` 版本与状态。
2. 逐表记录数；重点：
   - `persons`、`family_persons`、`families`、`memorials`、`deceased`
   - `archives`、`archive_files`、`person_relationships`、`person_branch_members`、`person_memorial_links`、`archive_person_links`、`archive_photo_tags`、`family_event_persons`
   - `memory_facts`、`oral_history_sessions`、`person_merge_candidates`、`person_merge_log`
3. 软删除 / 待审核 / 待绑定 / 争议数据数量。
4. 外键与逻辑关联完整性（孤儿引用、空 `person_id` 数量、重复 `family_persons→person_id`）。
5. 关键业务字段完整性（姓名、日期、隐私、状态等非空/合法值）。

## 5. 本地只读基线验证（合成库，仅证明脚本/代码当前状态）

| 数据库 | 性质 | 表数 | `schema_migrations` 最大版本 | `check-person-integrity` |
|---|---|---:|---|---|
| `jidian_test_v320_finalcheck` | 本轮 `install --fresh --demo` 新建 | 106 | `20261218_001` | `ok=true, failures=0` |
| `jidian_test_v320` | 测试库 | 106 | `20261218_001` | `ok=true, failures=0` |
| `jidian_test_v320_regress` | 本地回归库 | 106 | `20261218_001` | `ok=true, failures=0`（回归套件通过） |
| `jidian_upgrade_v320` | **合成** v3.1.0 结构库 | 106 | `20261218_001` | `ok=true, failures=0` |
| `jidian_test_perf_v320` | **合成**性能种子库 | 106 | `20261218_001` | `ok=false, failures=4750`（seed-performance 种子绕过 services，见 `18` 报告） |

上述均为合成/测试数据，**不构成 G1 PASS**。

## 6. 验证脚本与执行手册

- 新增脚本：`docs/releases/v3.2.0/tools/g1_real_snapshot_drill.sh`
  - 前置强制：`SNAPSHOT_SQL`、`SNAPSHOT_SHA256`（sha256sum 校验）、`DRILL_DB` 必须含 `drill` 且不得为 `jidian`；`DRY_RUN=1` 默认仅校验，不写库；`DRY_RUN=0` 需 `CONFIRM=YES`。
  - 流程：导入隔离库 → 表数/迁移基线 → `bin/backup.php` → `migrate-v2 --status`/`doctor` → 两次 `migrate-v2`（幂等）→ `check-person-integrity --json` → 提示 `restore-drill` 回滚命令。
  - 验证：`sh -n` 通过；无环境变量试运行按预期拒绝（`ERROR: 缺少 SNAPSHOT_SQL`）。**未对真实快照执行**。
- 完整操作步骤见 `37_PRODUCTION_READINESS_OPERATOR_RUNBOOK.md`。

## 7. 升级验证步骤（真实快照到位后执行，T02.3）

1. 在隔离环境建库 `jidian_v320_prod_drill` 并导入快照；记录 §2 所需快照元数据（来源、版本、生成时间、SHA-256、脱敏记录、授权）。
2. 执行升级前基线（§4）并留档。
3. `DB_DATABASE=jidian_v320_prod_drill php bin/backup.php --keep=2`（升级前可恢复备份，建议配置 `BACKUP_ENCRYPTION_KEY`）。
4. `php bin/migrate-v2.php --status` → `php bin/doctor.php` → `php bin/migrate-v2.php`（记录每个迁移版本执行状态、耗时）→ 再次执行验证幂等。
5. `php bin/check-person-integrity.php --json`（要求 exit 0、failures=0）。
6. 升级后对账：逐表前后对比（`03` 报告模板），检查 `persons`/`family_persons`/`memorials` 关联、`person_directory` 去重、合并候选与 `person_merge_log` 快照、跨家族引用、软删/恢复。
7. 业务抽样与权限验证（普通人物、多家族共享人物、已合并/已撤销、软删可恢复、纪念馆/档案/口述历史关联、争议事实）。
8. 在隔离环境执行恢复/回滚演练（见 `29` 报告）。

## 8. 解除阻断所需资源（请负责人提供）

1. 真实 v3.1.0 生产数据库脱敏快照（`mysqldump --single-transaction --no-tablespaces`），含：数据库版本、字符集、表结构、`schema_migrations` 记录、生成时间、来源证明、SHA-256、脱敏操作记录；以及附件/上传/验证文件脱敏副本（如需验证文件恢复）。
2. 或提供只读生产副本访问方式（由授权运维执行导出；OpenCode 不自行连接生产）。
3. 明确授权使用该快照进行隔离演练及结果使用范围。

## 9. 是否影响生产发布

**是**。G1 保持 **BLOCKED**；在真实快照升级与回滚验证完成前，不能解除生产发布门禁。
