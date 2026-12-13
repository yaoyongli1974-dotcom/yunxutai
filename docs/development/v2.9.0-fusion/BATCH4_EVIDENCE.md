# Batch 4 测试证据 · E4 时间线聚合展示

- 实施日期：2026-12-13
- 依据：`docs/development/v2.9.0-fusion/DATA_FUSION_AND_MAINTENANCE_TASK_BOOK.md` §8
- Git 基线：分支 `main`，HEAD `afd1874`（v2.8.0）。本批未提交。

## 1. 交付内容

### E4-1 人物页时间线聚合
- `app/Services/FamilyPersonService.php` 新增只读 `timeline(?array $user, int $familyId, int $personId): array`：
  - 家族事件来源：`family_event_persons` 关联 + `FamilyTimelineService::events()`（复用现成隐私过滤，含 role 口径）。
  - 纪念馆生平来源：`person_memorial_links`（status=active）→ `memorials`，逐馆 `Policy::canView()` 过滤（`life_events` 无 privacy 列，以纪念馆可见性为口径）。
  - 输出统一结构 `{source,id,event_date,title,description,location,event_type,origin}`，按 `event_date` 升序、空日期靠后、同日按 id。
- `app/Controllers/FamilyPersonController.php` `show()` 传 `timeline`。
- `app/Views/family/persons/show.php` 生平时间线卡改为真实聚合列表（来源标签：家族大事记 / 纪念馆生平·馆名），空态回退提示。

### E4-2 纪念馆页展示家族大事记
- `app/Controllers/MemorialController.php` 新增 `familyEvents()`（读 `memorials.family_id`，调 `FamilyTimelineService::events($user,$familyId,'',8)`）。
- `app/Views/memorial/show.php` 新增 `#family-events` 区块（无归属或无可见事件不渲染），末尾链向家族完整时间轴。

## 2. 测试

新增 `tests/integration/v290_timeline_aggregation_test.php`（3 例），`tests/run.php` 新增 Batch 4 分区 require：

- `v2.9 E4-1 人物页聚合家族事件与纪念馆生平并按日期排序`
- `v2.9 E4-1 私密纪念馆生平不在公开人物页出现`
- `v2.9 E4-2 纪念馆页展示关联家族大事记`

## 3. 验证结果（真实命令与退出码）

| 命令 | 退出码 | 结果 |
|---|---|---|
| `bash bin/test.sh` | 0 | 通过 510 / 失败 0（Batch 3 后 507 + 新增 3） |
| `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | 0 | No errors |
| `git diff --check` | 0 | 无空白错误 |

- 本批未新增迁移；表结构不变，依赖 Batch 1 的 `20261212_006`（`memorials.family_id`）。
- 空库安装路径未因本批变化（无 schema/migration 改动）。

## 4. 已知边界

- 聚合为只读展示，不物理合并 `life_events` / `family_events`（后续评审）。
- 纪念馆生平过滤以纪念馆整体可见性为口径；`life_events` 无独立隐私列为既定设计约束。
