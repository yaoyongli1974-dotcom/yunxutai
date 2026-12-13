# v2.9.0 Batch 5 · 展馆与后台运营管理域 实施证据

- 日期：2026-12-13
- 范围：E5-1 展品维护、E5-2 展览信息编辑、E5-3 后台家族/档案/展馆/配额管理、E5-4 审核覆盖扩展
- Batch 5 无新增数据库迁移（沿用 `20261212_006`；本批未改表结构）。

## 1. 结论

- 新增 7 个测试全部通过；全量 `bash bin/test.sh` → **通过 517 / 失败 0**（Batch 4 基线 510 + 7）。
- `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` → No errors。
- `git diff --check` → 干净（exit 0）。
- 测试脚本内置 `install.php --fresh --demo` + `migrate-v2.php` 连续两次执行（幂等），均 0 失败/0 错误。

## 2. 新增测试（tests/integration/v290_exhibition_admin_test.php）

| 测试 | 断言要点 |
|------|----------|
| v2.9 E5-2 展览信息编辑保存 | `update()` 后 title/description/privacy 落库正确 |
| v2.9 E5 展品排序与说明保存 | `updateItem()` 保存 caption/sort_order/section，`items()` 回读一致 |
| v2.9 E5 删除展品后展览不含该展品 | `removeItem()` 后展品不在 items()；原档案仍 active |
| v2.9 E5 后台可检索家族 | admin 登录 GET /admin/families?q= 检索到目标；POST suspend 返回 302 且 families.status=suspended |
| v2.9 E5 后台可处置档案删除申请 | admin POST delete-decision approve=0 → 档案恢复 active |
| v2.9 E5 非 admin 403 | 普通用户访问 4 个后台入口均 403 |
| v2.9 E5 祭奠记录可审核 | admin POST tribute status=hidden → tributes.status=hidden |

注：后台 POST 用例使用 `http(..., follow:false)` 捕获 302（默认跟随重定向会得到 200）。

## 3. 改动文件

### Services
- `app/Services/ExhibitionService.php`：新增 `update()`（title/description/privacy/cover_archive_id）、`updateItem()`（caption/section/sort_order）、`removeItem()`（置 hidden，不动原数据）。
- `app/Services/ArchiveService.php`：新增 `approveDeleteAsAdmin(int $archiveId, bool $approve, int $adminId)`（平台管理员处置删除申请，绕过家族角色，沿用清理队列逻辑）。
- `app/Services/Moderation/BatchProcessor.php`：新增 `processTributes()`（pending-only + batch 审计）。

### Controllers
- `app/Controllers/ExhibitionController.php`：新增 `update()`、`updateItem()`、`removeItem()`。
- `app/Controllers/Admin/FamilyController.php`（新）：index/show/suspend/restore。
- `app/Controllers/Admin/ArchiveController.php`（新）：index/show/decideDelete。
- `app/Controllers/Admin/ExhibitionController.php`（新）：index/show/offline。
- `app/Controllers/Admin/QuotaController.php`（新）：index/show（只读）。
- `app/Controllers/Admin/ModerationController.php`：新增 tributeStatus/tributeBatch/submissionStatus；renderIndex 传 pendingTributes/pendingSubmissions。

### Routes（app/routes.php）
- `POST /exhibitions/{id}/edit`、`POST /exhibitions/{id}/items/{itemId}/edit`、`POST /exhibitions/{id}/items/{itemId}/delete`
- `GET /admin/families`、`GET /admin/families/{id}`、`POST /admin/families/{id}/suspend`、`POST /admin/families/{id}/restore`
- `GET /admin/archives`、`GET /admin/archives/{id}`、`POST /admin/archives/{id}/delete-decision`
- `GET /admin/exhibitions`、`GET /admin/exhibitions/{id}`、`POST /admin/exhibitions/{id}/offline`
- `GET /admin/quotas`、`GET /admin/quotas/{type}/{id}`
- `POST /admin/moderation/tributes/{id}`、`POST /admin/moderation/tributes/batch`、`POST /admin/moderation/submissions/{id}`

### Views
- `app/Views/exhibition/show.php`：展览信息编辑表单、展品说明渲染、内联编辑/移除表单。
- `app/Views/admin/families/{index,show}.php`（新）
- `app/Views/admin/archives/{index,show}.php`（新）
- `app/Views/admin/exhibitions/{index,show}.php`（新）
- `app/Views/admin/quotas/{index,show}.php`（新）
- `app/Views/admin/moderation.php`：待审祭奠记录、待审记忆征集投稿两栏。
- `app/Views/admin/_nav.php`：新增 家族空间/档案/展馆/存储配额 入口。

### Tests / Docs
- `tests/integration/v290_exhibition_admin_test.php`（新）
- `tests/run.php`：新增 Batch 5 测试段
- 任务书 §9 E5-1..E5-4 标记 ✅已实施 + 实施位置说明；文档状态更新为 Batch 0–5 已实施

## 4. 设计说明与取舍

- 展品「说明」在库中列名为 `caption`（任务书写作 note），统一按 caption 实现。
- 后台处置授权：家族暂停/恢复、档案删除审批（`approveDeleteAsAdmin`）、展馆强制下线均直接在后台控制器内以 `role===admin` 守卫执行，不经家族角色 Policy（平台运营权），并全部写 `Audit::log('admin.*')`。
- 配额页只读，不直接改配额数据（配额调整应走会员套餐与容量设置流程）。
- `ai_workflows` 后台管理复用既有 `AdminAiJobController`（已存在），未重复建设。
- 追思会签到条目多为访客记录、无独立审核态，未单列审核队列，避免与纪念馆审核重叠；如后续需要可单独扩展。

## 5. 测试命令与结果

```
bash bin/test.sh                                          # 通过 517 / 失败 0
vendor/bin/phpstan analyse --no-progress --memory-limit=1G # No errors
git diff --check                                          # exit 0
```

## 6. 剩余 / 后续

- 未提交 Git（HEAD 仍 `afd1874`）；用户未授权提交。
- Batch 6（E6 小程序核心编辑对等）仍为规划。
