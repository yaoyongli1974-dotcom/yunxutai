# 云叙台 v2.4.0 产品能力审计（PRODUCT_CAPABILITY_AUDIT）

## 0. 审计基线

| 项 | 值 |
|---|---|
| 仓库 | https://github.com/yaoyongli1974-dotcom/yunxutai |
| 分支 | `main`（跟踪 `origin/main`） |
| HEAD | `3523987fa1289823ff0b8370e75cd5792dc8d96d` |
| 版本 | `v2.4.0`（`app/bootstrap.php:6`、`config/config.php:52`、`.env.example:1`） |
| 工作区 | 审计开始时干净 |
| 迁移 | `database/migrations/` 共 58 个（`20261127_001` ~ `20261209_015` + `20261027_verification.sql`） |
| 测试基线 | PHPStan 0 错误；`bin/test.sh` 391 通过 / 0 失败（版本号改动前最后一次完整运行） |

**说明**：测试全绿 ≠ 功能无缺陷。下文多项 P0/P1 缺陷（见 `PRODUCT_GAP_ANALYSIS.md`）在测试通过的情况下仍然存在，因为测试只覆盖了默认路径或服务层。

**方法**：5 组只读源码审查（纪念馆/社区；家族/时间轴；档案/展馆；AI；商业化/机构/后台），以路由 → 控制器 → Service → 模型/迁移 → 视图/JS/小程序 → 测试 的调用链为证据。未依据 README 判断完成度。

**完成度定义**：F0 未实现；F1 仅占位/页面/接口定义，或生产不可用；F2 核心可用但流程不完整或有明显缺陷；F3 业务流程完整可用；F4 完整可用且有异常处理、管理能力与充分测试。（F4 不等同安全合规认证。）
**优先级**：P0 核心缺失/阻断；P1 重要闭环缺失；P2 体验/管理/协作；P3 高级扩展。

## 1. 产品全景能力地图

| 业务域 | 功能项数 | F0 | F1 | F2 | F3 | F4 | Web | API | 小程序 | 结论 |
|---|---|---|---|---|---|---|---|---|---|---|
| 1 纪念馆 | 14 | 0 | 0 | 4 | 7 | 3 | 强 | 中 | 弱（只读为主） | 底座扎实，但媒体展示、计数、私密寄语有实锤缺陷 |
| 2 家族与谱系 | 10 | 0 | 1 | 6 | 3 | 0 | 中强 | 中 | 极弱 | 展示与审核齐，编辑/删除/移交/生命周期缺口大 |
| 3 数字档案 | 8 | 0 | 0 | 5 | 3 | 0 | 中 | 弱 | 极弱 | 存在数据丢失与删除流程死链 |
| 4 历史与时间轴 | 7 | 0 | 0 | 4 | 3 | 0 | 中 | 中 | 只读 | 时间轴不可编辑，与纪念馆生平割裂 |
| 5 AI 工坊 | 14 | 2 | 3 | 3 | 5 | 0 | 中（旧链路强，新链路断） | 弱 | 极弱 | 两套并行，新链路真实能力基本不可用 |
| 6 数字展馆 | 5 | 2 | 0 | 1 | 2 | 0 | 中 | 弱 | 极弱 | 只有文字清单式展示，无统计无互动 |
| 7 社区协作 | 8 | 0 | 0 | 6 | 2 | 0 | 中 | 中 | 弱 | 通知、日历、成员邀请均有缺陷 |
| 8 商业化 | 6 | 1 | 3 | 2 | 0 | 0 | 中 | 弱 | 无 | 生产环境无法真实收款，无权益分层 |
| 9 机构 | 3 | 0 | 0 | 3 | 0 | 0 | 中 | 无 | 无 | 仅后台建档 + 轻量工作台 |
| 10 运营后台 | 13 | 1 | 0 | 3 | 5 | 3 | 强 | — | — | v1 管理强，v2 域（家族/档案/展馆/账单）无管理 |

> 注：计数基于 5 组审查报告的评级条目；同一条目跨域归属时以主域为准，仅用于定位成熟度，不作统计精度保证。

```mermaid
flowchart TD
  U[用户/账号] --> M[数字纪念馆]
  U --> F[家族空间与谱系]
  F --> A[数字档案馆]
  F --> T[家族时间轴/历史]
  A --> AI[AI 记忆工坊 v2]
  M --> AI1[馆内 AI 工作室 v1]
  A --> E[数字展馆]
  T --> E
  I[机构] -. 仅代建纪念馆 .-> M
  B[配额/套餐/订单] -. 仅存储字节门禁 .-> A
  B -.-> M
  M -. 单向: 家族人物页->纪念馆 .-> F
```

## 2. 全量功能矩阵

> 列：功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失 | 用户影响 | 优先级 | 依赖

### 域 1：纪念馆

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 纪念馆 | 公开目录/搜索 | 访客 | F3 | `Views/memorial/index.php`；MP `pages/memorials/list` | `HomeController::memorials`、`Memorial::publicPaginate`；`Api\MemorialController::index` | `memorials`,`deceased` | `tests/run.php` 公开页面 | Web 不查 `allow_search_index`，API 强制；MP 无搜索框；无筛选排序 | 同一馆 Web 可见、小程序不可见 | P2 | 无 |
| 纪念馆 | 主页与主题 | 访客/馆主 | F3 | `Views/memorial/show.php` | `MemorialController::show`、`Core\Theme` | `memorials.theme` | v240 测试 3&4 | `Memorial::counts()` 查错枚举且 key 不一致，照片/文章数恒 0；无家族/人物/档案反向入口 | 栏目数字错误 | P1 | 无 |
| 纪念馆 | 创建/资料/状态/设置 | 馆主 | F3 | `Views/manage/*` | `Manage\MemorialController`、`MemorialService` | `memorials`,`deceased`、迁移 `20261209_002` | 核验/草稿相关测试 | 无删除/归档；改 slug 无跳转；MP 仅可新建 | 无法清理或退出 | P1 | 无 |
| 纪念馆 | 身份核验 | 馆主/管理员 | F4 | `Views/manage/verification.php` | `Manage\VerificationController`、`VerificationSecurityService` | `memorial_verifications` | 多项 | 单次仅一个文件；MP 无入口 | 轻微 | P3 | 无 |
| 纪念馆 | 生平大事记 | 馆主 | F4 | `Views/manage/life.php` | `Manage\ContentController::life*` | `life_events` | 路由/演示数据 | 打印/离线包读错列 `event_year`（应 `year_label`）；与家族时间轴割裂 | 年份说明丢失 | P2 | 域4 |
| 纪念馆 | 纪念文章 | 馆主 | F4 | `Views/manage/articles.php` | `Manage\ContentController::article*` | `articles` | 批量审核、AI 草稿 | 仅纯文本；MP 只读 | 轻微 | P3 | 无 |
| 纪念馆 | 影像管理/批量/分片/转码 | 馆主 | F2 | `Views/manage/media.php`、`chunk-upload.js` | `Manage\ContentController::media*`、`ChunkUploadService`、`MediaProcessingService` | `media`、迁移 `20261209_012` | v240 测试 8、11 | `MemorialController::gallery()` 仅展示 `kind='photo'`，视频/音频/文档公开页不可见；`quality=mobile` 无处引用；`Media::delete()` 不删 S3 | 上传了看不到 | P0 | 存储/配额 |
| 纪念馆 | 祭奠 | 访客/成员 | F3 | `Views/memorial/tributes.php` | `TributeController::store` | `tributes` | 祭奠测试 | `tributes.php` 用未传变量 `$totals`；不可编辑/撤回；API 无列表 | 统计不显示 | P2 | 无 |
| 纪念馆 | 公开留言/私密寄语 | 成员/馆主 | F2 | `Views/memorial/messages.php` | `TributeController::message`、`Api\TributeController::messages`、`EnhancementsV2Controller::privateLetters` | `messages`（`parent_id` 死列） | 模块 A 测试 | API 对成员返回全部含私密；审核页对协作者暴露私密；无编辑/回复/点赞 | 隐私泄露 | P0 | Policy |
| 纪念馆 | 海报/打印纪念册 | 馆主 | F3 | `Views/memorial/poster.php`、`print.php` | `MemorialController::poster/printBook`、`Core\QrCode` | — | 新功能 3 | 依赖浏览器打印；`event_year` 同上 | 轻微 | P3 | 无 |
| 纪念馆 | 免注册记忆征集 | 亲友/馆主 | F2 | `Views/collect/form.php`、`manage/submissions.php` | `CollectController`、`MemoryCollectionService::review` | `memory_collect_links`,`memory_submissions` | 新功能 2、v240 5 | **`publish_as=message` 写不存在列 `moderated_by/at`，必 500**；待审照片无预览；入库语音无处播放 | 核心流程崩溃 | P0 | 媒体展示 |
| 纪念馆 | 线上追思会/大屏 | 馆主/亲友 | F3 | `Views/gathering/*`、`presentation.js` | `GatheringController`、`GatheringService` | `memorial_gatherings(_entries)` | 模块 A、v240 | `bgm_enabled` 被忽略；链接仅 flash 一次；无法删除条目 | 链接易丢失 | P2 | 无 |
| 纪念馆 | 离线 ZIP 导出 | 馆主 | F3 | `Views/manage/overview.php` | `StewardshipController::exportMemorial`、`OfflineExportService` | `export_packages` | 新功能 4 | 缺私密寄语、农历、追思会、投稿、成员；200MiB 静默丢文件；S3 文件缺失 | 备份不完整 | P1 | 存储 |
| 纪念馆 | 长期托付/馆主移交 | 馆主 | F2 | `Views/manage/members.php` | `StewardshipService` | `memorial_stewards`,`memorial_ownership_transfers` | 新功能 4、v240 9 | 移交可用但不更新 `created_by`；接任保管人无任何失活检测任务 | 继承为纯备注 | P1 | 定时任务 |

### 域 2：家族与谱系

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 家族 | 家族 CRUD | 家族管理员 | F2 | `Views/family/*` | `FamilyController`、`FamilyService` | `families` | 阶段 C 测试 | 无删除/解散/归档；头像字段未接线；MP 新建需手填 slug | 无法清理 | P1 | 无 |
| 家族 | 成员/邀请 | 管理员/亲属 | F2 | `Views/family/members.php` | `FamilyService::invite/acceptInvitation` | `family_members`,`family_invitations` | 邀请测试 | 只能按精确邮箱邀请且不发邮件；无通用邀请码；离开者无法重加入；升 owner 不更新 `families.owner_user_id`、不降级旧 owner | 拉新门槛高 | P1 | 邮件/微信 |
| 家族 | 双人共审 | 管理员 | F1 | `Views/family/approvals.php` | `DualApprovalService` | `family_dual_approvals` | v230 8&9&10 | 开关开启后写路径未拦截 | 误以为有保护 | P1 | 写路径 |
| 家族 | 离线 ZIP | 管理员 | F3 | `Views/family/show.php` | `OfflineExportService::exportFamilyZip` | `export_packages` | 新功能 4 | 缺支系、传家宝、胶囊、展馆、口述、语音附注等 | 备份不完整 | P2 | 无 |
| 家族 | 人物档案/关联纪念馆 | 编辑者 | F2 | `Views/family/persons/*` | `FamilyPersonController/Service` | `family_persons`,`person_memorial_links` | 人物测试 | 无删除；编辑页缺性别/出生地/逝世地；`is_deceased` 无法取消；无核验通道使“公开”永不生效；农历/头像字段无 UI；纪念馆下拉泄露全站馆标题 | 建档残缺、泄露 | P0 | 无 |
| 家族 | 重复人物合并 | 编辑者 | F2 | `persons/merge.php` | `GenealogyService::mergePersons` | `person_merge_log` | 合并测试 | 仅迁 3 类关联，漏档案/照片标注/事件/事实/口述 | 静默断链 | P1 | 无 |
| 家族 | 亲属关系/支系 | 成员/编辑者 | F2 | `Views/family/genealogy.php` | `GenealogyController/Service` | `person_relationships`,`family_branches`,`person_branch_members` | 关系/支系测试 | 关系不可编辑；审核缺“拒绝”；提交表单被 `$canEdit` 误隐藏；无反向去重；支系无编辑/删除/移除 | 改错只能撤销重来 | P1 | 无 |
| 家族 | 世系图/称谓 | 成员 | F2 | `genealogy.js` | `KinshipService::computeFromFocus` | — | 模块 C | 只读图；无字辈/排行/世代字段；BFS 硬限 4 跳 | 大家族世次错乱 | P1 | 数据模型 |
| 家族 | 《家族世谱》 | 成员 | F3 | `genealogy-book.php` | `GenealogyBookService::compile` | — | v240 6&7 | 受 4 跳限制；多支系人物重复；LIMIT 300 | 大谱错乱 | P2 | 同上 |
| 家族 | GEDCOM/CSV | 编辑者 | F3 | `family/transfer.php` | `GenealogyTransferService` | — | v230 4 | 无 CSV 导出；导入后需逐条审核 | 迁入耗时 | P2 | 无 |

### 域 3：数字档案

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 档案 | CRUD/版本 | 编辑者 | F2 | `archive/show.php` | `ArchiveController::update`、`ArchiveService::normalize` | `archives`,`archive_versions` | `tests/run.php:2266` | **编辑表单缺字段，保存时类型被重置、日期/地点/来源清空**；版本不可对比/回滚；无分页排序筛选/移动/批量 | 数据丢失 | P0 | 无 |
| 档案 | 文件上传/完整性 | 编辑者 | F3 | `batch-upload.js` | `ArchiveService::addFile` | `archive_files` | SHA-256/EXIF 测试 | 不同步 S3、不刷新配额；无单文件删除；无音视频/PDF 预览 | S3 模式不一致 | P1 | 存储 |
| 档案 | 分片上传 | 编辑者 | F2 | `chunk-upload.js` | `ChunkUploadService` | `chunk_upload_sessions` | 仅服务级 memorial_media | archive_file 绕过 EXIF/原图备份；无过期清理；/abort 未接线；`complete()` 不复核配额 | 磁盘泄露 | P1 | 清理任务 |
| 档案 | 标签/人物/照片标注 | 编辑者 | F2 | `photo-tags.js` | `ArchiveService::addPhotoTag` | `archive_tags`,`archive_photo_tags` | 标注测试 | JS 在图片未加载时直接 return；框不叠加显示；无移除/取消 | 标注不可靠 | P1 | 无 |
| 档案 | 语音附注 | 编辑者 | F3(Web)/F1(MP) | `voice-note.js`；MP `voice-note/record` | `VoiceNoteService` | `archive_voice_notes` | 模块 B | MP 页孤儿且 `config.apiBaseUrl` 未定义；无配额检查 | MP 不可用 | P1 | 无 |
| 档案 | 两步删除/导出 | 管理员 | F2 | `archive/show.php` | `ArchiveService::requestDelete` | `archive_cleanup_queue` | 删除测试 | `delete_requested` 被查询过滤导致 404，无审批 UI；无恢复；清理不删 S3 | 流程死链 | P0 | 无 |
| 档案 | 文件资产治理 | 管理员 | F2 | `admin/governance.php` | `FileAssetLifecycle` | `file_assets` | 治理测试 | 与运行时上传脱钩；隔离执行仅 CLI | 治理表为空 | P3 | 无 |
| 档案 | 纪念馆媒体 S3/FFmpeg | 馆主 | F3 | `manage/media.php` | `MediaController`、`ObjectStorage` | `media` | v240 | `Api\MediaController` 读本地盘，S3 下失效 | MP 看不到 | P1 | S3 |

### 域 4：历史与时间轴

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 时间轴 | 家族大事记 | 成员 | F2 | `timeline/index.php` | `FamilyTimelineService` | `family_events`,`family_event_persons` | 阶段 F | 无编辑/删除；无排序切换；无任何 Web 筛选；表单缺人物与结束日期；成员能看到 private 事件；`anniversariesToday()` SQL 恒假 | 私密失效 | P0 | 无 |
| 时间轴 | 迁徙足迹图 | 成员 | F2 | `migration-map.php` | `MigrationMapService::PLACES` | — | v230 2&3 | 硬编码约 114 个国内城市；未匹配地点不提示；不可点击；隐私口径偏松 | 地点丢失 | P2 | 数据模型 |
| 时间轴 | 年度年记 | 成员 | F2 | `chronicle.php` | `FamilyAnnualChronicleService::build` | 聚合读 | 模块 D | 不按 privacy 过滤，公开家族可泄露 | 隐私风险 | P0 | Policy |
| 时间轴 | 统一检索 | 成员 | F3 | `family/search.php` | `FamilySearchService` | LIKE 查询 | v230 | 无分页/高亮；`delete_requested` 仍出现并 404 | 轻微 | P2 | 无 |
| 时间轴 | 传家宝 | 成员 | F2(Web)/F1(MP) | `heirlooms.php` | `HeirloomService` | `family_heirlooms` | v230 5-7 | 无编辑；无直传照片 | 信息难更新 | P2 | 无 |
| 时间轴 | 时间胶囊 | 成员 | F2(Web)/F1(MP) | `capsules.php` | `TimeCapsuleService` | `time_capsules` | v230 5-7 | 无到期通知；解封靠打开页面触发 | 到期无人知 | P2 | 定时任务 |
| 时间轴 | 生平与家族时间轴协同 | 全体 | F0 | — | — | `life_events` vs `family_events` | — | 零同步 | 数据孤岛 | P1 | 域1/4 |

### 域 5：AI

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| AI | 老照片修复 | 馆主 | F3 | `manage/ai.php` | `AiStudioService::runPhoto` | `ai_jobs`,`media` | `tests/run.php:405` | 备注 `notes` 被丢弃；MP 无 | 轻微 | P3 | 无 |
| AI | 生平文章 | 馆主 | F3 | `manage/ai-job.php` | `AiStudioService::runArticle` | `articles` | `tests/run.php:426` | 无 MP | 轻微 | P3 | 无 |
| AI | 纪念短片 | 馆主 | F3 | 同上 | `AiStudioService::runVideo`、`MediaProcessingService` | `media` | `tests/run.php:462` | 实为 ffmpeg 幻灯片；字幕不入片；`ai.video.*` 未用 | 预期落差 | P3 | ffmpeg |
| AI | 纪念馆 HTML 档案 | 馆主 | F3 | 同上 | `AiStudioService::runArchive` | `media` | `tests/run.php:444` | 与 v2 档案/年记命名重叠 | 概念混乱 | P3 | 无 |
| AI | 工作流引擎 v2 | 管理员/编辑 | F2 | `ai/index.php`、`ai/show.php` | `AiWorkflowService`、`bin/ai-workflow-worker.php` | `ai_workflows*` | 并发/治理测试 | Worker 不调用 `Settings::load()`，后台 AI 设置不生效；失败工作流无法重试；审核步骤无路由 | 链路中断 | P0 | 配置加载 |
| AI | OCR | 编辑者 | F1 | `ai/index.php` | `ProcessingClient::recognize` | `ai_workflows` | 仅 mock | 表单不传 file_id；路径 `dirname(__DIR__,2)` 错；`CURLOPT_WRITEFUNCTION` 丢弃响应体 | 完全不可用 | P0 | 无 |
| AI | ASR/语音转写 | 编辑者 | F1 | `ai/index.php`、`archive/show.php` | `VoiceNoteService::create`、`AiWorkflowService::run` | `oral_history_*` | 仅创建校验 | file_id 缺失→422；语音附注只传 audio_path 被忽略；不写 `oral_history_segments`；同上 ProcessingClient 缺陷 | 完全不可用 | P0 | 同上 |
| AI | 人物/事件提取 | 编辑者 | F1 | `ai/show.php` | `AiWorkflowService::extractCandidates`（两条正则） | `memory_facts` | 仅直调 | `addFactCandidate()` 在 `app/` 无调用，候选事实面板恒空 | 链路中断 | P0 | 无 |
| AI | 传记/家族史草稿 | 编辑者 | F2 | `ai/show.php` | `AiWorkflowService::run` | `output_json` | 排队测试 | 只读文本；不能编辑/发布到文章/展馆 | 死胡同 | P1 | 发布通道 |
| AI | 口述历史 | 编辑者 | F2 | `ai/index.php` | `AiWorkflowService::*Oral*` | `oral_history_*` | 同意/回收测试 | Web 无编辑/驳回/导出/音频关联；Web 撤回同意不取消在途任务 | 校对困难 | P1 | 无 |
| AI | 家族史问答 | 成员 | F2 | `family/qa.php` | `FamilyQaService::ask` | 聚合读 | v240 | `AI_ENABLED=false`（默认）时 `makeFor('text')` 在 try 外抛异常→500；MP 无入口；无多轮 | 默认配置崩溃 | P0 | 无 |
| AI | 视频内容提取 | — | F0 | — | 仅 `extractVideoThumbnail` 取封面 | — | — | 未实现 | — | P3 | — |
| AI | 自动分类/标签建议 | — | F0 | — | — | — | — | 未实现 | — | P2 | OCR/事实 |

### 域 6：数字展馆

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 展馆 | 策展（展品/章节） | 编辑者 | F2 | `exhibition/show.php` | `ExhibitionService` | `exhibitions`,`exhibition_items` | `tests/run.php:2520` | `hideItem()` 无路由/UI，含私密展品无法发布；无排序/编辑/章节删除；仅文字标签，不渲染图片；Web 写死 `item_type=archive` | 展览不可看 | P1 | 档案 |
| 展馆 | 分享/口令/主题/轮播/TTS/BGM | 编辑者/访客 | F3 | `shared.php`、`presentation.js` | `ExhibitionController::*Share*` | `exhibitions.*` | v230 | `bgm_enabled` 被忽略；分享链接仅显示一次 | 轻微 | P2 | 无 |
| 展馆 | 访问统计/互动 | — | F0 | — | — | — | — | 无 | — | P2 | 展馆 |
| 展馆 | 机构展馆 | 机构 | F0 | — | `ExhibitionService::create` 写死 `owner_type='family'` | `exhibitions.owner_type` 字段仅存在 | — | 无 | — | P2 | 机构 |
| 展馆 | 传家宝/胶囊等文化功能 | 成员 | 见域 4 | | | | | | | | |

### 域 7：社区协作

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 协作 | 纪念馆成员/邀请 | 馆主 | F2 | `manage/members.php` | `Manage\MemberController`、`InvitationController` | `memorial_members`,`invitations` | 成员测试 | 页面文案与后端矛盾（后端强制邮箱并校验匹配）；MP 因 `listMembers` 重名覆盖请求错端点；MP 不能接受纪念馆邀请 | 邀请失败 | P1 | 无 |
| 协作 | 馆内审核 | 馆主/协作者 | F2 | `manage/moderation.php` | `Manage\ModerationController` | `messages`,`tributes` | 审核测试 | 协作者可见私密寄语；无批量；100 条上限 | 隐私 | P0 | Policy |
| 协作 | 家属申领 | 亲属 | F3 | `memorial/claim.php` | `ClaimController` | `claims` | claim 测试 | 无证明附件；结果不通知；仅授予 editor | 沟通缺失 | P2 | 通知 |
| 协作 | 举报 | 任何人 | F4 | `report/*` | `ReportController` | `reports` | 多项 | MP 须登录；单条祭奠无入口 | 轻微 | P3 | 无 |
| 协作 | 通知中心 | 用户 | F2 | `notification/index.php` | `NotificationService` | `notifications` | 阶段 F/G | 未按 `channel`/`status` 过滤，重复与幽灵未读；视图不渲染 link；MP 页孤儿 | 通知混乱 | P1 | 无 |
| 协作 | 忌日提醒 | 用户 | F3 | `account/dashboard.php` | `AnniversaryReminderService` | 农历列 | 新功能 1 | `array_slice(...,0,12)` 硬截断；依赖外部 cron | 提醒不全 | P1 | cron |
| 协作 | 日历订阅 | 用户 | F2 | `account/settings.php` | `CalendarSubscriptionService` | `calendar_subscriptions` | v240 1 | 受 12 条截断，按家族过滤可为空；API 无撤销 | 订阅残缺 | P1 | 同上 |
| 协作 | 账号与数据权利 | 用户 | F2 | `account/*` | `AccountController::requestData` | `data_requests` | TOTP 测试 | 删除/导出仅登记工单；校验失败重渲染缺变量 | 权利无法自助 | P1 | 导出/删除执行 |

### 域 8：商业化

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 商业 | 存储配额门禁 | 用户/家族 | F2 | `billing/index.php` | `StorageQuotaService::assertCanUpload` | `storage_quotas` | v240 10 | 语音附注/征集/AI 产出/转码文件未计入或未拦截；`complete()` 不复核 | 配额可绕过 | P1 | 无 |
| 商业 | 套餐 | 用户 | F1 | `billing/index.php` | `config quota.plans`、`applyPlan` | `storage_quotas` | v240 10 | 无功能分层；续费覆盖 `expires_at`；`GREATEST` 使降级无效 | 权益虚设 | P1 | 无 |
| 商业 | 支付网关/收银台 | 用户 | F1 | `billing/checkout.php` | `PaymentGatewayService`、`BillingController` | `payment_transactions` | demo + HMAC 回调 | 微信/支付宝配置键无任何读取；非 demo 仅文字；回调非官方协议 | 生产无法付款 | P0 | 商户资质 |
| 商业 | AI 收费订单 | 馆主/管理员 | F3 | `manage/ai.php` | `Admin\AiOrderController` | `ai_orders` | `tests/run.php:1847` | 无用户取消/失败退款；v2 无计费 | 轻微 | P2 | 支付 |
| 商业 | 专项服务报价 | 访客/用户 | F2 | `pages/services.php` | `PageController`、`Admin\ServiceController` | `service_requests` | `tests/run.php:499` | 无在线支付入口；`markPaid()` 写入非法枚举 `'confirmed'` | 流程断 | P1 | 支付 |
| 商业 | 退款/发票/对账/后台账单 | 管理员 | F0/F1 | — | `bin/order-reconcile.php` 仅对 `ai_orders` | `refunded`,`closed` 枚举无写入 | — | `payment_transactions` 无后台、无对账 | 财务不可控 | P1 | 支付 |

### 域 9：机构

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 机构 | 后台建档/成员/家族 | 管理员 | F2 | `admin/institutions.php` | `InstitutionService`、`Admin\InstitutionController` | `institutions` 等 | `tests/run.php:2779` | `updateStatus()` 写 `'suspended'` 超出 ENUM；无移除成员/改角色路由（`setRole()` 无入口）；无自助注册 | 暂停机构失败 | P1 | 无 |
| 机构 | 工作台与品牌页 | 机构成员 | F2 | `institution/*` | `InstitutionPortalController` | `institutions.brand_*` | v240 9 | 仅文本品牌；无成员/家族/档案/展馆管理与统计 | 能力薄 | P2 | 无 |
| 机构 | 代建与移交 | 机构成员 | F2 | `institution/dashboard.php` | `InstitutionService::initiateHandover` | `institution_memorials` | 仅测发起 | `acceptTransfer` 不更新 `handover_status`，永远 `transfer_pending`；过期无法重发 | 流程卡死 | P1 | 无 |

### 域 10：运营后台

| 功能域 | 功能 | 角色 | 完成度 | 前端 | 后端 | 数据 | 测试 | 缺失能力 | 用户影响 | 优先级 | 依赖 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 后台 | 概览统计 | 管理员 | F2 | `admin/dashboard.php` | `Stats::adminSummary` | 聚合 | `tests/run.php:213` | 仅 14 个总数；无 v2 指标/趋势 | 运营盲区 | P2 | 无 |
| 后台 | 纪念馆/核验/审核/举报/申领 | 管理员 | F3–F4 | `admin/*` | `Admin\*Controller` | 各表 | 多项 | 审核仅覆盖 messages/articles/media | 局部 | P3 | 无 |
| 后台 | 数据权利 | 管理员 | F2 | `admin/data-requests.php` | `DataRequestController` | `data_requests` | — | 不触发导出/删除 | 手工 | P1 | 导出 |
| 后台 | 用户管理 | 管理员 | F2 | `admin/users.php` | `UserController` | `users` | TOTP 测试 | 仅搜索/启停/重置 TOTP | 受限 | P2 | 无 |
| 后台 | AI 服务/设置/订单/任务 | 管理员 | F3 | `admin/ai-*.php` | `Admin\Ai*` | `ai_*`,`platform_settings` | 多项 | 不管理 `ai_workflows`；文案"不接入支付"过期 | 局部 | P2 | 无 |
| 后台 | 登录/邮件/短信设置 | 管理员 | F4 | `admin/auth-settings.php` | `AuthSettingsController` | `platform_settings` | `admin_auth_settings_test.php` | — | — | — | — |
| 后台 | 小程序/公众号设置 | 管理员 | F4 | `admin/wechat-settings.php` | `WechatSettingsController`、`WechatOfficialAccountService` | `platform_settings` | `admin_wechat_settings_test.php` | — | — | — | — |
| 后台 | 治理/监控 | 管理员 | F3 | `admin/governance.php` | `GovernanceController` | 多表 | 治理测试 | `alert_outbox`、`ai_workflows` 无列表/操作 | 局部 | P3 | 无 |
| 后台 | 审计日志 | 管理员 | F3 | `admin/logs.php` | `LogController` | `audit_logs` | 间接 | 无日期/动作筛选与导出 | 轻微 | P3 | 无 |
| 后台 | 家族/档案/展馆/账单/配额/公告管理 | 管理员 | F0 | — | — | — | — | 均无 | 无法运营 | P1 | 各域 |

## 3. 小程序对等性

Web 有而小程序**既无页面也无 API** 的能力占绝大多数：纪念馆资料编辑/发布、媒体上传、审核、征集、追思会、导出、移交、家族成员与邀请管理、关系提交与审核、时间轴新建、世谱、年记、档案文件、展馆策展、账号设置。
小程序**页面存在但损坏或不可达**：成员管理（`utils/api.js` 重复声明 `listMembers`）、语音附注（`config.apiBaseUrl` 未定义、无入口）、通知/家族列表/忌日/邀请页缺少导航入口、`families/detail.wxml` 与 `persons/list.wxml` 模板缺 `}`、`FamilyV2Controller::personData()` 漏 `is_deceased`。

> 以上状态均来自源码核查；"测试证据"列中"仅服务级"表示未覆盖 HTTP 路径。
