# v2.9.0 Batch 6 · E6 小程序核心编辑对等 — 实施与测试证据

- 实施时间：2026-12-13
- Git 基线：`main` @ `afd1874`（v2.8.0 tag），Batch 6 未提交
- 前置批次：Batch 0–5 已实施（累计 517 通过）

## 1. 执行摘要

将小程序端由"只读浏览"补齐到"与 Web 端核心编辑对等"：家族事件新增/编辑/归档、档案编辑/恢复、订阅授权与日历订阅。全部复用 Web 端同一批 Service 与 Policy，不在端侧重写权限判断。

## 2. 修改清单

### 后端 API
- `app/Api/Controllers/FamilyV2Controller.php`
  - 新增 `updateArchive(Request, string $archiveId)` — 复用 `ArchiveService::update`，字段白名单 title/description/archive_type/event_date/location/source_type/source_description/privacy/change_note。
  - 新增 `restoreArchive(Request, string $archiveId)` — 复用 `ArchiveService::restore`，返回 `{ok, changed}`。
  - 新增 `updateEvent(Request, string $eventId)` — 复用 `FamilyTimelineService::update`，支持 person_ids 重关联。
  - 新增 `archiveEvent(Request, string $eventId)` — 复用 `FamilyTimelineService::archive`。
- `app/routes-api.php`
  - `POST /api/v1/archives/{id}/edit` → `updateArchive`
  - `POST /api/v1/archives/{id}/restore` → `restoreArchive`
  - `POST /api/v1/family-events/{id}/edit` → `updateEvent`
  - `POST /api/v1/family-events/{id}/archive` → `archiveEvent`

### 小程序
- `miniprogram/utils/api.js`：新增 `createEvent`/`updateEvent`/`deleteEvent`/`updateArchive`/`restoreArchive`/`grantWechatSubscribe`/`listCalendarSubscriptions`/`createCalendarSubscription` 并导出。
- `miniprogram/pages/timeline/list.{js,wxml,wxss}`：重写为可新增/编辑/归档事件（类型与隐私 picker、日期校验、归档二次确认）。
- `miniprogram/pages/archives/list.{js,wxml,wxss}`：增加编辑/恢复入口，类型与隐私 picker，状态标签翻译。
- `miniprogram/pages/account/account.{js,wxml,wxss}`：新增"纪念日提醒与订阅"区块（微信提醒授权 + 日历订阅列表/生成）。

### 测试
- `tests/integration/v290_miniprogram_edit_test.php`（新增，5 测试，真实 Bearer token + /api/v1 HTTP）
  - `v2.9 E6-1 API 更新事件`
  - `v2.9 E6-1 API 删除事件`
  - `v2.9 E6-2 API 更新档案`
  - `v2.9 E6-2 API 恢复归档档案`
  - `v2.9 E6-3 订阅授权接口调用`
- `tests/run.php`：新增 `[v2.9 Batch 6 小程序核心编辑对等]` 分区 `require`。

### 文档
- `DATA_FUSION_AND_MAINTENANCE_TASK_BOOK.md`：状态行更新为全批次落地；E6-1/E6-2/E6-3 标注 ✅已实施。

## 3. 测试证据

| 命令 | 结果 |
|---|---|
| `bash bin/test.sh` | 通过 522 / 失败 0 |
| `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | No errors |
| `git diff --check` | exit 0 |
| `node --check`（4 个改动 JS） | 全部 OK |

## 4. 未执行 / 已知限制

- 真实微信订阅消息授权（`wx.requestSubscribeMessage` 成功回调换取真实 openid）依赖真实模板 ID 与已配置的 WX 凭据；测试环境用 dummy 凭据 + 直接配额授予路径覆盖接口契约。
- 小程序纪念馆资料表单编辑未原生实现，仍通过 Web 端编辑（任务书 E6-3 允许"进入 Web 或原生表单"二选一）。
- 小程序端未跑真机/开发者工具预览（本环境无 Node 小程序运行时），仅做语法 `node --check` 与后端 API 端到端验证。
