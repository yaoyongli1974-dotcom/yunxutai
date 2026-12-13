# 小程序功能扩展方案（v3.0 生态化移动端）

> 状态：**已完成（Batch A、Batch B、Batch C、Batch D、Batch E 全部实施并验证；552 通过 / 0 失败）**
> 基线：HEAD `05f0646` / v2.9.0。

---

## 1. 现状诊断：小程序到底缺什么

### 1.1 服务端已有能力（API 层 82 路由，覆盖完整）

| 域 | 已有 API 能力 |
|---|---|
| 认证 | token 登录、微信登录、手机号验证码、登出、/me、微信扫码 |
| 纪念馆 | 公开列表、详情、文章；祭奠、留言、申领、成员邀请/改角色/移除/作废邀请 |
| 家族 | 列表/创建/详情、成员、邀请、接受邀请 |
| 人物 | 列表、创建、详情（**无编辑/删除/转移/合并**） |
| 谱系 | 谱系图、提交关系、审核关系 |
| 档案 | 列表、创建、详情、**编辑、恢复**（无删除申请/文件上传/版本回滚/批量） |
| 时间线 | 事件列表/创建/编辑/归档 |
| 展馆 | 列表、创建、发布（**无展览编辑/展品增删改**） |
| AI | 工作流创建/查询/取消、候选事实审核、口述史会话全链路（授权/转写/分段/纠错/审核/导出） |
| 家族工具 | 称谓、全文检索、家族问答、迁徙图、传家宝、时间胶囊 |
| 提醒 | 纪念日 upcoming、农历忌日、日历订阅、微信订阅消息授权 |
| 其它 | 通知列表/已读、举报、私密信 |

**结论：服务端 80% 能力已就绪，小程序只消费了一部分。**

### 1.2 小程序页面动作密度（bindtap/change/input 计数）

```
0  anniversaries/index     ← 纯展示，无任何交互
1  article/view, exhibitions/list, genealogy/index
2  notifications/list
3  ai/workflow, invitations/accept, voice-note/record
4  account/account
5  memorials/list, report/report
6  family-tools/index, manage/members
7  families/list
8  families/detail
10 memorial/detail
11 archives/list, timeline/list
12 persons/list
13 manage/create
```

### 1.3 核心缺口（按用户价值排序）

| # | 缺口 | 说明 |
|---|---|---|
| G1 | **纪念馆自身不可编辑** | 详情页只有「成员管理」。生平/照片/文章/时间轴/身份核验/公开管理全部只能去 web 端 |
| G2 | **档案只能建+改字段** | 无文件上传、无删除申请、无版本回滚、无批量、无标签、无人物关联 |
| G3 | **人物只能建，不能维护** | 无编辑、无软删除/恢复、无转移、无合并、无支系分配 |
| G4 | **展馆只能发布** | 无展览信息编辑、无展品增删改排序 |
| G5 | **家族只能建/看** | 无家族信息编辑、无归档/停用/恢复、无支系维护 |
| G6 | **时间线不能挂人物/恢复** | 编辑已做，但事件关联人物多选、归档恢复 UI 缺 |
| G7 | **提醒/纪念日页无操作** | anniversaries/index 纯展示，无法新增/管理提醒 |
| G8 | **无统一"我的"事务中心** | 投稿审核、待办、草稿、待审关系、待审哀思分散 |

---

## 2. 设计原则

1. **API 优先复用**：能复用现有 Service 的新端点，严禁在 Controller 里重写业务规则（沿用 v2.9 各 Batch 的 Service 层）。
2. **隐私与权限对齐 web**：所有可见性判断走 `Policy`，移动端不另起一套。
3. **小步可测**：每个批次先写失败测试（API 级），再实现，`bin/test.sh` 全绿。
4. **上传走签名直传/分片**：媒体上传复用现有 chunk upload 体系，不新造存储。
5. **移动端交互约束**：单列、大触控区、`<details>` 折叠改 wx 折叠面板、长表单分步。

---

## 3. 批次规划（建议 v3.0.0 分 5 批，可按优先级裁剪）

### Batch A — 纪念馆全生命周期移动编辑（P0，价值最高）
**目标**：让用户在手机里就能完整管理自己创建的纪念馆，不再被迫去 web。

- **API 新增**
  - `POST /api/v1/manage/memorials/{id}/edit` → 复用 `MemorialService::updateProfile`（字段白名单同 web：title/summary/birth/death/place/bio/theme/visibility/family_id），返回 `{ok}`。
  - `POST /api/v1/manage/memorials/{id}/visibility` → 公开申请/撤回（走 `VerificationService` 现有流程）。
  - `POST /api/v1/manage/memorials/{id}/life-events` 增 / `{eventId}/edit` 改 / `{eventId}/delete` 删（复用 `LifeEvent` 相关 Service）。
  - `POST /api/v1/manage/memorials/{id}/articles` 增 / `{articleId}/edit` / `{articleId}/delete`（复用 Article Service）。
- **小程序页**
  - `pages/manage/edit`（纪念馆资料编辑，分步：基本信息→生平→隐私/家族归属）。
  - `pages/manage/life`（人生轨迹增删改）。
  - `pages/manage/articles`（纪念文章增删改）。
  - memorial/detail 增加「管理」入口区（编辑资料/生平原/文章/身份核验），仅 owner/editor 可见。
- **测试**：`v30_memorial_manage_test.php` —— 编辑资料 422 & 成功、时间线增删、文章发布可见性、非成员 403。

### Batch B — 档案移动维护（P1）
- **API 新增**
  - `POST /api/v1/archives/{id}/files`（上传，复用 chunk/分片）
  - `POST /api/v1/archives/{id}/delete-request`、`{id}/versions`、`{id}/rollback`
  - `POST /api/v1/families/{id}/archives/bulk`
  - `GET /api/v1/archives/{id}/tags`、`POST` 增、`POST /api/v1/archives/{id}/persons` 关联人物
- **小程序**：archives/list 增加文件上传区、删除申请、版本列表+回滚、批量勾选、标签、关联人物。
- **测试**：`v30_archive_mobile_test.php`。

### Batch C — 人物/支系/关系移动维护（P1）
- **API 新增**
  - `POST /api/v1/persons/{id}/edit`、`{id}/delete`、`{id}/restore`、`{id}/transfer`
  - `POST /api/v1/families/{id}/persons/{pid}/merge/{dupId}`
  - `POST /api/v1/families/{id}/branches` 增/`{bid}/edit`/`{bid}/delete`、`{pid}/branch` 分配
- **小程序**：persons/list 编辑/删除/恢复/转移/合并；genealogy 支系维护。
- **测试**：`v30_person_mobile_test.php`。

### Batch D — 展馆/家族移动管理（P2）
- **API 新增**
  - 展馆：`POST /api/v1/exhibitions/{id}/edit`、`{id}/items` 增、`{itemId}/edit`、`{itemId}/delete`、`{id}/chapters`
  - 家族：`POST /api/v1/families/{id}/edit`、`{id}/status/{action}`
- **小程序**：exhibitions/list 展览编辑、展品增删改排序；families/detail 家族信息编辑+状态管理+支系入口。
- **测试**：`v30_exhibition_family_mobile_test.php`。

### Batch E — 事务中心与提醒（P2/P3）
- **API**：`GET /api/v1/me/todos`（聚合：待审关系/待审投稿/待接受邀请/草稿馆）；`POST /api/v1/calendar/subscriptions/{id}/revoke`（撤销订阅）。
- **小程序**：新增 pages/todos/index 事务中心页；account 加入口与待办数、订阅撤销；通知中心加类型标签。
- **测试**：`v30_todo_mobile_test.php`（5 例）。
- **实施状态**：✅ 已实施（2026-12-13）。

---

## 4. 关键技术约束与风险

| 项 | 说明 |
|---|---|
| 上传链路 | 现有分片上传仅在 web；移动端需确认 `wx.uploadFile` 能否对接，或走直传签名 URL（`/api/v1/upload` 若不存在需新增） |
| 表单长度 | 纪念馆编辑字段多，移动端必须分步或折叠，避免滚动地狱 |
| 隐私过滤 | 人物 `visibleRows`/档案 `canViewResource` 必须每页重新校验，避免列表直出越权 |
| 角色识别 | 详情页 `resolveRole()` 的 `/me` 兜底当前只在 owner 为 null 时触发，需确保 editor 也正确识别 |
| 真机域名 | `https://yunxutai.cn` 需在微信公众平台配置 request/uploadFile 合法域名，否则仅开发者工具可测 |
| 测试账号 | 生产无 demo 账号；测试需新增或授权创建演示数据 |

---

## 5. 验收标准（每批）

1. 新增 API 各有失败测试先行，实现后转绿。
2. `bash bin/test.sh` 全通过（0 失败），`phpstan` 0 错误，`git diff --check` 干净。
3. 无新迁移优先（复用现有表），如有迁移需幂等 + 全新安装验证。
4. 移动端页面：空/加载/错误/成功四态齐全，权限不足时按钮隐藏且 API 403。
5. 真机验证：至少在一台真机走通"创建纪念馆→编辑资料→加时间线→加档案文件"完整链路。

---

## 6. 优先级建议

若时间有限，最低交付 **Batch A**（纪念馆移动编辑）即可解决你最痛的"建了不能操作"问题；**Batch B+C** 补齐档案与人物维护形成家族闭环；**D/E** 为体验完善。

请确认：
1. 是否按 A→B→C→D→E 全量推进，还是先做 **A**（+B）验证价值？
2. 媒体上传走 `wx.uploadFile` 直连，还是新增签名直传端点（需评估现有存储与配额逻辑）？
3. 生产是否需要我建测试演示数据（会在生产库写入）。
