# v2.9.0 Batch 3 · E3 家族/人物/支系/时间线全生命周期 CRUD — 实施证据

日期：2026-12-12
基线 HEAD：`afd1874`（v2.8.0 tag，未提交改动累积于工作区）

## 1. 执行摘要

在不新增数据库迁移（复用 Batch 1 的 `20261212_006`）的前提下，补齐 v2.9.0 数据融合的"全生命周期维护"闭环：

- **E3-1 家族状态**：归档（owner）/ 停用（owner/admin）/ 恢复（owner/admin，可逆）。
- **E3-2 人物**：软删除 / 恢复 / 跨家族转移。
- **E3-3 关系**：既有 submit/review/revoke/dispute 已闭环，本轮无新增代码。
- **E3-4 支系**：更新（改名 / 改上级）/ 删除（不删人物）。
- **E3-5 时间线事件**：编辑（含人物关联重设）/ 恢复。
- **E3-6 传家宝 / 时间胶囊编辑**：明确不在本轮范围，延后。

## 2. 修改清单

### 服务层
- `app/Services/FamilyService.php`
  - `archive()` / `suspend()` / `restore()` / `changeStatus()`（私有）
  - `manageableFamilies()`（人物转移目标下拉）
  - `restorableForUser()`（已归档/停用家族恢复列表）
- `app/Services/FamilyPersonService.php`
  - `delete()` / `restore()` / `transfer()` + 私有 `updatePersonGuard()`
- `app/Services/GenealogyService.php`
  - `updateBranch()` / `deleteBranch()`
- `app/Services/FamilyTimelineService.php`
  - `update()` / `restore()` / `archivedEvents()`

### 控制器
- `app/Controllers/FamilyController.php`：`index` 传 `restorableFamilies`；新增 `archive` / `suspend` / `restore` 动作
- `app/Controllers/FamilyPersonController.php`：`index` 传 `deletedPersons`；`show` 传 `canDelete` / `transferFamilies`；新增 `delete` / `restore` / `transfer`
- `app/Controllers/GenealogyController.php`：新增 `updateBranch` / `deleteBranch`
- `app/Controllers/TimelineController.php`：`index` 传 `archivedEvents` / `persons` / `errors`；新增 `update` / `restore`；引入 `Db`、`FamilyPersonService`

### 路由 `app/routes.php`
- `POST /families/{id}/status/archive|suspend|restore`
- `POST /families/{id}/persons/{personId}/delete|restore|transfer`
- `POST /families/{id}/genealogy/branches/{branchId}/edit|delete`
- `POST /family-events/{id}/edit|restore`

### 视图
- `app/Views/family/index.php`：已归档/停用家族恢复区
- `app/Views/family/show.php`：家族状态管理卡（停用/归档）
- `app/Views/family/persons/show.php`：生命周期操作卡（转移/删除）
- `app/Views/family/persons/index.php`：已删除人物恢复表
- `app/Views/family/genealogy.php`：支系维护表；新增支系的上级改为下拉
- `app/Views/timeline/index.php`：重写——新建/编辑 person_ids 多选、每卡 `<details>` 编辑、已归档事件恢复区

### 测试
- 新增 `tests/integration/v290_lifecycle_crud_test.php`（6 用例）
- `tests/run.php`：新增 Batch 3 段

### 文档
- `docs/development/v2.9.0-fusion/DATA_FUSION_AND_MAINTENANCE_TASK_BOOK.md`：状态行 + E3 各条实施标注

## 3. 关键设计决定

1. **家族非 active 的授权绕行**：`FamilyService::find()`、`Policy::canViewResource('family')`、`Policy::familyRole()` 均要求 `status='active'`。因此归档/停用后，`restore()` 直接查库并以 `owner_user_id` 或 active 成员中的 owner/admin 授权，不经过这些门槛。
2. **人物软删约定与合并一致**：`deleted_at` + `privacy→private` + `verification_status→none`；恢复直接查库（`getVisible`/`canViewResource` 对已删除人物不可见），授权走 `person.edit`。
3. **能力位复用**：不新增 Policy 能力位。人物删除用 `person.merge`（owner/admin）；人物恢复、转移、支系维护用 `person.edit`（owner/admin/genealogy_editor）；时间线编辑/恢复用 `timeline.edit`。
4. **转移不跨族泄露**：仅迁移 `family_id`；原家族内的支系成员、纪念馆关联、事件关联一并清理，避免悬空引用。
5. **无迁移**：全部复用现有表结构与 `families.status` 既有枚举（active/suspended/archived）。

## 4. 测试证据

- `bash bin/test.sh` → **通过：507，失败：0**（Batch 2 末 501 + 新增 6）。
  - Batch 3 六用例：E3-1 归档+恢复、E3-1 停用+恢复、E3-2 软删+恢复、E3-2 跨家族转移、E3-3 支系更新+删除不删人物、E3-5 事件编辑+恢复。
- `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` → **No errors**（修复一处 closure.unusedUse：`FamilyTimelineService::update` 闭包多传 `$familyId`）。
- `git diff --check` → exit 0（无空白错误）。

## 5. 剩余问题

- E3-6 传家宝/时间胶囊编辑未实施（刻意延后，不在数据融合核心范围）。
- 时间线"按人物筛选事件"以编辑时重设关联实现，列表级按人物筛选未单独做（低优先）。
- 批次累积改动仍未提交 Git（HEAD 仍为 afd1874），等待用户授权。

## 6. 后续建议

- Batch 4 时间线聚合展示（人物页 + 纪念馆页统一叙事）依赖 Batch 3 已完成的事件编辑能力，可开始。
- 真实支付（A9）仍因无商户资质排除在所有版本之外。
