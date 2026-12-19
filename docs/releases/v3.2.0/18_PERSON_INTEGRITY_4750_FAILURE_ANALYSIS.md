# 18 · 人物完整性检查 4750 条失败复核

- 复核时间：2026-12-19（+08:00）
- 复核对象：`jidian_test_perf_v320`（合成“生产规模”性能库）上 `DB_DATABASE=jidian_test_perf_v320 php bin/check-person-integrity.php --json`
- 原始输出：`docs/releases/v3.2.0/evidence/integrity-perf-v320-4750-raw.json`（本次复核重新执行，exit code 1）
- 复核工具：OpenCode（只读 SQL + 代码核查）

## 1. 结论

**4750 条失败全部属于同一项检查 `active_family_persons_missing_person_id`，全部来自 `bin/seed-performance.php` 的合成种子数据（created_by=6、`PERF-Person-*`、100 个 PERF 家族），不经过任何业务 Service 写链路；不属于产品缺陷，不影响正式生产数据。** 未发现真实业务缺陷（P0/P1/P2/P3 新增 = 0）。

**重要附注**：本轮复核推翻了上一轮文档中“绕过业务 services 直接写库”之外的一部分隐含解释——见 §3.4，种子直接插 `family_persons` 后没有生成 `persons` 行，但 `person_relationships` 的 50000 条边全部指向这些无 `person_id` 的 `family_persons`；`check-person-integrity.php` 的 `orphan_person_relationships_*` 只校验 `family_persons` 行存在，不校验 `person_id` 是否为非空，因此这 50000 条关系在完整性检查里计为 0 失败。此为检查器口径说明（不是漏报真实数据损坏：关系引用的是 `family_persons.id`，该行存在）。

## 2. 检查器真实规则（`bin/check-person-integrity.php`）

```sql
-- active_family_persons_missing_person_id（失败项）
SELECT COUNT(*) FROM family_persons fp
WHERE fp.deleted_at IS NULL AND fp.person_id IS NULL
  AND NOT EXISTS (
      SELECT 1 FROM person_merge_candidates c
      WHERE c.family_id = fp.family_id AND c.status = 'pending'
        AND c.reason LIKE CONCAT('%family_person_id=', fp.id, '%')
  );
-- 其余检查：family_persons_orphan_person_id、active_family_persons_pointing_deleted_person、
-- memorials_orphan_person_id、deceased_orphan_person_id、各链接表 orphan_*（以 family_persons.id 存在为准）、
-- orphan_oral_history_sessions_interviewee
```

## 3. 4750 条失败分类（按真实检查项的 SQL 结果）

### 3.1 检查项结果分类（原始 JSON）

| 检查项 | 数量 |
|---|---:|
| `active_family_persons_missing_person_id` | **4750** |
| `family_persons_orphan_person_id` | 0 |
| `active_family_persons_pointing_deleted_person` | 0 |
| `memorials_orphan_person_id` | 0 |
| `deceased_orphan_person_id` | 0 |
| `orphan_person_memorial_links_person` | 0 |
| `orphan_person_branch_members_person` | 0 |
| `orphan_archive_person_links_person` | 0 |
| `orphan_archive_photo_tags_person` | 0 |
| `orphan_family_event_persons_person` | 0 |
| `orphan_memory_facts_person` | 0 |
| `orphan_person_relationships_person_a` / `_b` | 0 / 0 |
| `orphan_oral_history_sessions_interviewee` | 0 |
| warnings：pending_review_candidates_open / pending_manual_binding / old_merge_logs_without_snapshot / same_family_duplicate_person_links | 0 / 0 / 0 / 0 |

任务书 §4.1 提议的“缺少 persons 主记录 / person_id 无效 / memorials.person_id 无效 / 关联人物重复 / 已合并人物仍被活跃引用 / 软删除状态不一致 / 家族关联状态不一致 / 测试夹具绕过业务服务 / 其他”不是检查器的真实分类；按真实检查项，4750 条**全部**是“活跃 family_persons 行 `person_id IS NULL` 且未登记待人工绑定候选”。下面给出对应子类分析。

### 3.2 按 created_by / 来源归属拆分

| created_by | 行数 | person_id NULL 数 | 来源 |
|---|---:|---:|---|
| 2（demo@example.com） | 5 | 0 | `install --fresh --demo` → DemoSeeder → `FamilyPersonService::create` |
| 5（`bench-*@example.test`） | 1210 | 0 | `tests/performance/v320_workbench_benchmark.php` 直接 insert persons + family_persons（带 person_id） |
| 6（`perf-seed@example.invalid`） | 5000 | **5000（其中活跃 4750、软删 250）** | `bin/seed-performance.php` 批量 `insertBatch('family_persons', …)`，**不含 person_id 列** |

核验 SQL（本轮执行）：

```sql
SELECT created_by, COUNT(*) c, SUM(person_id IS NULL) n FROM family_persons GROUP BY created_by;
-- 2 => 5 / 0 ;  5 => 1210 / 0 ;  6 => 5000 / 5000
SELECT SUM(deleted_at IS NULL), SUM(deleted_at IS NOT NULL)
FROM family_persons WHERE created_by = 6;   -- 4750 / 250
SELECT COUNT(*) FROM family_persons fp JOIN families f ON f.id = fp.family_id
WHERE fp.deleted_at IS NULL AND fp.person_id IS NULL
  AND (f.slug LIKE 'perf-family-%' OR f.name LIKE 'PERF-%');  -- 4750
SELECT COUNT(*) FROM family_persons fp JOIN families f ON f.id = fp.family_id
WHERE fp.deleted_at IS NULL AND fp.person_id IS NULL
  AND NOT (f.slug LIKE 'perf-family-%' OR f.name LIKE 'PERF-%');  -- 0
SELECT COUNT(*) FROM family_persons WHERE created_by = 6 AND person_id IS NOT NULL;  -- 0
SELECT COUNT(*) FROM audit_logs WHERE action = 'person.create' AND actor_user_id = 6; -- 0
```

### 3.3 失败行特征

```sql
SELECT id, family_id, person_id, name, created_by, deleted_at, created_at
FROM family_persons WHERE deleted_at IS NULL AND person_id IS NULL ORDER BY id LIMIT 5;
-- 1216 | 5 | NULL | PERF-Person-000001 | 6 | NULL | 2026-12-18 12:39:00
-- 1217 | 6 | NULL | PERF-Person-000002 | 6 | NULL | 2026-12-18 12:39:00
-- 1218 | 7 | NULL | PERF-Person-000003 | 6 | NULL | 2026-12-18 12:39:00
-- ...
```

- 4750 行全部 `id` 区间 1216..6215、`created_by=6`、`created_at=2026-12-18 12:39:00`（与 `seed-performance.php` 一次运行吻合）。
- 分布：95 个 PERF 家族（families id 5..100 中除 5 个软删导致不足 50 的家族），每家族约 50 条。
- 无任何 `person_merge_candidates` 记录（0 行）——种子从未登记候选，检查器无法豁免。
- `person_directory` 行数 1216（= persons 表行数，没有来自这 4750 条的行）。
- 关系表：`person_relationships` 50000 行全部引用存在于 `family_persons` 的 id（其中引用的 `person_id IS NULL` 行 50000 条），该表按 `family_persons.id` 引用，属关系模型允许的形态（`person_relationships.person_a_id` 外键指向 `family_persons.id`）。

### 3.4 写入来源与业务链路对照

| 项 | 证据 |
|---|---|
| 种子代码直接写 `family_persons` | `bin/seed-performance.php` 约 L284：`insertBatch('family_persons', ['family_id','name','gender',…])`，**列清单无 `person_id`** |
| 业务写链路必带 `person_id` | `app/Services/FamilyPersonService::create()`（L46–L84）在事务内先 `Db::insert('persons', …)` 再 `Db::insert('family_persons', ['person_id' => $personId, …])`；`update/delete/restore/transfer` 同样同步 |
| `Memorial::create()` | 同时创建 persons + deceased 镜像，已测（demo 数据 persons=6，family_persons person_id 全非空） |
| 升级回填 | `bin/migrate-persons.php`（v3.1 U1）只为既有历史数据回填，不参与日常写入；`install.php --fresh --demo` 生成的 demo 数据全部有 person_id |
| 新装 + demo 完整性 | `jidian_test_v320_finalcheck`（本轮 `install --fresh --demo` 新建）：`check-person-integrity` `ok=true, failures=0` |
| 真实测试库 | `jidian_test_v320`（PR 测试库）：`ok=true, failures=0`；`jidian_upgrade_v320`（合成 v3.1.0 升级库）：`ok=true, failures=0` |
| 是否可能由正常业务操作产生 | **否**：所有业务写入路径均经由 `FamilyPersonService`（或 `Memorial`）创建 `persons`；数据库 `family_persons.person_id` 列可空（为了兼容历史/待人工绑定），代码层没有“活跃且无候选”的合法写入路径 |
| 是否来自测试 fixture | **是**：`bin/seed-performance.php` 仅允许库名含 `perf` 运行（`limits()`/库名守卫），且全部数据带 `PERF-` 标记、`perf-seed@example.invalid` 用户；重跑会先清理 |

## 4. 抽样追踪（每类 1–2 条代表性记录）

| 类别（对应检查项） | 抽样 | 主表 | 关联表 | 是否经业务 Service | 来源 | 是否业务允许状态 | 是否影响生产 |
|---|---|---|---|---|---|---|---|
| `active_family_persons_missing_person_id` | fp.id=1216（family_id=5, person_id NULL, created_by=6） | 无对应 persons 行（persons 表 1–1216 中无 created_by=6 的行） | 无 person_links / 无 merge 候选；`person_relationships` 按 `family_persons.id` 可引用 | 否（`audit_logs` 中 actor_user_id=6 的 `person.create` = 0） | `seed-performance.php` 批量插入 | 否（业务写路径必同步 persons） | 否（`perf` 隔离库、`PERF-` 标记） |
| 同上（软删行） | fp.id=?，`deleted_at IS NOT NULL` 且 `person_id IS NULL`（250 条） | — | — | 否 | 同上 | 否（软删行不参与检查） | 否 |
| `family_persons_orphan_person_id` | 无（0 行） | — | — | — | — | — | — |
| `person_relationships` 孤儿 | 无（0 行，因按 `family_persons.id` 检查且被引用行都存在） | — | — | — | — | — | — |
| 其他检查项 | 均 0 | — | — | — | — | — | — |

（抽样 SQL 与输出见 §3.2–§3.3；`audit_logs` 检查：`SELECT COUNT(*) FROM audit_logs WHERE action='person.create' AND actor_user_id=6` → 0。）

## 5. 为什么不会在正常业务写链路中出现

1. `FamilyPersonService::create()` 在同一事务中先建 `persons` 再带 `person_id` 建 `family_persons`；`update()` 保持 `person_id` 不变；`delete()/restore()` 只改 `deleted_at`；`transfer()` 重新指向目标家族并保留 `person_id` 且清理旧家族遗留关联。
2. `Memorial::create()` 同步建 `persons`+`deceased` 并把 `person_id` 写入 `memorials`/`deceased`。
3. `bin/migrate-persons.php` 只对历史数据一次性回填，不产生新的 NULL。
4. 唯一产生 `person_id IS NULL` 活跃行的路径是**绕过 Service 直接批量插入**（性能种子）或**历史回填遇同名冲突登记候选**（此时会被检查器按 `person_merge_candidates.status='pending'` 豁免，计入 `warnings.active_family_persons_pending_manual_binding`）。
5. 本轮在全新 `install --fresh --demo` 库上验证 `failures=0`，在 PR 测试库 `jidian_test_v320` 与合成升级库 `jidian_upgrade_v320` 上均 `failures=0`。

## 6. 重新执行完整性检查（不得简单关闭或降低标准）

| 库 | 命令 | 结果 |
|---|---|---|
| `jidian_test_v320_finalcheck`（本轮 fresh install + demo） | `DB_DATABASE=… php bin/check-person-integrity.php --json` | `ok=true, failures=0`，exit 0 |
| `jidian_test_v320` | 同上 | `ok=true, failures=0`，exit 0 |
| `jidian_upgrade_v320` | 同上 | `ok=true, failures=0`，exit 0 |
| `jidian_test_perf_v320` | 同上（原始 JSON 已归档） | `ok=false, failures=4750`，exit 1（保持，不关闭检查器、不降低标准、不改库） |

**处置建议（不在本轮执行）**：`bin/seed-performance.php` 可在插入 `family_persons` 前同步插入 `persons` 并回填 `person_id`，让性能库也通过完整性检查；因本轮任务禁止扩大范围，登记为 P3 改进（测试种子工具，不影响生产代码）。不删除/不修改 `jidian_test_perf_v320`（等待授权）。

## 7. 缺陷判定

| 项 | 判定 |
|---|---|
| 是否发现真实业务缺陷（P0/P1/P2/P3） | **无** |
| 是否测试夹具问题 | **是**（100% 可由 `bin/seed-performance.php` 批量直插复现，且业务 Service 无对应路径） |
| 是否影响正式生产数据 | 否（隔离 `perf` 库 + `PERF-` 标记 + 非生产用户） |
| 检查器是否被降低标准 | 否（检查器未改；原样报 `ok=false/failures=4750`） |

## 8. 未验证 / 限制

- 未在生产库上跑（无生产访问凭据，遵守任务纪律）。
- `bin/seed-performance.php` 修复（补 persons 同步）未实施，登记为 P3。
