# v2.9.0 Batch 0 + Batch 1 · 实施证据

- 实施时间：2026-12-12
- 基线：`main` @ `afd1874`（v2.8.0）
- 范围：任务书 `DATA_FUSION_AND_MAINTENANCE_TASK_BOOK.md` 的 Batch 0（测试/迁移骨架）+ Batch 1（E1 双向关联）
- 未提交 Git（遵守任务书 Git 纪律）

## 1. 交付内容

### Batch 0
- 新增迁移 `database/migrations/20261212_006_v290_memorial_family_link.php`：
  `memorials.family_id`（可空，NULL=未归属）+ `idx_memorials_family` + 外键 `fk_memorials_family`（`ON DELETE SET NULL`），全部用 `information_schema` 守卫，幂等可重跑。
- `database/schema.sql`：`memorials` 增 `family_id` 与索引；外键仅由迁移添加（因 schema.sql 中 `families` 定义晚于 `memorials`，内联 FK 会导致建表 1005 失败——已实测并修正）。
- `tests/integration/v290_fusion_test.php`：新测试文件；`tests/run.php` 追加 `[v2.9 Batch 1 数据融合]` 分区并 require。

### Batch 1
- `MemorialService::validate/updateProfile`：表单支持 `family_id`，保存时写入（0→NULL）。
- `Manage\MemorialController::profile/updateProfile`：加载可管理家族下拉；服务端二次校验 `family_id` 必须在用户拥有的 `owner/admin` 家族内，否则 422。
- `Views/manage/profile.php`：新增"归属家族（可选）"下拉与说明。
- `MemorialController::show`：新增 `relatedFamily()`（按 `family.view` 过滤）与 `relatedPersons()`（`person_memorial_links` + `FamilyPersonService::visibleRows` 隐私过滤）。
- `Views/memorial/show.php`：新增"在家族脉络中"区块（所属家族 + 关联人物 chip 链接）。
- `FamilyController::show`：加载 `relatedMemorials`（`memorials.family_id=当前家族` + `Policy::canView` 过滤）。
- `Views/family/show.php`：新增"关联纪念馆"区块。
- `FamilyPersonController::show`：新增 `linkedArchives`（`archive_person_links` + `Policy::canViewResource('archive')`）。
- `Views/family/persons/show.php`：新增"关联档案""生平时间线"区块。
- `Views/archive/show.php`：关联人物 chip 由纯文本改为跳转人物页的链接。

## 2. 测试证据（真实命令与结果）

| 命令 | 结果 |
|---|---|
| `bash bin/test.sh` | **通过 495 / 失败 0**（基线 490 + 新增 5） |
| `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | `[OK] No errors` |
| `git diff --check` | 退出 0，无空白错误 |

### 新增用例（5）
- `v2.9 E1-1 纪念馆资料表单可保存归属家族`（无权者改归属 403/404，且 `family_id` 不变）
- `v2.9 E1-1 归属家族后纪念馆页与家族页双向可见`
- `v2.9 E1-1 归属到无权家族会被拒绝`（422）
- `v2.9 E1-2 人物页展示关联档案且私密档案不外泄`
- `v2.9 E1-3 纪念馆页展示关联人物并按隐私过滤`

### 迁移验证（隔离库）
- `mysql jidian_fresh_v29 < database/schema.sql` → OK
- 逐一应用全部 66 个迁移文件 → `failed=0`；`memorials.family_id` 与 `fk_memorials_family` 存在。
- 重复应用 `20261212_006` → `idempotent_errors=0`。
- 验证后删除临时库。

## 3. 期间发现并修正的问题
- **建表顺序**：schema.sql 里 `families` 晚于 `memorials`，内联 FK 触发 1005。改为只在迁移中添加 FK。
- **隐私口径**：测试初版误用 private 家族 / living 人物，被 `Policy::canViewResource` 正确拒绝；已修正夹具为 public 家族 + 已核验逝者。
- **字段缺失**：纪念馆页关联人物查询初版漏选 `is_deceased/verification_status`，导致 `visibleRows` 误判为活人而隐藏；已补齐。

## 4. 风险 / 未验证
- `family_id` 仅通过资料页设置，尚无家族侧"邀请纪念馆归属"入口（可后续批次补）。
- 时间线"聚合展示"（E4）尚未做，人物页当前仅提供入口链接。
- 未在浏览器手工验证 UI；已用 HTTP 集成测试覆盖渲染关键文案。
- 迁移仅在隔离库验证，未对本地 `jidian` 生产库执行（遵守不擅自动生产数据）。
