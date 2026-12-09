# 云叙台 v2.5.0 闭环修复与信任加固 · 实施任务书

- 文档状态：**已实施（2026-12-10）**；A1–A8、A10–A31 已完成并通过回归测试，A9 真实支付按本文边界未实施
- 编写时间：2026-12-09
- 编写依据：`docs/development/v2.4.0-product-audit/` 五份审计文档、当前仓库真实代码复核
- 适用基线：`main` @ `3523987fa1289823ff0b8370e75cd5792dc8d96d`（v2.4.0 release）
- 文档性质：可执行任务书；每项均给出根因、修复设计、影响文件、测试用例与验收标准

> 行号说明：本文行号来自 2026-12-09 静态审查与复核。实施前必须重新定位，禁止直接按行号打补丁。
>
> Git 纪律：本任务书不授权 commit / push / tag / release / 生产部署。任何提交需另行明确授权。

---

## 1. 背景与目标

v2.4.0 已完成产品能力建设与审计，但审计确认存在 31 项缺陷：3 项阻断核心数据操作，10 项隐私/展示/AI 链路问题，13 项业务一致性缺陷，5 项体验问题。本轮目标不是新增功能，而是：

1. 修复会导致数据丢失、SQL 失败、隐私泄露的 P0 缺陷；
2. 让已建设但不可达、不可用、不可见的业务闭环真正可用；
3. 为每项修复补齐可重复执行的回归测试；
4. 保持现有架构、数据模型与部署方式不变，不引入新框架。

### 1.1 本轮不做

- 不新增产品模块、不重做 UI 风格；
- 不接入真实微信支付/支付宝生产收款（缺商户资质与密钥）；
- 不实现 v2.6 的跨模块数据融合、通用邀请码体系；
- 不做全站安全治理、审计、灾备专项；
- 不删除或重置任何现有业务数据；
- 不在未授权情况下提交 Git。

### 1.2 完成定义（Definition of Done）

每项任务必须同时满足：

- [ ] 有失败测试先行复现（或说明无法自动化的原因）；
- [ ] 代码改动仅覆盖本项范围；
- [ ] 目标测试通过；
- [ ] `bash bin/test.sh` 全量通过（含新增用例）；
- [ ] `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` 0 错误；
- [ ] `git diff --check` 无空白错误；
- [ ] 交付报告列出真实命令、退出码、通过/失败数量；
- [ ] 未虚报“已完成”。

---

## 2. 当前基线

### 2.1 Git

| 项 | 值 |
|---|---|
| 分支 | `main` |
| HEAD | `3523987`（v2.4.0 release，2026-12-09 20:38） |
| origin 同步 | 与 `origin/main` 一致，无领先/落后 |
| 暂存区 | 空 |
| 已跟踪文件 diff | 无 |
| stash | 无 |
| 未跟踪文件 | 6 份 Antigravity 文档 + 本任务书 |

### 2.2 测试与静态检查

| 命令 | 结果 | 说明 |
|---|---|---|
| `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | 0 错误 | level 5，分析 app/bin/config |
| `bash bin/test.sh` | 390 通过 / 1 失败 / 391 项 | 唯一失败为本地 WX 凭据为空导致的环境问题 |
| 失败用例 | `API 微信登录链路与未配置回退: 凭据已配置时不应报 wechat_not_configured` | CI 在 `.github/workflows/ci.yml:93-94` 注入 dummy 凭据，故 CI 绿 |

### 2.3 测试框架事实

- 入口：`bin/test.sh` → `php tests/run.php`，**只执行这一个文件**。
- 助手：`tests/Support/Harness.php`
  - `test(string $name, callable $fn)`
  - `check(bool, string)` / `check_contains()` / `check_not_contains()`
  - `http(string $method, string $path, ?array $form, array $files, bool $follow)`
  - `api(string $method, string $path, ?array $json, ?string $token)`
  - `csrf_token(string $path)`、`login(string $email, string $password)`、`reset_session()`
- 数据库：`App\Core\Db`，测试库 `jidian_test`，每次 `bin/test.sh` 重建并导 demo 数据。
- 新增测试一律追加到 `tests/run.php` 对应分区；若确需拆分文件，必须同步修改 `bin/test.sh`，否则不会执行。

---

## 3. 批次划分与依赖

| 批次 | 范围 | 目标 | 依赖 |
|---|---|---|---|
| Batch 0 | 测试基建 | 消除本地环境噪声，保证基线与 CI 一致 | 无 |
| Batch 1 | A1–A3 | 先止血：数据写入失败、档案删除不可达、编辑丢字段 | Batch 0 |
| Batch 2 | A10–A14 | 隐私与公开展示正确性 | Batch 1（可并行开发，合并前需 Batch 1 稳定） |
| Batch 3 | A4–A8 | AI 处理链路可用 | Batch 0；A5 依赖 A4 |
| Batch 4a | A15–A19 | 机构、支付、移交、日历、通知一致性 | Batch 1 |
| Batch 4b | A20–A26 | AI 重试、邀请、标注、合并、双人共审、小程序 | Batch 3（A20）、Batch 4a（A24/A25） |
| Batch 5 | A27–A31 | P2 体验与一致性问题 | Batch 1–4 稳定后 |

**执行原则**：每批独立可验收；上一批全量测试通过后再进入下一批。禁止把多批混在一次提交/一次验收中。

---

## 4. Batch 0 · 测试基建

### B0-1 本地测试套件固定微信凭据

- 问题：本地 `.env` 的 `WX_APPID`/`WX_SECRET` 为空，导致 1 项测试稳定失败；CI 因显式注入 dummy 值而通过。
- 修复：在 `bin/test.sh` 启动测试服务器与执行 `tests/run.php` 前统一导出：
  - `WX_APPID=ci-test-appid`
  - `WX_SECRET=ci-test-secret`
  - 若测试涉及公众号/小程序其它 WX 变量，同样给出确定性 dummy 值。
- 影响文件：`bin/test.sh`。
- 测试/验收：
  - `bash bin/test.sh` → 391/391 通过；
  - 不修改任何业务代码；
  - CI 行为不变。
- 规模：S。

### B0-2（可选）测试分区约定

- 在 `tests/run.php` 增加注释分区：`[v2.5 Batch 1]`、`[v2.5 Batch 2]` 等，便于定位回归。
- 不改变 runner 结构。

---

## 5. Batch 1 · P0 数据与核心操作（A1–A3）

### A1 收录为留言写入不存在的列

**级别**：P0 ｜ **规模**：S

**现象**
投稿审核选择“收录为留言”时接口 500；留言未生成。

**根因**
`app/Services/MemoryCollectionService.php`（约 454-455）向 `messages` 插入 `moderated_by`、`moderated_at`；`messages` 表与 `App\Models\Message::setStatus()` 使用 `audited_by`、`audited_at`（`app/Models/Message.php` 约 130-140）。

**修复设计**
1. 将 `publish_as=message` 分支字段改为 `audited_by`、`audited_at`；
2. 复核该分支其余字段是否与 `messages` 表一致：`memorial_id`、`user_id`（匿名投稿如何取值）、`content`、`visibility`、`status`、`source`；
3. 若投稿无登录用户，`user_id` 使用馆主或系统账号需在注释中写明产品口径；
4. 写入成功后记录 `Audit::log`，失败必须回滚整个审核事务。

**影响文件**
- `app/Services/MemoryCollectionService.php`
- 视需要：`app/Models/Message.php`（仅补测试所需常量/方法时）

**测试用例（tests/run.php）**
1. `v2.5 A1 收录为留言成功并写入审核字段`
   - 以馆主登录，创建投稿链接 → 匿名提交 → 审核 `decision=approve&publish_as=message`；
   - 断言 HTTP 302 且 `messages` 新增 1 行；
   - 断言 `audited_by` 等于审核人、`audited_at` 非空、`status` 合法；
   - 纪念馆公开页/管理页可见该留言。
2. `v2.5 A1 收录为文章路径不受影响`
   - 同一投稿 `publish_as=article`，断言文章表新增且留言表不新增。

**验收标准**
- 两种收录方式均成功；
- 无 SQL 异常；
- 原有投稿审核测试全绿；
- 新增用例在修复前失败、修复后通过（提交证据时说明）。

---

### A2 档案“申请删除”后详情 404、无法审批

**级别**：P0 ｜ **规模**：M

**现象**
成员提交删除申请后，档案从列表消失、详情 404；馆主无法进入审批，档案永久卡在 `delete_requested`。

**根因**
`ArchiveService::getVisible()` 与 `listForFamily()` 只接受 `status IN ('active','archived')`；`requestDelete()` 写入 `delete_requested`；`approveDelete()` 与路由存在但无入口。

**修复设计**
1. 可见性查询增加 `delete_requested`，但按角色区分：
   - 馆主/管理员/档案编辑：可见并显示“待审批删除”状态；
   - 普通访客/无关成员：仍不可见（避免泄露待删内容）。
2. 档案详情页在 `delete_requested` 时展示审批区（仅有权审批者）：
   - “驳回申请”：恢复 `active`，清空 `delete_requested_at`/申请人字段（以实际列为准）；
   - “批准删除”：调用现有 `approveDelete()`。
3. 档案列表为待删档案增加状态徽标与筛选；
4. 审批操作必须有 CSRF、权限校验、审计日志；
5. 明确物理删除与软删除口径：优先软删除（`deleted`），文件清理走现有队列/服务，不直接 `unlink` 用户原件。

**影响文件**
- `app/Services/ArchiveService.php`
- `app/Controllers/ArchiveController.php`（或管理端控制器）
- `app/Views/archive/index.php`、`app/Views/archive/show.php`
- `app/routes.php`（如需补驳回路由）
- 相关 Policy（仅当现有权限不足）

**测试用例**
1. `v2.5 A2 申请删除后馆主仍可查看并驳回`
   - 创建档案 → 编辑者申请删除 → 馆主 GET 详情 200，页面含“待审批删除”；
   - POST 驳回 → 状态回 `active`，详情正常，列表恢复。
2. `v2.5 A2 批准删除后不可再访问`
   - 再次申请 → 馆主批准 → 状态为约定终态；
   - 访客 GET 详情 404；
   - 审计日志存在。
3. `v2.5 A2 无权限成员看不到待删档案`
   - 另一家族用户 GET → 404；本家族 viewer 视产品口径断言（建议不可见）。

**验收标准**
- 申请→审批全链路可达；
- 无“提交后永久 404”；
- 权限与审计符合现有 Policy；
- 文件处理不造成孤儿文件（如实现清理，断言记录状态）。

---

### A3 档案编辑表单缺字段导致保存丢数据

**级别**：P0 ｜ **规模**：M

**现象**
每次在档案详情页保存编辑，档案类型、事件日期、地点、来源信息被重置/清空。

**根因**
`app/Views/archive/show.php` 编辑表单只提交 title/description/privacy/change_note；`ArchiveService::normalize()` 对缺失字段取默认值（`archive_type='document'`、日期/地点/来源置空）。

**修复设计**
1. 表单补齐可编辑字段：
   - `archive_type`（document/photo/audio/video/letter/other，以服务层枚举为准）
   - `event_date`（可空）
   - `location`
   - `source_type`
   - `source_description`
   - `status`（仅管理员/馆主可改，普通编辑者只读）
2. 服务层采用“部分更新”语义：未出现在请求中的字段保持原值；显式空值才清空；
3. 校验：类型枚举、日期格式、长度上限与现有 `normalize()` 保持一致；
4. 保存后仍生成版本快照与 change_note；
5. 详情页展示所有已保存字段，便于用户确认未丢失。

**影响文件**
- `app/Views/archive/show.php`
- `app/Services/ArchiveService.php`
- `app/Controllers/ArchiveController.php`（参数透传/权限）
- 测试：`tests/run.php`

**测试用例**
1. `v2.5 A3 编辑表单包含全部档案字段`
   - GET 详情，断言存在 `name="archive_type"`、`name="event_date"`、`name="location"`、`name="source_type"`、`name="source_description"`。
2. `v2.5 A3 仅改标题不会清空其它字段`
   - 创建含全部字段的档案；
   - POST 编辑仅改 title（模拟旧客户端/最短表单）；
   - DB 断言 archive_type/event_date/location/source_* 原值保持不变。
3. `v2.5 A3 显式修改字段可持久化`
   - 修改 type/date/location/source 并提交，刷新后值一致；
   - 版本表新增快照。
4. `v2.5 A3 非法类型/日期被拒绝`
   - 断言 422 且数据未变。

**验收标准**
- 任意一次编辑不再造成未提交字段丢失；
- 表单字段与服务层白名单一致；
- 版本与审计正常。

---

## 6. Batch 2 · 隐私与展示（A10–A14）

### A10 公开纪念馆只展示照片，视频/音频/文档不可见

**级别**：P0 ｜ **规模**：M

**根因**
`app/Controllers/MemorialController.php::gallery()` 过滤 `kind === 'photo'`。

**修复设计**
1. 画廊查询保留全部允许公开的媒体类型：photo/video/audio/document；
2. 视图按类型渲染：
   - photo：现有网格 + 灯箱；
   - video：`<video controls preload="metadata">`，封面用缩略图；
   - audio：`<audio controls preload="metadata">`；
   - document：卡片 + 文件名/大小 + 受控下载链接（不直接暴露磁盘路径）。
3. 仅展示 `status='active'` 且 `visibility` 允许公开的媒体；私密/仅家族内容不进入公开页；
4. 空状态与分页保持现有体验。

**影响文件**
- `app/Controllers/MemorialController.php`
- `app/Views/memorial/gallery.php`（或实际视图）
- `public/assets/css`（仅必要样式）
- `tests/run.php`

**测试用例**
1. `v2.5 A10 公开画廊展示四类媒体`
   - 为纪念馆各创建 1 条 photo/video/audio/document（active + 公开）；
   - GET 公开画廊，断言 `<img`、`<video`、`<audio`、文档标题/下载链接均出现。
2. `v2.5 A10 私密媒体不出现在公开画廊`
   - 创建 `visibility='family'` 或私密媒体，断言页面不含其标题/路径。
3. `v2.5 A10 访客无法通过直链下载私密文件`
   - 直接请求媒体下载路由，断言 403/404。

**验收标准**
- 四类媒体均可见且可播放/下载；
- 无隐私媒体泄露；
- 移动端布局不溢出（浏览器/视口检查）。

---

### A11 寄语 API 向普通成员泄露他人私密留言

**级别**：P0 ｜ **规模**：M

**根因**
`app/Api/Controllers/TributeController.php::messages()`（约 80-95）成员分支查询该纪念馆全部留言，未过滤 `visibility`。

**产品口径（需在实现中固化）**
- 公开留言：所有人可见；
- 私密留言：馆主/管理员可见本馆全部；普通成员/协作者仅可见自己写的；匿名访客不可见；
- 与 `App\Models\Message::privateForViewer()` 语义保持一致；
- Web 审核页仅馆主/管理员可进入，且审核列表可显示私密内容（用于审核），普通协作者不得查看。

**修复设计**
1. API 查询改为：
   - `status='visible'`；
   - `visibility='public' OR user_id = 当前用户`；
   - 若 `canManage`（馆主/管理员）则为 `visibility='public' OR visibility='private'`；
2. 统一使用一个查询构造方法，避免 Web/API 两套口径；
3. 审核页入口按 `canManage` 限制；协作者不可访问审核列表；
4. 补充索引检查：`messages(memorial_id, visibility, status)` 是否需要新增（先 `EXPLAIN`，不盲目加迁移）。

**影响文件**
- `app/Api/Controllers/TributeController.php`
- `app/Models/Message.php`（统一查询）
- `app/Controllers/Manage/MessageController.php`（如审核入口）
- `app/routes.php`（如权限中间件）
- `tests/run.php`

**测试用例**
1. `v2.5 A11 馆主可见本馆全部私密留言`
2. `v2.5 A11 普通成员只能看到自己的私密留言`
   - 用户 A、B 各写 1 条私密；A 请求 API，断言只见 A 的，不见 B 的。
3. `v2.5 A11 匿名/访客只能看到公开留言`
4. `v2.5 A11 协作者不能进入留言审核页`
   - 断言 403。

**验收标准**
- 三类角色可见范围与产品口径一致；
- Web 与 API 结果一致；
- 不引入 N+1 查询。

---

### A12 人物页泄露全站纪念馆标题

**级别**：P0 ｜ **规模**：S

**根因**
`app/Controllers/FamilyPersonController.php::show()`（约 92）直接查询全站 `memorials WHERE status='active' LIMIT 200`。

**修复设计**
1. 只查询与当前人物关联、且当前用户有权查看的纪念馆：
   - 通过 `person_memorial_links` 关联；
   - 再用现有纪念馆可见性 Policy 逐条过滤（或统一查询条件）；
2. 不再返回全站纪念馆；
3. 若产品需要“为该人物创建纪念馆”入口，单独提供不含敏感标题的创建按钮；
4. 限制返回数量并保持稳定排序。

**影响文件**
- `app/Controllers/FamilyPersonController.php`
- `app/Views/family/person.php`（或实际视图）
- 视需要：`app/Models/Memorial.php` 增加可见性查询方法
- `tests/run.php`

**测试用例**
1. `v2.5 A12 人物页只显示关联且有权查看的纪念馆`
   - 创建家族 A 人物、家族 B 私密纪念馆（未关联）；
   - 家族 A 成员 GET 人物页，断言页面不含家族 B 纪念馆标题。
2. `v2.5 A12 关联的公开纪念馆可见`
3. `v2.5 A12 关联但无权的纪念馆不可见`

**验收标准**
- 页面 HTML 不含未授权纪念馆标题；
- 关联纪念馆正常展示；
- 查询次数不随全站纪念馆数量增长。

---

### A13 家族时间轴/年记未按隐私过滤

**级别**：P0 ｜ **规模**：M

**根因**
`FamilyTimelineService::events()`（约 62-82）成员视角不加 `privacy` 过滤；`FamilyAnnualChronicleService` 无 privacy/is_deceased/verification 过滤。

**产品口径**
- 访客：仅 `families.privacy='public'` 且事件 `privacy='public'`；
- 家族成员：公开 + 家族内可见（`family`），不含 `private`；
- 馆主/家族管理员：可见全部；
- 年记：默认仅输出家族内可见内容；`private` 事件、未授权在世人物、未核验的敏感推断不得进入年记。

**修复设计**
1. `FamilyTimelineService::events()` 按角色拼接 `privacy` 条件；
2. `FamilyAnnualChronicleService` 查询增加：
   - 事件 `privacy != 'private'`（或按角色）；
   - 人物 `is_deceased`/授权状态/`verification_status` 按产品规则过滤；
3. 输出中如需标注来源，保留 privacy 标签但不泄露内容；
4. 补测试覆盖三种角色。

**影响文件**
- `app/Services/FamilyTimelineService.php`
- `app/Services/FamilyAnnualChronicleService.php`
- 相关控制器/视图
- `tests/run.php`

**测试用例**
1. `v2.5 A13 访客看不到家族私密事件`
2. `v2.5 A13 普通成员看不到 private 事件`
3. `v2.5 A13 管理员可见全部事件`
4. `v2.5 A13 年记不包含私密事件与未授权在世人物`
   - 断言输出文本不含敏感标题/姓名。

**验收标准**
- 三角色结果符合口径；
- 时间轴与年记口径一致；
- 无隐私字段泄露到 HTML/JSON。

---

### A14 纪念馆统计计数使用错误状态值

**级别**：P1 ｜ **规模**：S

**根因**
`app/Models/Memorial.php::counts()`（约 215-222）使用 `media.status='visible'`、`articles.status='visible'`；实际媒体为 `active`，文章为 `published`；返回 key 与视图 `photos` 不一致。

**修复设计**
1. 媒体统计改为 `status='active'` 且按可见性口径；
2. 文章统计改为 `status='published'`；
3. 统一返回 key：`photos`、`videos`、`audios`、`documents`、`articles`、`messages`、`tributes`（以视图实际使用为准）；
4. 视图不再自行猜测 key；
5. 如统计口径含“仅公开”，与 A10 保持一致。

**影响文件**
- `app/Models/Memorial.php`
- `app/Views/memorial/show.php`（或统计视图）
- `tests/run.php`

**测试用例**
1. `v2.5 A14 统计数等于真实 active 媒体与 published 文章数`
   - 各造 2 条 active + 1 条 hidden，断言计数为 2。
2. `v2.5 A14 统计 key 与视图一致`
   - 页面显示数字与 DB 一致。

**验收标准**
- 数字正确；
- 页面无 undefined index；
- 统计查询不显著增加页面耗时。

---

## 7. Batch 3 · AI 链路（A4–A8）

### A4 ProcessingClient 丢弃响应体且存储根路径错误

**级别**：P0 ｜ **规模**：M

**根因**
1. `app/Services/Ai/ProcessingClient.php`（约 142-149）`CURLOPT_WRITEFUNCTION` 只累计字节，不保存 body；`curl_exec()` 返回 true，后续解析空字符串。
2. `validateFile()`（约 254）使用 `dirname(__DIR__, 2) . '/storage'`，从 `app/Services/Ai` 解析为 `app/storage`，实际应为项目根 `storage/`。

**修复设计**
1. 使用 `CURLOPT_RETURNTRANSFER=true` 获取响应体；如需限制大小，在回调中累计并在超限时中止，同时保留已读内容；
2. 统一超时、HTTP 状态码、JSON 解析、错误信息脱敏；
3. 文件根路径改用 `BASE_PATH . '/storage'`（或现有 `Storage` 服务提供的根路径方法），禁止相对 `__DIR__` 推导；
4. 增加对非 2xx、非 JSON、超时、空响应的明确异常；
5. 保持 `ProcessingClient::enabled()/describe()` 行为不变。

**影响文件**
- `app/Services/Ai/ProcessingClient.php`
- 视需要：`app/Core/Storage.php`（暴露根路径方法）
- `tests/run.php`、`tests/Support/MockRespServer.php` 或新增 mock HTTP server

**测试用例**
1. `v2.5 A4 OCR 响应体被正确解析`
   - 启动本地 mock HTTP 服务返回 JSON `{text: "..."}`；
   - 调用 `ProcessingClient::recognize('ocr', ...)`，断言返回文本正确。
2. `v2.5 A4 非 2xx/超时/非 JSON 抛出可读异常`
3. `v2.5 A4 文件路径校验使用项目 storage 根`
   - 在 `storage/` 下创建临时文件，断言 `validateFile()` 通过；在 `app/storage` 下放文件不应被当作合法根。

**验收标准**
- 真实响应不再为空；
- 错误可定位且不泄露密钥；
- 现有 AI 相关测试全绿。

---

### A5 AI 工作流无 file_id 入口，语音转写链路断裂

**级别**：P0 ｜ **规模**：L

**根因**
- `AiWorkflowService::run()`（约 1943-1974）只在 `input['file_id']` 存在时调用 ProcessingClient；
- `app/Views/ai/index.php` 新建任务表单无文件选择；
- `VoiceNoteService::create()` 将音频存为 `audio_path` 传入工作流，`run()` 不识别；
- 转写结果未写 `oral_history_segments`。

**修复设计**
1. 明确工作流输入契约：
   - OCR：`file_id`（archive_files）；
   - 转写：`file_id` 或 `voice_note_id`/`audio_path`；
   - 事实提取/传记：`text` 或 `file_id`。
2. Web 新建任务表单：
   - 任务类型选择后动态展示可用档案文件下拉（仅当前用户有权访问的档案）；
   - 禁止手工输入 file_id；
   - 无可用文件时给出空状态与引导。
3. 服务层统一解析输入：
   - `file_id` → 查 archive_files → 校验家族/权限；
   - `voice_note_id` → 查 archive_voice_notes → 解析音频绝对路径；
   - `audio_path` 仅允许受控存储根内路径，禁止任意路径。
4. 转写完成后：
   - 将文本写回语音附注 `transcript`（如为空）；
   - 写入 `oral_history_segments`（关联 session/时间戳/说话人，字段以表结构为准）；
   - 失败时保留工作流错误状态，不写入半成品。
5. Worker 侧仍需按 archive 的 family 校验，不能只依赖创建时校验。

**影响文件**
- `app/Views/ai/index.php`
- `app/Controllers/AiController.php`（或实际控制器）
- `app/Services/AiWorkflowService.php`
- `app/Services/VoiceNoteService.php`
- `app/Services/ArchiveService.php`（文件查询）
- `app/Views/archive/show.php`（语音附注状态展示）
- `tests/run.php`

**测试用例**
1. `v2.5 A5 任务表单只列出有权访问的档案文件`
   - 断言不含其他家族文件。
2. `v2.5 A5 选择 file_id 创建 OCR 任务并完成`
   - mock OCR 返回文本；worker 执行一次；断言工作流 success、结果含文本。
3. `v2.5 A5 语音附注触发转写并写回 transcript/segments`
   - 上传音频 + trigger_transcribe；mock ASR；断言 `archive_voice_notes.transcript` 非空、`oral_history_segments` 新增。
4. `v2.5 A5 无权限 file_id 被拒绝`
   - 断言 404/403，不创建任务。
5. `v2.5 A5 audio_path 路径穿越被拒绝`

**验收标准**
- 用户可通过 UI 完成 OCR 与语音转写；
- 结果落库可见；
- 无跨家族文件访问；
- Worker 执行有可核验日志/状态。

---

### A6 候选事实从未落库

**级别**：P0 ｜ **规模**：M

**根因**
`AiWorkflowService::addFactCandidate()`（约 1439-1477）无调用者，候选事实面板恒空。

**修复设计**
1. 在 `extract_facts` 工作流成功解析后，将每条候选事实调用 `addFactCandidate()`：
   - `sourceType='ai_extraction'`；
   - `sourceId` 关联档案/口述史；
   - `confidence` 使用模型返回或保守默认；
   - `sourceExcerpt` 保留原文片段；
   - 去重键使用工作流+条目摘要，避免重复执行产生重复事实。
2. 候选事实状态必须为“待确认”，不得直接写入已确认事实；
3. 面板展示：来源、原文片段、置信度、确认/驳回操作；
4. 确认后才进入正式人物/家族事实，并记录确认人。

**影响文件**
- `app/Services/AiWorkflowService.php`
- `app/Models/MemoryFact.php`（或现有事实模型）
- `app/Controllers/AiController.php`
- `app/Views/ai/index.php`（候选面板）
- `tests/run.php`

**测试用例**
1. `v2.5 A6 事实提取完成后生成待确认候选`
   - mock 返回 2 条事实；断言 `memory_facts` 新增 2 条，`verification_status='pending'`（以实际枚举为准），来源字段正确。
2. `v2.5 A6 重复执行不产生重复候选`
3. `v2.5 A6 确认候选后进入正式事实并记录确认人`
4. `v2.5 A6 AI 失败时不写入候选`

**验收标准**
- 候选面板有真实数据；
- 未确认事实不进入正式档案；
- 来源可追溯。

---

### A7 AI 关闭时家族问答 500

**级别**：P0 ｜ **规模**：S

**根因**
`app/Services/FamilyQaService.php` 中 `AiClientFactory::makeFor('text')` 在 try 之外（约 101），`AI_ENABLED=false` 时异常未兜底。

**修复设计**
1. 将客户端创建移入 try，或先判断 `AiClientFactory::enabled('text')`；
2. AI 不可用时返回明确的降级结果：
   - 页面：提示“AI 问答未启用”，保留本地检索/资料浏览入口；
   - API：返回 200 + `mode=disabled` 或 503 + 可读错误（与现有 API 约定一致），不得 500；
3. 异常记录日志但不暴露内部细节。

**影响文件**
- `app/Services/FamilyQaService.php`
- `app/Controllers/FamilyQaController.php` / `app/Api/Controllers/...`
- 视图
- `tests/run.php`

**测试用例**
1. `v2.5 A7 AI 关闭时问答页正常降级`
   - 设置 `AI_ENABLED=false`，GET 页面 200，含“未启用”提示。
2. `v2.5 A7 AI 关闭时 API 返回可读错误而非 500`
3. `v2.5 A7 AI 开启时行为不变`（demo provider）

**验收标准**
- 无 500；
- 用户能理解当前状态；
- 恢复 AI 后功能正常。

---

### A8 CLI Worker 读不到后台 AI 配置

**级别**：P0 ｜ **规模**：M

**根因**
`app/bootstrap.php` 仅在非 CLI 时 `Settings::reset()`；`app/helpers.php` 的 `config()` 在 CLI 跳过 `Settings::load()`；`bin/ai-workflow-worker.php` 未显式加载设置。

**修复设计**
1. 统一初始化顺序：无论 SAPI，先加载 `.env`/配置，再按需 `Settings::load()`；
2. CLI 入口显式调用 `Settings::load()`（或新增 `bootstrapForCli()`），避免隐式依赖；
3. 确认设置加载不会覆盖测试注入的配置；
4. 为 Worker 增加启动日志（不含密钥）：provider、模型、AI 是否启用；
5. 保持 Web 行为不变。

**影响文件**
- `app/bootstrap.php`
- `app/helpers.php`
- `bin/ai-workflow-worker.php`
- 视需要：`app/Core/Settings.php`
- `tests/run.php`

**测试用例**
1. `v2.5 A8 CLI Worker 能读取平台 AI 设置`
   - 在测试库写入 `platform_settings` AI 配置；
   - 以 CLI 运行 worker（单次/--once），断言使用的 provider/model 与设置一致（通过日志或 mock 请求头断言）。
2. `v2.5 A8 Web 配置读取行为不变`
3. `v2.5 A8 无设置时使用 .env 默认值`

**验收标准**
- Worker 与 Web 使用同一配置源；
- 无密钥日志；
- 现有 worker 测试全绿。

---

## 8. Batch 4a · 机构、支付、移交、日历、通知（A15–A19）

### A15 机构“暂停”写入非法枚举值

**级别**：P1 ｜ **规模**：S（推荐方案）

**根因**
`InstitutionService::updateStatus()` 接受 `suspended`，但 `institutions.status` ENUM 仅 `active/disabled`。

**方案选择**
- **推荐：新增迁移扩展枚举** `ENUM('active','disabled','suspended')`，保留“暂停”与“停用”语义差异；
- 备选：服务层将 `suspended` 映射为 `disabled`，但会丢失产品语义，且 UI 文案需同步。

**修复设计（推荐）**
1. 新迁移：`ALTER TABLE institutions MODIFY status ENUM('active','disabled','suspended') NOT NULL DEFAULT 'active'`；
2. 同步 `database/schema.sql`；
3. 机构列表/详情/筛选支持 suspended 徽标；
4. 权限：仅平台管理员可切换；
5. 审计记录 from/to。

**影响文件**
- 新迁移文件 `database/migrations/20261210_001_institution_status_suspended.php`
- `database/schema.sql`
- `app/Services/InstitutionService.php`（如校验/展示）
- 机构管理视图
- `tests/run.php`

**测试用例**
1. `v2.5 A15 管理员可将机构置为 suspended 并读回`
2. `v2.5 A15 非法状态被拒绝`
3. `v2.5 A15 非平台管理员无权操作`
4. `v2.5 A15 迁移后历史数据仍为 active/disabled`

**验收标准**
- 写入不报错/不截断；
- 页面正确显示暂停；
- 迁移可重复执行（幂等）并有回滚说明。

---

### A16 服务申请支付成功写入非法状态

**级别**：P1 ｜ **规模**：M

**根因**
`PaymentGatewayService::markPaid()` 写 `service_requests.status='confirmed'`，ENUM 为 `new/contacted/closed`；`BillingController::checkout` 无 service_request 分支。

**修复设计**
1. 支付成功后将服务申请置为 `closed`（成交关闭），写 `handled_at`，`handled_by` 可空；
2. `BillingController::checkout` 增加 `biz_type=service_request`：
   - 校验申请属于当前用户/纪念馆且状态为 `new`；
   - 金额从配置/服务定价读取，禁止客户端传金额；
   - 创建 payment_transaction，demo 流程可核销；
3. 重复支付幂等：同一 biz 已支付则拒绝/返回已支付；
4. 审计记录 biz_type/biz_id/金额；
5. 真实支付仍受 A9 边界约束，不在本项实现。

**影响文件**
- `app/Services/PaymentGatewayService.php`
- `app/Controllers/BillingController.php`
- `app/Services/ServiceRequestService.php`（如存在）
- `app/Views/billing/checkout.php`
- `tests/run.php`

**测试用例**
1. `v2.5 A16 服务申请 demo 支付成功后状态为 closed`
2. `v2.5 A16 非本人服务申请不可下单`
3. `v2.5 A16 重复支付被拒绝/幂等`
4. `v2.5 A16 非法 biz_type/biz_id 返回 404/422`

**验收标准**
- 无非法枚举写入；
- 支付与业务状态一致；
- 金额不可被客户端篡改。

---

### A17 馆主移交不更新机构代管状态与创建人

**级别**：P1 ｜ **规模**：M

**根因**
`StewardshipService::acceptTransfer()` 只改成员角色与 transfer 状态，不更新 `institution_memorials.handover_status`，也不更新 `memorials.created_by`。

**修复设计**
1. 事务内：
   - 更新 `memorial_members` 角色（已有）；
   - 更新 `memorials.created_by = 新馆主`（若业务上 created_by 表示当前负责人；如不是，改为明确的 owner 字段，先核对语义）；
   - 若存在 `institution_memorials` 关联且 `handover_status='transfer_pending'`，置为 `handed_over`；
2. 通知：原馆主、新馆主、机构管理员各一条；
3. 审计记录 transfer_id/from/to；
4. 非机构纪念馆不受影响。

**影响文件**
- `app/Services/StewardshipService.php`
- `app/Services/InstitutionService.php`（如需要）
- `app/Models/Memorial.php`（如 owner 语义）
- `tests/run.php`

**测试用例**
1. `v2.5 A17 机构纪念馆移交后 handover_status=handed_over`
2. `v2.5 A17 个人纪念馆移交不受机构字段影响`
3. `v2.5 A17 原馆主降级、新馆主唯一`
4. `v2.5 A17 过期/错账号 token 仍失败`

**验收标准**
- 机构后台不再显示“移交中”；
- 创建人/负责人语义一致；
- 通知与审计完整。

---

### A18 日历订阅先截断后过滤导致家庭日历为空

**级别**：P1 ｜ **规模**：S

**根因**
`AnniversaryReminderService::upcomingForUser()` 末尾固定 `array_slice($events, 0, 12)`；`CalendarSubscriptionService::renderIcsByToken()` 先取 12 条再按 family 过滤。

**修复设计**
1. `upcomingForUser(int $userId, int $days = 365, ?int $limit = 12)`：
   - 仪表盘默认 12；
   - ICS 传 `limit=null` 或足够大；
2. 或在 `renderIcsByToken()` 内先按 family 过滤，再截断；
3. 设置上限防止超大响应（如 500 条）并分页/截断时保留说明；
4. 保持事件排序与去重。

**影响文件**
- `app/Services/AnniversaryReminderService.php`
- `app/Services/CalendarSubscriptionService.php`
- 调用方（Dashboard/Controller）
- `tests/run.php`

**测试用例**
1. `v2.5 A18 家庭 ICS 包含该家庭 20 条纪念日`
2. `v2.5 A18 仪表盘仍只显示 12 条`
3. `v2.5 A18 其它家庭事件不混入`
4. `v2.5 A18 传统节日按现有口径保留`

**验收标准**
- 家庭订阅非空且完整；
- 响应大小受控；
- 原有提醒测试全绿。

---

### A19 通知中心混入非站内/失败通知且不显示链接

**级别**：P1 ｜ **规模**：M

**根因**
`NotificationService::forUser()`/`unreadCount()` 未过滤 `channel='in_app'` 与 `status`；`notification/index.php` 未渲染 `link`。

**修复设计**
1. 列表/未读数统一条件：
   - `channel='in_app'`；
   - `status='sent'`（关闭站内通知产生的 failed 不展示）；
2. 视图渲染安全链接：
   - 仅允许站内相对路径（以 `/` 开头且不含 `//`、`javascript:`）；
   - 整卡可点击或“查看详情”按钮；
3. 已读/全部已读逻辑保持；
4. 空状态、分页保持。

**影响文件**
- `app/Services/NotificationService.php`
- `app/Views/notification/index.php`
- `tests/run.php`

**测试用例**
1. `v2.5 A19 列表只含站内且发送成功的通知`
   - 造 in_app/sent、in_app/failed、email/sent 三类，断言只显示第一类。
2. `v2.5 A19 未读数与列表一致`
3. `v2.5 A19 通知链接被渲染且非法链接被过滤`
4. `v2.5 A19 标记已读后未读数减少`

**验收标准**
- 通知中心无噪声；
- 链接可用且无 XSS；
- 原有通知测试全绿。

---

## 9. Batch 4b · AI 重试、邀请、标注、合并、双人共审、小程序（A20–A26）

### A20 失败工作流无法重试

**级别**：P1 ｜ **规模**：M

**根因**
`claimOneById()`/领取逻辑要求 `retry_count < max_retries`；`failStep()` 已把 retry_count 递增到上限；无重置入口。

**修复设计**
1. 新增 `AiWorkflowService::retry(array $user, int $workflowId)`：
   - 仅工作流所属者可操作，且状态为 `failed`；
   - 事务内重置 `retry_count=0`、`status='queued'`、`failure_class=null`、`run_after=NOW()`、清锁；
   - 写审计与重试次数历史（可复用现有日志表）；
2. Web 失败卡片增加“重新执行”按钮（仅 failed 且达到重试上限时显示）；
3. Worker 领取逻辑不变；
4. 防止并发重复点击：使用 `status='failed'` 条件更新，受影响行数为 0 时提示已处理。

**影响文件**
- `app/Services/AiWorkflowService.php`
- `app/Controllers/AiController.php` / 管理端
- `app/Views/ai/index.php`
- `app/routes.php`
- `tests/run.php`

**测试用例**
1. `v2.5 A20 失败工作流可重置并重新领取`
   - 造 failed + retry_count=max；调用 retry；断言 queued、retry_count=0；`claimOneById` 返回行。
2. `v2.5 A20 非所属用户不能重试`
3. `v2.5 A20 重复点击/已重置状态幂等`
4. `v2.5 A20 重试后 mock 执行成功`

**验收标准**
- 失败任务可恢复；
- 不破坏正在执行的任务；
- 审计可追溯。

---

### A21 邀请文案称邮箱可选，实现强制邮箱且限同邮箱账号

**级别**：P1 ｜ **规模**：M

**根因**
`app/Views/manage/members.php` 文案“受邀邮箱（可选）/平台不发邮件”；`FamilyService::invite()` 强制合法 email；`acceptInvitation()` 要求登录邮箱与邀请邮箱完全一致。非邮箱账号/微信用户无法通过链接加入。

**方案选择（推荐：让实现匹配文案）**
- 推荐：支持“无邮箱链接邀请”，邮箱作为可选备注；
- 备选：保留强制邮箱，修正文案为“邮箱必填且须与登录邮箱一致”。备选改动小，但不解决微信用户加入问题，与路线图 v2.6 通用邀请重复。

**修复设计（推荐）**
1. 迁移：`family_invitations.email` 改为 `NULL` 允许；
2. `invite()`：email 为空时存 NULL；非空时仍校验格式并做“已是成员”检查；
3. `acceptInvitation()`：
   - 邀请 email 为 NULL：任何已登录且非成员用户可接受；
   - 邀请 email 非空：仍要求登录邮箱一致（防止链接被转发滥用）；
4. 管理页文案改为“邮箱可选；填写后仅该邮箱账号可接受”；
5. 邀请列表显示“链接邀请/指定邮箱”；
6. 速率限制与过期/撤销逻辑不变。

**影响文件**
- 新迁移 `database/migrations/20261210_002_family_invitation_optional_email.php`
- `database/schema.sql`
- `app/Services/FamilyService.php`
- `app/Views/manage/members.php`
- `app/Controllers/Manage/FamilyMemberController.php`（如存在）
- `tests/run.php`

**测试用例**
1. `v2.5 A21 无邮箱邀请任何登录用户可接受`
2. `v2.5 A21 指定邮箱邀请仅该邮箱可接受`
3. `v2.5 A21 已是成员不可重复加入`
4. `v2.5 A21 过期/撤销链接仍失败`
5. `v2.5 A21 文案与实际行为一致`

**验收标准**
- 微信/无邮箱用户可通过链接加入；
- 指定邮箱邀请未被放宽；
- 无重复成员。

---

### A22 图片未加载完成时照片标注永久失效

**级别**：P1 ｜ **规模**：S

**根因**
`public/assets/js/photo-tags.js`（约 6）`if (!form || !img.complete || !img.naturalWidth) return;` 无 load 回调。

**修复设计**
1. 抽出 `init(img, form)`；
2. 若 `img.complete && img.naturalWidth > 0` 立即初始化；
3. 否则监听 `load` 一次；`error` 时给出可见提示；
4. 使用 `{ once: true }` 防重复绑定；
5. 不改变坐标计算与提交格式。

**影响文件**
- `public/assets/js/photo-tags.js`
- 视需要：档案详情视图（提示文案）
- 手工浏览器验证记录

**测试用例**
1. `v2.5 A22 图片延迟加载后仍可标注`
   - 浏览器 Network 限速/缓存禁用，图片加载完成后拖拽标注并提交成功；
2. `v2.5 A22 图片加载失败有提示`
3. `v2.5 A22 已加载图片行为不变`

**验收标准**
- 首屏图片未完成时不再永久失效；
- 标注坐标与保存值正确；
- 无 JS 控制台错误。

> 无前端自动化测试框架，本项以浏览器手工验证为准，必须在交付报告附操作步骤与结果。

---

### A23 人物合并遗漏多张关联表

**级别**：P1 ｜ **规模**：L

**根因**
`GenealogyService::mergePersons()` 仅迁移 person_memorial_links、person_branch_members、person_relationships；遗漏：
- `archive_person_links`（主键 archive_id+person_id）
- `archive_photo_tags`（person_id，可能有唯一键）
- `family_event_persons`（唯一 event_id+person_id）
- `memory_facts.person_id`
- `oral_history_sessions.interviewee_person_id`

**修复设计**
1. 在一个事务内按依赖顺序迁移：
   - 有唯一键的表：`UPDATE IGNORE` 迁到 primary → `DELETE` 残留 duplicate 行；
   - 无唯一键的表：直接 `UPDATE`；
   - 可空 FK（memory_facts/oral_history_sessions）：`UPDATE`；
2. 逐表核对唯一键与级联规则，避免 `UPDATE` 触发唯一冲突；
3. 迁移后校验 primary 关联数量 ≥ 合并前两人生效关联数；
4. 合并日志保留；
5. 失败整体回滚；
6. 不迁移 JSON 内的历史 person_id（如 AI 输出），在文档中说明后续清理。

**影响文件**
- `app/Services/GenealogyService.php`
- 视需要：新迁移/索引（仅当查询需要）
- `tests/run.php`

**测试用例**
1. `v2.5 A23 合并后档案关联/照片标注/事件人物/事实/口述史全部指向 primary`
   - 为两人各造上述记录，执行合并；
   - 逐表断言 duplicate 记录为 0、primary 记录数正确。
2. `v2.5 A23 唯一键冲突不报错且不丢数据`
   - 两人关联同一档案/事件，合并后仅 1 条；
3. `v2.5 A23 合并后 duplicate 人物软删除且不可见`
4. `v2.5 A23 失败时事务回滚`

**验收标准**
- 无 FK 错误；
- 无数据丢失/重复；
- 合并后页面展示完整。

---

### A24 双人共审未拦截实际写路径

**级别**：P1 ｜ **规模**：L

**根因**
`DualApprovalService` 只有 propose/review/executeAction，`FamilyService::update()`、`updateRole()`、ArchiveService 等写路径未检查 `families.dual_approval_enabled`。

**修复设计**
1. 定义统一入口：
   - `DualApprovalService::requiresApproval(int $familyId, string $actionType): bool`
   - `DualApprovalService::assertOrPropose(...)` 或异常 `DualApprovalRequiredException`
2. 拦截范围严格对应 `ACTIONS`：
   - `family.privacy_change`：`FamilyService::update()` 中 privacy 变更；
   - `archive.archive`：档案归档/隐藏写路径；
   - `member.promote_owner`：角色提升为 owner 的写路径。
3. 行为：
   - 开关关闭：直接执行（现状）；
   - 开关开启：不直接写库，创建待审提案，返回“已提交共审”提示；
   - 审批通过：`executeAction` 执行真实写入；
   - 发起人不能审批自己的提案（已有约束，补测试）。
4. Web 表单在开启时显示“需另一位管理员批准”提示，避免用户误以为失败；
5. 提案 payload 必须由服务端从请求重新校验，不能直接信任客户端 JSON。

**影响文件**
- `app/Services/DualApprovalService.php`
- `app/Services/FamilyService.php`
- `app/Services/ArchiveService.php`
- 相关控制器与视图
- `tests/run.php`

**测试用例**
1. `v2.5 A24 开启共审后修改家族隐私不会立即生效`
   - POST 修改 → 家族 privacy 不变，生成 pending 提案。
2. `v2.5 A24 第二位管理员批准后生效`
3. `v2.5 A24 发起人不能自批`
4. `v2.5 A24 关闭共审后直接生效`
5. `v2.5 A24 档案归档同样受控`

**验收标准**
- 开关真实生效；
- 无绕过路径（至少覆盖 ACTIONS 三项）；
- 审批记录完整。

---

### A25 提升负责人产生多个 owner 且 owner_user_id 不更新

**级别**：P1 ｜ **规模**：M

**根因**
`DualApprovalService::executeAction('member.promote_owner')` 只把目标设为 owner；`families.owner_user_id` 仅在创建时写入；原 owner 未降级。

**修复设计**
1. 事务内锁定 `families` 行（`FOR UPDATE`）；
2. 校验目标为 active 成员；
3. 原 owner 降为 `admin`（或产品约定的次高角色）；
4. 目标升为 `owner`；
5. 更新 `families.owner_user_id = 目标用户`；
6. 校验全家族 owner 数恰为 1；
7. 清 Policy 缓存、写审计、通知双方；
8. `FamilyService::updateRole()` 当前允许把普通成员直接改为 `owner`（仅禁止改现有 owner 和自己）；必须新增显式拒绝：`role='owner'` 只能通过 `member.promote_owner` 共审流程，不能由该接口直接写入。

**影响文件**
- `app/Services/DualApprovalService.php`
- `app/Services/FamilyService.php`
- 视需要：`app/Core/Policy.php`（缓存清理）
- `tests/run.php`

**测试用例**
1. `v2.5 A25 提升后 owner_user_id 更新且仅一个 owner`
2. `v2.5 A25 原 owner 降为 admin`
3. `v2.5 A25 目标非成员/非 active 被拒绝`
4. `v2.5 A25 直接 updateRole 提升 owner 被拒绝`
5. `v2.5 A25 事务失败不留半状态`

**验收标准**
- 家族始终单 owner；
- 权限立即生效；
- 审计/通知完整。

---

### A26 小程序 API 函数覆盖、配置键错误、WXML 语法错误、字段缺失

**级别**：P1 ｜ **规模**：M

**根因**
- `miniprogram/utils/api.js`：`listMembers(memorialId)` 与 `listMembers(id)` 同名，后者覆盖前者；导出均指向后者。
- `miniprogram/pages/voice-note/record.js` 使用 `config.apiBaseUrl`，但 `miniprogram/config.js` 只有 `BASE_URL`/`API_PREFIX`。
- `families/detail.wxml` 与 `persons/list.wxml` 的 `{{ ... || '?'}` 缺 `}`。
- `FamilyV2Controller::personData()` 白名单漏 `is_deceased`。

**修复设计**
1. `api.js`：
   - 纪念馆成员命名为 `listMemorialMembers`；
   - 家族成员命名为 `listFamilyMembers`；
   - 更新所有调用点（`pages/manage/members.js` 等）与导出；
   - 保留旧别名时需确认无覆盖，建议不保留以免再次混淆。
2. `record.js`：改用统一请求层（`utils/request.js`）或 `config.BASE_URL + config.API_PREFIX`，禁止硬编码；
3. WXML：补全 `}}`，逐页检查同类表达式；
4. `personData()`：加入 `is_deceased`（按输入类型布尔/整型转换），并确认创建/更新服务接受该字段；
5. 用微信开发者工具编译 + 真机/模拟器走查。

**影响文件**
- `miniprogram/utils/api.js`
- `miniprogram/pages/manage/members.js`
- `miniprogram/pages/voice-note/record.js`
- `miniprogram/pages/families/detail.wxml`
- `miniprogram/pages/persons/list.wxml`
- `app/Api/Controllers/FamilyV2Controller.php`
- `tests/run.php`（API 字段）

**测试用例**
1. `v2.5 A26 纪念馆成员与家族成员接口互不覆盖`
   - 静态检查导出名唯一；调用两个接口返回不同数据结构。
2. `v2.5 A26 语音附注请求地址正确`
   - 开发者工具 Network 断言 URL 为 `BASE_URL + /api/v1/...`，无 `undefined`。
3. `v2.5 A26 人物列表/详情 WXML 编译通过`
4. `v2.5 A26 API 创建人物可保存 is_deceased`
   - 断言 DB 值正确，详情返回该字段。

**验收标准**
- 小程序可编译、无 undefined 请求；
- 两个成员列表功能均可用；
- is_deceased 正确落库并展示。

---

## 10. Batch 5 · P2 体验与一致性（A27–A31）

### A27 打印/导出读取不存在的 event_year

- 根因：`app/Views/memorial/print.php:74`、`app/Services/OfflineExportService.php:330` 使用 `$ev['event_year']`，实际列为 `year_label`。
- 修复：统一使用 `year_label`，保留 `event_date` 优先；对历史数据做 `?? ''` 兼容。
- 影响：上述两文件。
- 测试：含 `year_label` 的事件在打印页/导出 HTML 中正确显示；无 undefined key 警告。
- 验收：打印与导出日期一致。

### A28 祭奠记录视图使用未传入的 $totals

- 根因：`app/Views/memorial/tributes.php:14` 使用 `$totals`，控制器未传。
- 修复：控制器计算并传入 `$totals`、`$counts`；或在视图用 `$counts` 求和并保证初始化。
- 影响：`app/Controllers/MemorialController.php`（tributes 方法）、视图。
- 测试：有记录/无记录两种场景页面 200，显示“共 N 次”正确；无 warning。
- 验收：空状态不报错。

### A29 存储配额续费/降级计算错误

- 根因：`StorageQuotaService::applyPlan()` 从当前时间重算 `expires_at`；`GREATEST` 使降级无效。
- 修复：
  - 续费：`expires_at = max(now, 原 expires_at) + duration`；
  - 升级/降级：`quota_bytes = 新套餐值`（不再 GREATEST）；
  - 降级后 `used_bytes > quota` 不回删文件，只标记超额并在上传时拦截；
  - 记录变更前后配额与到期时间审计。
- 影响：`app/Services/StorageQuotaService.php`、账单/配额视图、测试。
- 测试：提前续费剩余天数不丢；升级/降级立即生效；降级超额不删数据；过期后续费从 now 起算。
- 验收：配额与到期时间符合套餐规则。

### A30 分片合并绕过配额复核与档案处理管线

- 根因：`ChunkUploadService::complete()` 合并后不复核配额；archive_file 分支直接 `Db::insert`，绕过 `Storage::storeArchiveUpload()`。
- 修复：
  1. 合并前/落盘前按目标 owner 复核配额（`StorageQuotaService::assertCanUpload` 或现有方法）；
  2. archive_file 分支统一走 `Storage::storeArchiveUpload()`（或抽取其处理管线），保留 EXIF、备份、处理记录、版本、SHA 校验；
  3. 失败清理临时文件，不留下半成品；
  4. 并发上传的配额竞争需在事务/锁内复核。
- 影响：`app/Services/ChunkUploadService.php`、`app/Core/Storage.php`、`app/Services/ArchiveService.php`、测试。
- 测试：超配额合并在落盘前失败；archive_file 合并后存在处理记录/版本/EXIF；并发两单不超配额；失败无残留。
- 验收：分片与普通上传产物一致。

### A31 账号设置校验失败重渲染丢变量

- 根因：`AccountController::updateProfile/updatePassword/requestData/renderTwofactor` 失败重渲染缺 `calendarSubscriptions/families/userQuota/wxIdentities` 等成功路径变量。
- 修复：抽取 `settingsViewData()` 统一构造视图数据，成功/失败共用；避免各分支漏字段。
- 影响：`app/Controllers/AccountController.php`、`app/Views/account/settings.php`、测试。
- 测试：四类操作提交非法值 → 200 且页面各区块仍渲染（日历订阅、家族、配额、微信绑定）；错误提示可见。
- 验收：失败页与成功页结构一致，无空区块/警告。

---

## 11. 迁移与回滚策略

### 11.1 新增迁移清单（预计）

| 迁移 | 用途 | 批次 |
|---|---|---|
| `20261210_001_institution_status_suspended.php` | institutions.status 增加 suspended | 4a |
| `20261210_002_family_invitation_optional_email.php` | family_invitations.email 允许 NULL | 4b |
| 其他 | 仅当 A11/A23 的 `EXPLAIN` 证明需要索引时新增，禁止预防性加索引 | 2/4b |

### 11.2 原则

- 只做加法：加枚举值、放宽 NULL、必要索引；
- 不删列、不改语义、不重置数据；
- 迁移必须幂等（`IF NOT EXISTS` / 先查 information_schema）；
- 同步更新 `database/schema.sql` 快照（如项目约定）；
- 每个迁移附回滚 SQL 注释：
  - 枚举回滚前先把 `suspended` 转为 `disabled`；
  - email 回滚前先补齐 NULL 值或确认无 NULL；
- 迁移在 `jidian_test` 空库与 demo 数据上各验证一次；
- 生产迁移需另行审批，本任务书不授权。

### 11.3 回滚验证

- `install --fresh --demo` + `migrate-v2` 连续执行两次不报错；
- 回滚 SQL 在测试库演练一次并记录结果。

---

## 12. 风险与依赖

| 风险 | 影响 | 应对 |
|---|---|---|
| 审计行号漂移 | 改错位置 | 每项实施前重新定位并先写失败测试 |
| A5 输入契约涉及多入口 | 改动面扩散 | 先定契约与权限矩阵，再改 UI/Worker |
| A11 私密口径不统一 | 隐私二次泄露 | 以 `Message::privateForViewer` 为准，Web/API 共用查询 |
| A23 合并涉及多表唯一键 | 数据冲突/丢失 | 事务 + UPDATE IGNORE + 残留清理 + 逐表断言 |
| A24 双人共审拦截范围扩大 | 误伤正常操作 | 严格限定 ACTIONS 三项，开关关闭保持原行为 |
| A21 放宽邮箱邀请 | 链接被转发滥用 | 指定邮箱仍强校验；无邮箱邀请依赖登录+非成员+过期 |
| A9 真实支付 | 合规/资金风险 | v2.5 只做边界与提示，不宣称可收款 |
| 小程序无法自动化 | 回归不足 | 开发者工具编译 + 手工走查并记录 |
| 本地 WX 凭据为空 | 基线噪声 | Batch 0 固定 dummy 值 |

### 12.1 外部依赖

- A4/A5/A6/A8 需要可用 mock AI/OCR/ASR 服务；优先复用 `tests/Support/MockRespServer.php`，不足则扩展本地 mock。
- A9 真实支付需要商户号、证书、回调域名，当前不具备；不得伪造成功。
- A22/A26 需要浏览器/微信开发者工具，无法用 PHP 测试替代的部分必须明确标注“手工验证”。

---

## 13. 每批交付物

每批完成后提交一份交接记录（可追加到本文件或单独 `BATCH_REPORT.md`），包含：

1. 实际修改文件清单；
2. 每项对应测试名称与结果；
3. 全量测试命令、退出码、通过/失败数；
4. PHPStan 结果；
5. 未解决问题与原因；
6. `git diff --check` 结果；
7. 是否产生迁移、如何回滚；
8. 明确声明未 commit/push/tag/release。

---

## 14. 建议执行顺序（最小风险路径）

1. **Batch 0**：修测试基建，拿到 391/391 干净基线。
2. **Batch 1**：A1 → A2 → A3，每项独立测试，三项一起验收。
3. **Batch 2**：A11（隐私优先）→ A12 → A13 → A10 → A14。
4. **Batch 3**：A4 → A5 → A6 → A7 → A8。
5. **Batch 4a**：A15 → A16 → A17 → A18 → A19。
6. **Batch 4b**：A25 → A24 → A23 → A20 → A21 → A22 → A26。
7. **Batch 5**：A27 → A28 → A29 → A30 → A31。

> 每个箭头表示“前一项测试通过后再开始下一项”，避免缺陷叠加导致定位困难。

---

## 15. 待确认的产品决策

实施前需确认以下口径（未确认则按推荐值执行并记录）：

1. **A11 私密寄语**：推荐“馆主/管理员全部可见；普通成员仅自己；访客不可见”。
2. **A15 机构暂停**：推荐新增 `suspended` 枚举；备选映射 `disabled`。
3. **A16 服务申请支付成功状态**：推荐 `closed`。
4. **A21 邀请邮箱**：推荐“可选邮箱”；备选“必填并修正文案”。
5. **A17 `memorials.created_by` 语义**：需确认是否代表当前负责人；若否，改用专门 owner 字段，避免误改。
6. **A24 双人共审交互**：推荐“开启时提交提案并提示”，不直接报错。

---

## 16. 与既有文档的关系

- 本任务书是 `docs/development/v2.4.0-product-audit/` 的执行层拆解；
- 根 `PRODUCT_ROADMAP.md` 是长期战略版，审计目录内 `PRODUCT_ROADMAP.md` 是 v2.5–v2.7 战术版，二者同名易混淆；
- 建议后续（另行授权）将战术路线图重命名为 `V2_ROADMAP.md`，并在根 `AGENTS.md` 增加引用；
- 本任务书不修改上述文档，仅新增自身。

---

## 17. 声明

- 本文档编写过程中**未修改任何业务代码、测试、迁移、配置或依赖**；
- 未执行 `git add`/`commit`/`push`/`tag`/`release`；
- 所有“当前实现”描述均来自 2026-12-09 仓库静态复核与既有测试结果；
- 任何实施结果必须重新以真实测试证据为准，不得引用本文档当作“已完成”。
