# v2.9.0 Batch 2 · E2 档案维护闭环 —— 实施与测试证据

日期：2026-12-12
基线：`main` @ `afd1874`（v2.8.0）+ Batch 0/1（495 passed）

## 1. 执行摘要

在 Batch 0/1 数据融合基础上，完成数字档案的**全生命周期维护闭环**：
批量操作、历史版本回滚、归档/待删除恢复、列表筛选与分页。
期间发现并修复一个存量产品缺陷（已归档档案无法进入详情，无法恢复）。

## 2. 交付能力

| 编号 | 能力 | 落点 |
| --- | --- | --- |
| E2-1 | 批量归档/恢复/打标签/申请删除，逐条校验 + 成功/跳过计数 | `ArchiveService::bulk()`、`POST /families/{id}/archives/bulk`、`archive/index.php` 多选表单 |
| E2-2 | 历史版本回滚，生成新版本记录、版本链连续 | `ArchiveService::rollback()`、`POST /archives/{id}/rollback`、`archive/show.php` 版本表「回滚至此」 |
| E2-3 | 已归档/待删除档案恢复为在用 | `ArchiveService::restore()`、`POST /archives/{id}/restore`、`archive/show.php` 恢复按钮 |
| E2-4 | 类型/隐私/状态筛选 + 分页（含 total） | `ArchiveService::listArchives()`、`archive/index.php` 筛选条与分页 |
| 缺陷修复 | 已归档档案对有权成员不可见 | `Policy::canViewResource('archive')` 状态白名单加入 `archived` |

### 关键设计
- `listForFamily()` 保留旧签名，内部改为调用 `listArchives()`（兼容 API 旧调用）。
- 隐私/状态筛选严格：请求超出调用者可见范围时返回空集，而非静默忽略（避免误解，且不越权）。
- 批量操作复用单项方法（事务、审计、`DualApprovalService` 语义保持一致），单条失败只跳过并记原因，不中断整批。
- 回滚走 `update()`，先快照当前状态再写入目标字段，可追溯；不改状态字段（状态走 restore/delete 流程）。
- 恢复待删除档案等同于撤回删除申请；幂等（已 active 再恢复返回 false）。

## 3. 修改清单

- `app/Services/ArchiveService.php`：新增 `listArchives()`、`restore()`、`rollback()`、`bulk()`；`listForFamily()` 改为兼容包装。
- `app/Controllers/ArchiveController.php`：`index()` 支持筛选/分页，新增 `bulk()`、`restore()`、`rollback()`。
- `app/routes.php`：新增 3 条路由。
- `app/Views/archive/index.php`：重写为筛选条 + 分页 + 批量多选表单（含原生复选框）。
- `app/Views/archive/show.php`：版本表加「回滚至此」，增加恢复按钮。
- `app/Api/Controllers/FamilyV2Controller.php`：`archives()` 改走 `listArchives()`，API 同步支持筛选/分页。
- `app/Core/Policy.php`：`canViewResource('archive')` 状态白名单加 `archived`（缺陷修复）。
- `tests/integration/v290_archive_maintenance_test.php`：新增 6 个测试。
- `tests/run.php`：注册 Batch 2 测试段。

## 4. 测试证据

- `bash bin/test.sh` → **通过：501，失败：0**（495 基线 + 6 新增）。
  - Batch 2 段落 6 项全绿：回滚/归档恢复/待删除恢复/批量计数并跳过越权/筛选分页/隐私不越权。
- `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` → `[OK] No errors`。
- `git diff --check` → 干净。
- 迁移：Batch 2 无新迁移；沿用 Batch 1 的 `20261212_006`。隔离库 `jidian_scratch2` 重新 `install --fresh --demo` + `migrate-v2.php` 均成功（exit 0），已清理。

## 5. 剩余问题 / 后续

- Batch 2 未引入新表/新迁移，故无新增迁移幂等验证项（沿用 Batch 1 已验证的 006）。
- 版本「对比」当前以版本表列表呈现（标题/说明/时间），未做逐字段 diff 视图；如后续需要可加。
- 批量编辑（改字段值）未纳入 E2-1（仅归档/恢复/标签/删除申请），避免与单项校验产生歧义；如需要再评估。
- Batch 3–6 仍为规划：家族/人物/关系/分支/时间线完整 CRUD、时间线聚合、展馆与后台管理域、小程序编辑对等。
- 真实支付（A9）仍因无商户资质排除，不得声称已上线。
