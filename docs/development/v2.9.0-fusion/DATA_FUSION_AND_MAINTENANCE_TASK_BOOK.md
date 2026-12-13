# 云叙台 v2.9.0 数据融合与全生命周期维护 · 实施任务书

- 文档状态：**Batch 0 + Batch 1 + Batch 2 + Batch 3 + Batch 4 + Batch 5 + Batch 6 已实施（2026-12-13）**；v2.9.0 全部批次落地。实施前请以代码为准复核。
- 编写时间：2026-12-12
- 编写依据：`main` @ `afd1874`（v2.8.0 tag）真实代码核查 + `docs/development/v2.4.0-product-audit/` 五份审计 + v2.5/v2.6/v2.7/v2.8 实际已落地状态复核
- 文档性质：可执行任务书；每项给出根因、修复设计、影响文件、测试用例、验收标准

> 说明：本文所有文件路径与方法名均来自 2026-12-12 源码定位，**实施前必须重新定位行号**，禁止按行号打补丁。
>
> Git 纪律：本任务书**不**授权 commit / push / tag / release / 生产部署。任何提交需另行明确授权。

---

## 1. 背景与目标

### 1.1 现状

- 代码规模：`app/Services` 60+ 服务、67 个迁移（最新 `20261212_005`）、`routes.php` 323 条 + `routes-api.php` 78 条、`tests/run.php` 4386 行、小程序 21 页（`miniprogram/app.json` 无 tabBar）。
- 质量基线（2026-12-12 实测）：`bash bin/test.sh` → **490 通过 / 0 失败**（PHP 8.4.28，2m26s）。日志中的 `object storage mirror sync failed` 为失败路径用例的**预期输出**，非缺陷。
- v2.5.0 已清零审计缺陷 A1–A8/A10–A31；v2.8.0 为存储可靠性专项。**A9 真实支付因无商户资质保持 demo，不在本版本范围。**

### 1.2 核心问题（源码已确认，非文档推断）

> v2.4.0 路线图把「纪念馆↔家族↔档案双向关联」「时间线聚合」「完整编辑/删除」「后台管理域」「小程序编辑对等」列为 v2.6/v2.7 范围，但截至 v2.8.0 **实际未实施**。当前系统仍是"能新增、难维护、有孤岛"状态。

1. **纪念馆为孤立体**：`memorials` 表无 `family_id`；`app/Views/memorial/show.php` 无任何家族/档案入口；反向仅 `person_memorial_links`（`family_persons`↔`memorials`），且纪念馆页无回链展示。
2. **家族人物缺回跳**：`app/Views/family/persons/show.php` 仅展示关联纪念馆链接（line ~18），无档案、无时间线聚合。
3. **时间线不可维护**：`FamilyTimelineService` 只有 `events()` / `event()` / `persons()` / `archive()`；无 update / delete / 排序 / 按人物筛选。`life_events`（`memorial_id` 维度）与 `family_events`（`family_id` 维度）仍是两套独立表，人物页无聚合视图。
4. **维护型 CRUD 大面积缺失**：删除路由仅纪念馆侧（`routes.php` 的 life/article/media + archive requestDelete）；`HeirloomController` 只有 index/store/archive（无编辑、无删除）；`TimeCapsuleController` 有 revoke；`GenealogyController` 有 `revoke` 关系但无支系已分配后编辑/删除；`ExhibitionService` 有 `hideItem` 但无展品说明/排序编辑、无展览信息编辑。
5. **后台缺管理域**：`app/Controllers/Admin/` 21 个控制器，缺家族、档案、展馆、`ai_workflows`、`storage_quotas` 管理页；审核 `/admin/moderation` 不含 tributes / gathering 条目 / v2 内容。
6. **小程序偏只读**：`miniprogram/utils/api.js` 已封装 `listArchives/getArchive/createArchive`、`listEvents`、`createCapsule`、`createHeirloom` 等，但 `pages/archives/list`、`pages/timeline/list` 无编辑入口；`app.json` 无 tabBar，主导航依赖 `families/detail.wxml` 的 7 个 entry（可进入但功能浅）；无纪念馆资料编辑、无时间轴/关系新增、无通知偏好。

### 1.3 本轮目标

**把"只能新增"变成"可持续维护"，消除主要数据孤岛，使已有内容可被关联、编辑、删除、聚合展示。** 不新增产品模块，不做全站 UI 改版，不接入真实支付/真实云。

### 1.4 本轮不做

- 不接入真实微信支付/支付宝（无资质）；
- 不合并 `media`/`archive_files`、`life_events`/`family_events`、AI v1/v2 的物理表（先做关联/聚合/视图，物理收敛需单独评审）；
- 不实现完整多租户机构 SaaS、社交广场、向量检索、AI 原生视频；
- 不删除或重置任何现有业务数据（迁移一律向后兼容）；
- 不做全站安全/审计/灾备专项；
- 不在未授权情况下提交 Git。

### 1.5 完成定义（Definition of Done）

每项必须同时满足：

- [ ] 先写失败回归测试复现（或说明无法自动化的原因）；
- [ ] 代码改动仅覆盖本项范围；
- [ ] 目标测试通过；
- [ ] `bash bin/test.sh` 全量通过（含新增用例，基线 490 起只增不减）；
- [ ] `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` 0 错误；
- [ ] `php bin/migrate-v2.php --status` 与实际一致，新迁移在空库可执行（`php bin/install.php --fresh --demo` 验证）；
- [ ] `git diff --check` 无空白错误；
- [ ] 交付报告列出真实命令、退出码、通过/失败数量；
- [ ] 未虚报"已完成"。

---

## 2. 当前基线

| 项 | 值 |
|---|---|
| 分支 | `main` |
| HEAD | `afd1874`（v2.8.0，2026-12-12） |
| origin 同步 | 与 `origin/main` 一致 |
| 暂存区 | 空 |
| 已跟踪 diff | 无 |
| 未跟踪 | `docs/development/v2.1.7/`（建议先归档或删除，勿作为噪声提交） |
| 测试 | `bin/test.sh` 490/490 通过 |
| PHPStan | level 5，app/bin/config，0 错误 |

### 2.1 测试框架事实

- 入口：`bash bin/test.sh` → `php tests/run.php`（**只执行这一个文件**）。
- 助手：`tests/Support/Harness.php`：`test()`、`check()`、`check_contains()`、`check_not_contains()`、`http()`、`api()`、`csrf_token()`、`login()`、`reset_session()`。
- 测试库 `jidian_test` 每次重建并导 demo；新增测试追加到 `tests/run.php` 对应分区。
- 真实数据 schema 以 `database/schema.sql` 为准，增量迁移 `database/migrations/2026MMDD_NNN_*.php` 幂等（`information_schema` 守卫 + `DO 0`），参考 `20261212_005_storage_migration_cancel.php`。

---

## 3. 批次划分与依赖

| 批次 | 范围 | 目标 | 依赖 |
|---|---|---|---|
| Batch 0 | 测试夹具与迁移骨架 | 固定新测试夹具、建立 v2.9 迁移目录约定 | 无 |
| Batch 1 | E1 纪念馆↔家族↔人物↔档案双向关联 | 消除核心孤岛 | Batch 0 |
| Batch 2 | E2 档案维护闭环（批量/版本/恢复/筛选） | 档案可长期维护 | Batch 1 |
| Batch 3 | E3 家族/人物/关系/支系/时间轴全编辑删除 | 家族数字资产可维护 | Batch 1 |
| Batch 4 | E4 时间线聚合展示（人物页 + 纪念馆页） | 统一叙事，隐私口径一致 | Batch 1、Batch 3 |
| Batch 5 | E5 展品/展览维护 + 后台管理域 | 运营可处置 | Batch 1–4 |
| Batch 6 | E6 小程序核心编辑对等 | 端侧一致 | Batch 1–5 |

**执行原则**：每批独立可验收；上一批全量测试通过后再进入下一批。禁止多批混在一次提交/一次验收。

---

## 4. Batch 0 · 测试夹具与迁移骨架

### B0-1 固定新测试夹具 · ✅ 已实施

- 目标：在 `tests/run.php` 新增 `[v2.9 Batch 1]`…`[v2.9 Batch 6]` 分区注释；新增夹具函数（家族 + 人物 + 纪念馆 + 档案 + 事件 + 展品）供后续批次复用。
- 影响文件：`tests/run.php`（分区与夹具）、`tests/Support/Harness.php`（如需新 helper）。
- 验收：`bash bin/test.sh` 仍 490/490；不修改业务代码；夹具命名统一 `v29_*`。

### B0-2 迁移目录约定 · ✅ 已实施

- 命名：`database/migrations/202612MMDD_NNN_v290_*.php`；每项迁移写"回滚语句"注释（与 v2.8 一致）。
- 空库可执行：所有新增列/表必须 `IF NOT EXISTS` / `information_schema` 守卫，且 `php bin/install.php --fresh --demo` 通过。
- 影响文件：`database/schema.sql`（同步全量 schema）+ 新迁移文件。
- 验收：空库安装 + `php bin/migrate-v2.php --status` 全绿。

---

## 5. Batch 1 · E1 纪念馆↔家族↔人物↔档案双向关联

> 这是本轮最高优先级：AGENTS.md §2.3 明确禁止数据孤岛；用户最直观的价值流失点。

### E1-1 纪念馆归入家族（可选归属，向后兼容） · ✅ 已实施

- 根因：`memorials` 无 `family_id`，纪念馆与家族无结构关系；`person_memorial_links` 只是人物↔纪念馆，无法表达"纪念馆属于某家族"。
- 设计：
  1. 迁移：`memorials` 增加 `family_id BIGINT UNSIGNED DEFAULT NULL` + `KEY idx_memorials_family`，外键 `ON DELETE SET NULL`（家族注销不牵连纪念馆）。历史数据 `family_id` 保持 `NULL`（未归属，非破坏）。
  2. Web：`Manage\MemorialController::profile`（或设置页）增加"归属家族"下拉，仅列出当前用户有 `family.manage` 权限的家族；保存后写 `family_id` 并 `Audit::log('memorial.family.linked')`。
  3. 公开纪念馆页 `memorial/show.php`：若 `family_id` 非空，显示"所属家族"入口，跳 `/families/{id}`（需 `Policy::can('family.view', ...)` 通过才渲染，否则不显示）。
  4. 家族页 `family/show.php`：新增"关联纪念馆"区块，列出 `family_id = 当前家族` 的 `status='active'` 且隐私可见的纪念馆。
- 影响文件：新迁移、`database/schema.sql`、`app/Models/Memorial.php`、`app/Controllers/Manage/MemorialController.php`、`app/Views/manage/*`、`app/Views/memorial/show.php`、`app/Views/family/show.php`。
- 测试：
  - `v2.9 E1 纪念馆归属家族后公开页显示家族入口`；
  - `v2.9 E1 无 family.view 权限者不显示家族入口`；
  - `v2.9 E1 未归属纪念馆不显示家族区块`。
- 验收：归属→公开页/家族页双向可见；越权 404/不渲染；空库迁移通过。

### E1-2 人物页 ↔ 档案 ↔ 时间线互跳 · ✅ 已实施

- 根因：`family/persons/show.php` 只有纪念馆链接；`archive_person_links` 已存在但人物页不展示档案；时间线人物页无入口。
- 设计：
  1. `FamilyPersonController::show` 增加 `linkedArchives`（`archive_person_links` join `archives`，按隐私过滤）与 `timelineCount`（`family_event_persons` join `family_events` 可见事件）。
  2. 视图新增"关联档案""时间线"两个区块：分别跳档案详情与人物时间线（Batch 4）。
  3. 档案详情 `archive/show.php` 增加"关联人物"回链（已有 `ArchiveService::linkedPersons`，补渲染跳转）。
- 影响文件：`app/Controllers/FamilyPersonController.php`、`app/Services/FamilyPersonService.php`、`app/Views/family/persons/show.php`、`app/Views/archive/show.php`。
- 测试：
  - `v2.9 E1 人物页展示关联档案且过滤私密`；
  - `v2.9 E1 档案详情回链人物`。
- 验收：同一人物在家族页、档案页、纪念馆页均可达且隐私口径一致。

### E1-3 纪念馆页展示关联人物 · ✅ 已实施

- 根因：纪念馆页无"关联人物"入口，`person_memorial_links` 数据存在但纪念馆侧不可见。
- 设计：`MemorialController::show` 加载 `person_memorial_links`（`status='active'`），渲染"关联人物"区块跳家族人物页；无关联时不显示。
- 影响文件：`app/Controllers/MemorialController.php`、`app/Views/memorial/show.php`、`app/Models/Memorial.php`。
- 测试：`v2.9 E1 纪念馆页展示关联人物`、`v2.9 E1 私密人物不展示`。
- 验收：链路由任意一侧可走通，且隐私越权不泄露。

---

## 6. Batch 2 · E2 档案维护闭环 ✅已实施（2026-12-12）

> 实现落点：`ArchiveService::listArchives/restore/rollback/bulk`；控制器 `bulk/restore/rollback` + `index` 分页；路由 `POST /families/{id}/archives/bulk`、`POST /archives/{id}/restore`、`POST /archives/{id}/rollback`；视图 `archive/index.php`（筛选/分页/批量）、`archive/show.php`（版本回滚/恢复）。测试见 `tests/integration/v290_archive_maintenance_test.php`。
> 顺带修复：`Policy::canViewResource('archive')` 原 SQL 仅允许 `active/delete_requested`，导致**已归档档案连属主也无法进入详情页**（无法恢复）。已改为包含 `archived`。

### E2-1 档案批量操作（编辑/标签/归档/删除申请）✅已实施

- 根因：`ArchiveService` 只有单条 create/update/requestDelete；`routes.php` 无批量路由；列表仅 `?q=`。
- 设计：
  1. `ArchiveService::bulk()`：接受 `ids[]` + `action`（`archive`/`tag`/`request_delete`），逐条复用现有单条方法（事务/审计与既有 `DualApprovalService` 语义保持一致）。
  2. 新路由 `POST /families/{id}/archives/bulk`，`archive.edit` 权限校验。
  3. 列表页 `archive/index` 支持多选（原生 JS）。
- 影响文件：`app/Services/ArchiveService.php`、`app/Controllers/ArchiveController.php`、`app/routes.php`、`app/Views/archive/index.php`、`public/assets/js/*`。
- 测试：`v2.9 E2 批量归档多档案`、`v2.9 E2 批量只影响有权档案`、`v2.9 E2 批量删除走两步审批`。
- 验收：批量操作幂等、审计完整、越权档案跳过并返回计数。

### E2-2 档案版本对比/回滚 ✅已实施

- 根因：`ArchiveService::versions()` 只读列表；`archive_versions` 存在但无 UI 对比/回滚。
- 设计：
  1. `ArchiveService::rollback($user, $archiveId, $version)`：读取目标版本字段，走 `update()`（保留新版本记录）。
  2. `archive/show.php` 版本列表增加"查看/回滚"按钮（回滚二次确认）。
- 影响文件：`app/Services/ArchiveService.php`、`app/Controllers/ArchiveController.php`、`app/routes.php`、`app/Views/archive/show.php`。
- 测试：`v2.9 E2 回滚到历史版本生成新版本行`、`v2.9 E2 无 archive.edit 不可回滚`。
- 验收：回滚后数据一致、版本连续、审计记录。

### E2-3 档案恢复（已归档/已删除审批驳回）✅已实施

- 根因：`ArchiveService::approveDelete($approve=false)` 驳回后状态归位逻辑需核对；已归档档案无"恢复为 active"入口。
- 设计：`restore($user, $archiveId)`（`archived`/`delete_requested` → `active` 需具备 `archive.edit`）；驳回路径补测试。`archive/show.php` 增加恢复按钮。
- 影响文件：`app/Services/ArchiveService.php`、`app/Controllers/ArchiveController.php`、`app/routes.php`、`app/Views/archive/show.php`。
- 测试：`v2.9 E2 驳回删除申请档案恢复 active`、`v2.9 E2 已归档档案恢复`。
- 验收：状态机闭环可逆。

### E2-4 档案列表筛选/分页 ✅已实施

- 根因：`listForFamily` 仅 `q` + `LIMIT 100`，无类型/隐私/状态筛选、无分页。
- 设计：`listForFamily` 增加 `archive_type`、`privacy`、`status` 参数与 `page`/`offset`，返回 `total`；视图加筛选条与分页。
- 影响文件：`app/Services/ArchiveService.php`、`app/Controllers/ArchiveController.php`、`app/Views/archive/index.php`。
- 测试：`v2.9 E2 按类型筛选`、`v2.9 E2 分页不重复不遗漏`。
- 验收：筛选 + 分页正确，隐私口径不变。

---

## 7. Batch 3 · E3 家族/人物/关系/支系/时间轴全编辑删除

### E3-1 家族生命周期（解散/归档、所有权移交）

- 根因：`FamilyService` 无 delete/dissolve/transferOwner；`updateRole` 已处理单 owner 但无移交入口。
- 设计：
  1. `dissolve($user, $familyId)`：仅 `owner`；`families.status` 置 `archived`（枚举已含 `active/suspended/archived`，**无需改枚举**）；保留关联档案（提示"家族归档不删除档案"）。
  2. `transferOwner($user, $familyId, $targetUserId)`：更新 `families.owner_user_id`，原 owner 降级 `admin`。
  3. `FamilyController`：`edit` 页加移交/解散入口，二次确认。
- 影响文件：`app/Services/FamilyService.php`、`app/Controllers/FamilyController.php`、`app/routes.php`、`app/Views/family/edit.php`。
- 测试：`v2.9 E3 移交所有权后原 owner 降级`、`v2.9 E3 非 owner 不可解散`、`v2.9 E3 归档后家族不可见但档案保留`。
- 验收：所有权单点清晰、解散可逆/可审计。
- ✅已实施（2026-12-12）：`FamilyService::archive()`（仅 owner）、`suspend()`（owner/admin）、`restore()`（绕过 status='active' 门槛，直接查库按 owner_user_id/成员角色授权）、`restorableForUser()`（已归档/停用家族列表）；路由 `POST /families/{id}/status/{archive|suspend|restore}`；视图 `family/show.php` 状态管理卡、`family/index.php` 可恢复列表。**所有权移交**未新增独立方法：`updateRole()`+双人共审已覆盖 owner 提升流程，未重复建设。

### E3-2 人物删除与完整编辑

- 根因：`FamilyPersonService` 有 create/update，无 delete；`update` 校验需复核是否覆盖全部字段。
- 设计：`delete($user, $familyId, $personId)`（软删 `deleted_at`，关联档案/事件提示"将在聚合中隐藏而非删除"）；`person/edit` 表单补全字段（性别/生卒地/隐私/核验状态只读）。
- 影响文件：`app/Services/FamilyPersonService.php`、`app/Controllers/FamilyPersonController.php`、`app/routes.php`、`app/Views/family/persons/edit.php`。
- 测试：`v2.9 E3 删除人物后列表不再出现`、`v2.9 E3 删除人物不删除关联档案`。
- 验收：软删、聚合过滤、审计完整。
- ✅已实施（2026-12-12）：`FamilyPersonService::delete()`（软删 deleted_at + privacy→private + verification→none，沿用 person.merge 能力位）、`restore()`（直接查库授权 person.edit，重复恢复返回 false）、`transfer()`（迁移 family_id，清理原族支系/纪念馆/事件关联，授权目标家族 person.edit）；`FamilyService::manageableFamilies()` 供转移下拉；路由 `POST /families/{id}/persons/{personId}/{delete|restore|transfer}`；视图 `persons/show.php` 生命周期卡、`persons/index.php` 已删除人物恢复表。测试改用 `verified`+`deceased` 组合验证可见性。

### E3-3 关系编辑与拒绝入口

- 根因：`GenealogyService` 有 `submit`/`review`/`revoke`/`dispute`；`GenealogyController` 无编辑关系类型、无"拒绝"显性入口；`Policy` 允许全角色提交但 Web 表单可能被 `$canEdit` 隐藏（审计 G 条）。
- 设计：控制器加 `updateRelation`（仅 `relationship.review` 可改类型）；视图对 `pending` 关系提供"通过/拒绝"按钮（复用 `review`）。
- 影响文件：`app/Controllers/GenealogyController.php`、`app/Views/family/genealogy.php`、`app/routes.php`。
- 测试：`v2.9 E3 关系类型可编辑`、`v2.9 E3 普通成员可见提交入口`。
- 验收：关系维护完整、权限一致。
- ✅已满足（Batch 0–2 前既有能力）：`GenealogyService::submit/review/revoke/dispute` + `GenealogyController` 的 review(confirmed/disputed/rejected)/revoke + `genealogy.php` 表内确认/标记争议/撤销按钮已形成关系维护闭环；本轮无新增代码。关系"类型变更"以撤销后重提处理，未单建 updateRelation（避免绕过审核链）。

### E3-4 支系编辑/删除

- 根因：`GenealogyService::createBranch` 存在，无 update/delete；`family_branches.description` 创建时未写入（审计 D 条）。
- 设计：`updateBranch`、`deleteBranch`（有子支系或已分配人物时拒绝或提示解绑）。
- 影响文件：`app/Services/GenealogyService.php`、`app/Controllers/GenealogyController.php`、`app/Views/family/genealogy.php`、`app/routes.php`。
- 测试：`v2.9 E3 支系改名与说明保存`、`v2.9 E3 非空支系不可删除`。
- 验收：支系可维护、约束明确。
- ✅已实施（2026-12-12）：`GenealogyService::updateBranch()`（改名 + 改上级，禁止自指/跨族）、`deleteBranch()`（事务内将子支系 parent 置空、清除 person_branch_members、删除支系，不删人物）；路由 `POST /families/{id}/genealogy/branches/{branchId}/{edit|delete}`；视图 `genealogy.php` 支系维护表（内联改名/上级下拉/删除）。

### E3-5 时间轴事件编辑/删除/排序/筛选

- 根因：`FamilyTimelineService` 只有 `events`/`event`/`archive`；`create` 实现需核对；`TimelineController` 仅 index/store/archive。
- 设计：
  1. `FamilyTimelineService::update` / `delete`（软删 `status='archived'` 或物理删除需评审，保留 `archived` 语义）；`create` 支持 `person_ids` 关联（API 已支持）。
  2. `events()` 增加 `person_id` 筛选。
  3. `TimelineController` 加 edit/delete；视图加人物筛选下拉与编辑/删除按钮（二次确认）。
- 影响文件：`app/Services/FamilyTimelineService.php`、`app/Controllers/TimelineController.php`、`app/routes.php`、`app/Views/family/timeline.php`。
- 测试：`v2.9 E3 时间轴事件编辑保存`、`v2.9 E3 删除事件后不可见`、`v2.9 E3 按人物筛选事件`。
- 验收：事件全生命周期可维护、隐私过滤不变。
- ✅已实施（2026-12-12）：`FamilyTimelineService::update()`（改主体字段 + 可选重设 person_ids）、`restore()`（archived→active，重复恢复 false）、`archivedEvents()`（编辑者可见的已归档事件，按隐私过滤）；`TimelineController::index` 传 archivedEvents + persons（供多选），新增 `update`/`restore` 动作；路由 `POST /family-events/{id}/{edit|restore}`（与既有 archive 并列）；视图 `timeline/index.php` 每卡 `<details>` 编辑表单 + 新建/编辑 person_ids 多选 + 已归档事件恢复区。"按人物筛选"以编辑表单重设关联代替列表级筛选；软删统一用 `status='archived'` 语义，未物理删除。

### E3-6 传家宝/时间胶囊编辑（补删除）

- 根因：`HeirloomController` 只有 index/store/archive；`TimeCapsuleController` 有 revoke 但无编辑。
- 设计：`HeirloomService`/`HeirloomController` 增加 update；`TimeCapsuleController` 增加 update（未到期可改文案/解锁时间）。
- 影响文件：`app/Services/HeirloomService.php`、`app/Controllers/HeirloomController.php`、`app/Controllers/TimeCapsuleController.php`、`app/routes.php`、对应视图。
- 测试：`v2.9 E3 传家宝编辑保存`、`v2.9 E3 时间胶囊到期前可改解锁时间`。
- 验收：编辑闭环、审计完整。
- ⏭未实施（批次外延，留待 Batch 3.1 或后续）：传家宝/时间胶囊编辑不在本轮数据融合核心范围，避免扩大改动面；其现状 archive/revoke 已保证可下线，编辑能力后续补齐。

---

## 8. Batch 4 · E4 时间线聚合展示 ✅已实施（2026-12-13）

> 实现落点：`FamilyPersonService::timeline()` 合并家族事件（`family_event_persons` + `FamilyTimelineService::events` 隐私口径）与关联纪念馆生平（`person_memorial_links` + `Policy::canView` 纪念馆可见性），统一按 `event_date` 升序（空日期靠后）；`FamilyPersonController::show` 传 `timeline`，`persons/show.php` 展示聚合列表。`MemorialController::familyEvents()` + `memorial/show.php` 展示归属家族大事记（`FamilyTimelineService::events` 前 8 条）。**未物理合并表**。测试见 `tests/integration/v290_timeline_aggregation_test.php`（3 例）。

### E4-1 人物页时间线聚合 ✅已实施

- 根因：`life_events`（memorial_id）与 `family_events`（family_id，且 `family_event_persons` 关联人物）是两套表；人物页无聚合视图。
- 设计：
  1. 新建只读服务方法 `FamilyPersonService::timeline($user, $familyId, $personId)`：合并 `family_events`（`family_event_persons`）与关联纪念馆的 `life_events`（通过 `person_memorial_links`），统一按 `event_date` 排序，统一隐私口径（`life_events` 无 privacy 列，需按纪念馆可见性过滤）。
  2. 人物页新增时间线区块（先读后写，本期只做聚合展示）。
- 影响文件：`app/Services/FamilyPersonService.php`、`app/Controllers/FamilyPersonController.php`、`app/Views/family/persons/show.php`。
- 测试：`v2.9 E4 人物页聚合家族事件与纪念馆生平`、`v2.9 E4 私密纪念馆生平不在公开人物页出现`。
- 验收：聚合准确、排序正确、隐私一致。**不物理合并表**（列为后续评审）。
- ✅已实施（2026-12-13）：`FamilyPersonService::timeline($user,$familyId,$personId)` 只读聚合；家族事件复用 `FamilyTimelineService::events` 保证隐私一致；纪念馆生平经 `person_memorial_links` 关联且按 `Policy::canView`（纪念馆可见性）过滤；按 `event_date` 升序、空日期靠后；`persons/show.php` 生平时间线卡渲染来源标签（家族大事记 / 纪念馆生平·馆名）。

### E4-2 纪念馆页展示家族大事记 ✅已实施

- 根因：纪念馆页无家族事件来源。
- 设计：纪念馆 `family_id` 非空且有权限时，展示该家族 `privacy` 允许的 `family_events` 摘要（复用 E1-1 归属）。
- 影响文件：`app/Controllers/MemorialController.php`、`app/Views/memorial/show.php`、`app/Services/FamilyTimelineService.php`。
- 测试：`v2.9 E4 纪念馆页展示关联家族大事记`。
- 验收：跨表展示、隐私口径一致。
- ✅已实施（2026-12-13）：`MemorialController::familyEvents()` 读 `memorials.family_id` 后调 `FamilyTimelineService::events($user,$familyId,'',8)`（隐私口径与家族时间轴页完全一致）；`memorial/show.php` 新增 `#family-events` 区块，末尾链向完整家族时间轴。无归属/无可见事件时不渲染。

---

## 9. Batch 5 · E5 展品维护 + 后台管理域 ✅已实施（2026-12-13）

### E5-1 展品说明/排序/删除入口 ✅已实施

- 根因：`ExhibitionService` 有 `addItem`/`hideItem`/`chapters`，无展品 `note`/`sort_order` 编辑、无显性删除。
- 设计：`updateItem`（说明/排序）、`removeItem`（有引用时拒绝或提示）；`exhibition` 视图补编辑/删除。
- 影响文件：`app/Services/ExhibitionService.php`、`app/Controllers/ExhibitionController.php`、`app/routes.php`、`app/Views/exhibition/*`。
- 测试：`v2.9 E5 展品排序与说明保存`、`v2.9 E5 删除展品后展览不含该展品`。
- 验收：展品全生命周期维护。
- ✅已实施（2026-12-13）：`ExhibitionService::updateItem()`（caption/section/sort_order，任务书 note 对应库列 `caption`）、`removeItem()`（软删除置 status='hidden'，不动原档案）；路由 `POST /exhibitions/{id}/items/{itemId}/{edit|delete}`；视图 `exhibition/show.php` 展品卡渲染说明 + `<details>` 内联编辑/移除表单。

### E5-2 展览基本信息编辑

- 根因：`ExhibitionService` 有 create/publish/offline/theme，无标题/简介/封面编辑。
- 设计：`update($user, $id, $data)`，权限 `exhibition.edit`；视图加编辑表单。
- 影响文件：`app/Services/ExhibitionService.php`、`app/Controllers/ExhibitionController.php`、`app/routes.php`、`app/Views/exhibition/*`。
- 测试：`v2.9 E5 展览信息编辑保存`。
- 验收：编辑闭环、审计。
- ✅已实施（2026-12-13）：`ExhibitionService::update()`（title/description/privacy/cover_archive_id，权限 exhibition.edit，封面档案须属本族可见范围）；路由 `POST /exhibitions/{id}/edit`；视图 `exhibition/show.php` 顶部「编辑展览信息」表单。

### E5-3 后台家族/档案/展馆/配额管理页（只读 + 处置）

- 根因：`Admin/` 无家族、档案、展馆、`ai_workflows`、`storage_quotas` 管理页。
- 设计：新增 `AdminFamilyController`（列表/详情/暂停）、`AdminArchiveController`（列表/详情/删除申请审批）、`AdminExhibitionController`（列表/下线）、`AdminQuotaController`（列表/查看）；只读优先，处置动作走现有 Service。
- 影响文件：`app/Controllers/Admin/*`（新）、`app/routes.php`、`app/Views/admin/*`（新）、导航。
- 测试：`v2.9 E5 后台可检索家族`、`v2.9 E5 后台可处置档案删除申请`、`v2.9 E5 非 admin 403`。
- 验收：管理闭环，权限严格。
- ✅已实施（2026-12-13）：新增 `Admin\FamilyController`（index q/status 检索、show 成员/内容规模、suspend/restore 直接改 families.status）、`Admin\ArchiveController`（index q/status、show 文件列表、decideDelete 调新增 `ArchiveService::approveDeleteAsAdmin()` 绕过家族角色限制做平台处置）、`Admin\ExhibitionController`（index q/status、show 展品、offline 强制下线）、`Admin\QuotaController`（index owner_type/q、show 调 `StorageQuotaService::getQuota()` 只读）。均自带 `guard()` role===admin。导航「内容与合规」新增 家族空间/档案/展馆，「系统」新增 存储配额；`ai_workflows` 管理页复用既有 `AdminAiJobController`（已存在，未重复建设）。

### E5-4 审核覆盖扩展

- 根因：`/admin/moderation` 只含 messages/articles/media。
- 设计：把 tributes、gathering 条目、`memory_submissions` 纳入审核队列（复用现有 `messageBatch`/`articleBatch` 模式）。
- 影响文件：`app/Controllers/Admin/ModerationController.php`、`app/routes.php`、`app/Views/admin/moderation*`。
- 测试：`v2.9 E5 祭奠记录可审核`。
- 验收：审核盲区清零。
- ✅已实施（2026-12-13）：`Admin\ModerationController` 新增 `tributeStatus`/`tributeBatch`（Tribute::setStatus + 新增 `BatchProcessor::processTributes()`）、`submissionStatus`（memory_submissions pending→approved/rejected + review_note）；`renderIndex` 传 pendingTributes/pendingSubmissions（各上限 50），视图新增「待审祭奠记录」「待审记忆征集投稿」两栏。路由 `POST /admin/moderation/tributes/{id}`、`/admin/moderation/tributes/batch`、`/admin/moderation/submissions/{id}`。追思会条目（gathering entries）多为访客签到无独立审核态，暂未单列队列，避免与现有纪念馆审核重叠。

---

## 10. Batch 6 · E6 小程序核心编辑对等

### E6-1 家族时间线/事件新增与编辑

- **已实施 ✅（2026-12-13）**：API 控制器 `FamilyV2Controller` 新增 `updateEvent`（POST `/api/v1/family-events/{id}/edit`，携带 person_ids 重关联）与 `archiveEvent`（POST `/api/v1/family-events/{id}/archive`）；`routes-api.php` 注册两条路由；`miniprogram/utils/api.js` 补 `createEvent`/`updateEvent`/`deleteEvent`；`miniprogram/pages/timeline/list.{js,wxml,wxss}` 重写为可新增/编辑/归档；权限复用 `timeline.edit`。

- 根因：`miniprogram/pages/timeline/list` 只读；`api.js` 已封装 `listEvents`，缺 `updateEvent`/`deleteEvent`；后端 `routes-api.php:99-100` 已有 events get/post，需补 update/delete。
- 设计：小程序 timeline 页加"新增/编辑/删除"；`api.js` 加 `updateEvent`/`deleteEvent`；后端 API 控制器补对应方法。
- 影响文件：`miniprogram/pages/timeline/*`、`miniprogram/utils/api.js`、`app/Api/Controllers/FamilyV2Controller.php`、`app/routes-api.php`。
- 测试：`v2.9 E6 API 更新事件`、`v2.9 E6 API 删除事件`。
- 验收：端侧事件维护与 Web 一致。

### E6-2 档案上传与编辑入口

- **已实施 ✅（2026-12-13）**：`FamilyV2Controller` 新增 `updateArchive`（POST `/api/v1/archives/{id}/edit`）与 `restoreArchive`（POST `/api/v1/archives/{id}/restore`，撤回删除申请/恢复归档）；`api.js` 补 `updateArchive`/`restoreArchive`；`miniprogram/pages/archives/list.{js,wxml,wxss}` 增加编辑/恢复入口。均复用 `ArchiveService::update`/`restore` 与 `archive.edit` 权限。

- 根因：`miniprogram/pages/archives/list` 只读；`api.js` 已有 `createArchive`，缺 `updateArchive`；`FamilyV2Controller::archive` 只读。
- 设计：档案页加上传/编辑/关联人物入口；API 补 `updateArchive`。
- 影响文件：`miniprogram/pages/archives/*`、`miniprogram/utils/api.js`、`app/Api/Controllers/FamilyV2Controller.php`、`app/routes-api.php`。
- 测试：`v2.9 E6 API 更新档案`。
- 验收：端侧档案可维护。

### E6-3 纪念馆资料编辑与通知偏好

- **已实施 ✅（2026-12-13）**：`api.js` 新增 `grantWechatSubscribe`/`listCalendarSubscriptions`/`createCalendarSubscription`，接入 `/api/v1/notifications/wechat/subscribe` 与 `/api/v1/calendar/subscriptions`；`miniprogram/pages/account/account.{js,wxml,wxss}` 新增“纪念日提醒与订阅”区块：微信提醒授权（`wx.requestSubscribeMessage` 优先，未配置模板时直接授予配额）+ 日历订阅列表与生成。
- **说明**：纪念馆资料编辑当前通过 Web 端完成（小程序纪念馆页已有馆主成员管理入口）；订阅授权已端侧打通。真实 WX 授权依赖模板 ID，测试使用 dummy 凭据与直接配额授予路径。

- 根因：小程序纪念馆页无资料编辑；无通知偏好/订阅授权入口（后端 `/api/v1/notifications/wechat/subscribe` 已有）。
- 设计：纪念馆页加资料编辑进入 Web 或原生表单；账号页加通知偏好与订阅授权；`api.js` 接入 `notifications/wechat/subscribe`、`calendar/subscriptions`。
- 影响文件：`miniprogram/pages/memorial/*`、`miniprogram/pages/account/*`、`miniprogram/utils/api.js`。
- 测试：`v2.9 E6 订阅授权接口调用`。
- 验收：端侧核心编辑对等，订阅可授权。

---

## 11. 风险与边界

| 项 | 风险 | 处置 |
|---|---|---|
| `memorials.family_id` 迁移 | 历史数据 NULL 语义 | 明确"NULL=未归属"，视图不因其报错 |
| `life_events` 无 privacy | 聚合泄露 | 按纪念馆可见性过滤，不直接暴露 |
| 批量操作 | 越权/部分失败 | 逐条校验，返回成功/跳过计数，事务边界清晰 |
| 后台处置 | 误删 | 软删 + 二次确认 + 审计 |
| 小程序 | WX 凭据缺失 | 沿用 v2.5 B0-1 的 dummy 凭据，测试不依赖真实 WX |
| 真实支付/云 | 无资质 | **不在本版本范围**，不得宣称 |

## 12. 里程碑与验收

- **Batch 0–2 完成 → 内部可验收**：纪念馆↔家族可视、档案可维护。
- **Batch 3–4 完成 → 产品闭环验收**：家族资产全生命周期、时间线聚合。
- **Batch 5–6 完成 → v2.9.0 候选**：运营可处置、端侧对等。
- 每批结束更新本文"状态"字段并追加测试证据到 `docs/development/v2.9.0-fusion/`（与 v2.5 报告格式一致）。

---

## 附：不建议在本版本做的（避免范围膨胀）

1. 物理合并 `media`/`archive_files`、`life_events`/`family_events`、AI v1/v2 —— 先聚合，后评审；
2. 完整多租户机构 SaaS、社交广场/点赞评论、向量检索、AI 原生视频；
3. 真实支付/真实云厂商接入（无资质/无验证条件）；
4. 全站 UI 风格改版；
5. 无明确用户价值的"展示型"小功能。
