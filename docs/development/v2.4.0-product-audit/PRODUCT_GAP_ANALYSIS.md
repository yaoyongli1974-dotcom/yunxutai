# 云叙台 v2.4.0 产品功能缺口分析（PRODUCT_GAP_ANALYSIS）

基线：`main` @ `3523987`。以下每条均来自源码核查；行号以审查时为准，修复前应重新定位。
说明：本轮**未修改业务代码**，也未通过运行复现这些缺陷（审查为静态源码阅读）。标注"未运行复现"的条目，建议修复前先写回归测试确认。

## A. 阻断级缺陷与隐私问题（P0/P1）

| # | 优先级 | 位置 | 问题 | 影响 |
|---|---|---|---|---|
| A1 | P0 | `MemoryCollectionService::review()` ~454-455 | 选"收录为留言"时向 `messages` 写不存在的列 `moderated_by/moderated_at`（表列为 `audited_by/audited_at`） | 该操作必报 SQL 错误；测试只覆盖默认 `publish_as=article` |
| A2 | P0 | `ArchiveService::getVisible()`/`listForFamily()` + `requestDelete()` | `delete_requested` 被状态过滤排除 | 提交删除后跳转 404；管理员无审批入口 |
| A3 | P0 | `Views/archive/show.php` ~140 + `ArchiveService::normalize()` | 编辑表单缺 `archive_type/event_date/location/source_*/status` | 每次 Web 保存重置类型并清空日期/地点/来源 |
| A4 | P0 | `ProcessingClient::recognize()`（~142-159、~254） | 响应体被 `CURLOPT_WRITEFUNCTION` 丢弃；存储根路径 `dirname(__DIR__,2)` 指向 `app/storage` | 真实 OCR/ASR 无法成功 |
| A5 | P0 | `AiWorkflowService::run()` / Web 表单 / `VoiceNoteService::create()` | OCR/ASR 无 `file_id` 入口；语音附注传 `audio_path` 被忽略；结果不写 `oral_history_segments` | AI 识别链路无法启动 |
| A6 | P0 | `AiWorkflowService::addFactCandidate()` | `app/` 内无调用者 | 候选事实面板恒空，审核/入轴不可达 |
| A7 | P0 | `FamilyQaService.php` ~101 | `AiClientFactory::makeFor('text')` 在 try 外；默认 `AI_ENABLED=false` 下抛异常 | 问答页面/接口 500 |
| A8 | P0 | `bin/ai-workflow-worker.php` | 不调用 `Settings::load()`；`config()` 在 CLI 不加载 DB 设置 | 后台 AI 配置对 Worker 无效 |
| A9 | P0 | `PaymentGatewayService` / `Views/billing/checkout.php` | 微信/支付宝配置无读取，非 demo 仅文字 | 生产无法收款 |
| A10 | P0 | `MemorialController::gallery()` ~84-87 | 只展示 `photo` | 视频/音频/PDF/征集语音公开页不可见 |
| A11 | P0 | `Api\Controllers\TributeController::messages()` ~88-95；`Message::forModeration()` ~105-111 | 未过滤 `visibility='public'` | 私密寄语对成员/协作者泄露 |
| A12 | P0 | `FamilyPersonController::show()` ~92 | 查询全站 active 纪念馆标题 | 他人私密馆标题泄露 |
| A13 | P0 | `FamilyTimelineService::events()` ~68-76；`FamilyAnnualChronicleService::build()`；`MigrationMapService::build()` | 成员视角不过滤 private；年记完全不按 privacy/is_deceased/verification 过滤 | 私密记录泄露；公开家族访客可读年记 |
| A14 | P1 | `Memorial::counts()` ~221-222 | `media.status='visible'`、`articles.status='visible'`（实际 `active`/`published`），key 与视图 `photos` 不一致 | 照片/文章数恒为 0 且有未定义索引 |
| A15 | P1 | `InstitutionService::updateStatus()` ~155 | 写 `'suspended'` 超出 `ENUM('active','disabled')` | 暂停机构失败/被截断 |
| A16 | P1 | `PaymentGatewayService::markPaid()` ~172 | 写 `service_requests.status='confirmed'`，枚举为 `new/contacted/closed`；且 `checkout()` 无该分支 | 服务订单无法在线支付 |
| A17 | P1 | `StewardshipService::acceptTransfer()` | 不更新 `institution_memorials.handover_status`、`memorials.created_by` | 机构移交卡在 `transfer_pending`；通知继续发原创建人 |
| A18 | P1 | `CalendarSubscriptionService::renderIcsByToken()` + `AnniversaryReminderService::upcomingForUser()` ~67 | 先 `array_slice(…,0,12)` 再按家族过滤 | 365 天日历最多 12 条，家族订阅可为空 |
| A19 | P1 | `NotificationService::forUser()/unreadCount()`；`Views/notification/index.php` | 未过滤 `channel='in_app'`/`status`；视图不渲染 `link` | 重复通知、幽灵未读、无法跳转 |
| A20 | P1 | `AiWorkflowService::claimOneById()`/`failStep()` | `failed` 工作流无重试入口 | Web"执行任务"对失败任务必败 |
| A21 | P1 | `Views/manage/members.php` ~28-35 vs `Manage\MemberController::invite()`/`InvitationController::accept()` | 文案与实现相反 | 用户困惑，链接分享失败 |
| A22 | P1 | `public/assets/js/photo-tags.js` ~6 | 无 `load` 回调即返回 | 拖拽标注常失效 |
| A23 | P1 | `GenealogyService::mergePersons()` | 仅迁 3 类关联 | 合并后档案/标注/事件/事实/口述断链 |
| A24 | P1 | `DualApprovalService` + `FamilyService::update/updateRole` | 开关开启后写路径无拦截 | 双人共审形同虚设 |
| A25 | P1 | `FamilyService::updateRole()`、`DualApprovalService::executeAction('member.promote_owner')` | 不更新 `families.owner_user_id`、不降级原 owner | 多 owner，原 owner 无法退出 |
| A26 | P1 | 小程序：`utils/api.js` 156/200 `listMembers` 重名；`voice-note/record.js:58` `config.apiBaseUrl`；`families/detail.wxml`、`persons/list.wxml` 缺 `}`；`FamilyV2Controller::personData()` 漏 `is_deceased` | 多处语法/契约错误 | 小程序相应功能不可用 |
| A27 | P2 | 打印/导出读 `event_year`（`Views/memorial/print.php` ~74、`OfflineExportService` ~330） | 实际列 `year_label` | 年份说明丢失 |
| A28 | P2 | `Views/memorial/tributes.php` ~14-15 | 使用未传入的 `$totals` | 统计不显示 |
| A29 | P2 | `StorageQuotaService::applyPlan()` ~133/141 | 续费覆盖到期日；`GREATEST` 使降级无效 | 续费吃亏、降级无效 |
| A30 | P2 | `ChunkUploadService::complete()` | 不复核配额；archive_file 绕过 `Storage::storeArchiveUpload()` | 并发超额；EXIF/备份/处理记录缺失 |
| A31 | P2 | `AccountController::updateProfile/updatePassword/requestData/renderTwofactor` | 校验失败重渲染缺 `calendarSubscriptions/families/userQuota/wxIdentities` | 页面区块变空 |

## B. 有页面/配置但缺真实业务逻辑
- 接任保管人：`memorial_stewards.inactivity_days` 无任何读取任务（纯备注）。
- 数据权利：`AccountController::requestData` 仅建工单，`Admin\DataRequestController::handle` 明示不删数据。
- 双人共审：见 A24。
- 生产支付：见 A9。
- `bgm_enabled`（展馆/追思会）入库但页面不判断。
- 文件资产治理：运行时上传不登记 `file_assets`，隔离 `--execute/--rollback` 仅 CLI。

## C. 有后端但缺前端入口
- `ExhibitionService::hideItem()`（含私密展品将阻止发布）
- `InstitutionService::setRole()`（无路由，也无 removeMember）
- `AiWorkflowService::correctSegment`/`exportSessionTranscript`（仅 API）
- 小程序已封装但未用：`claimMemorial`、`listPrivateLetters`、`createPrivateLetter`、`getMigrationMap`、`createCapsule`、`createHeirloom`、`inviteFamilyMember`
- 后端有路由、小程序未接入：`/api/v1/notifications/wechat/subscribe`、`/api/v1/calendar/subscriptions`

## D. 有数据字段但无完整流程
`messages.parent_id`；`family_persons.verification_status`（无核验通道）；`family_persons` 农历列；`families.avatar_file_id`/`family_persons.avatar_file_id`（零引用）；`exhibitions.owner_type='institution'`/`cover_archive_id`/`narration_note`；`archive_files.thumbnail_disk_path`；`payment_transactions.status` 的 `refunded/closed`；`time_capsules.memorial_id`；`family_branches.description`（创建时不写入）。

## E. 缺失的管理能力（CRUD 缺口）
- 删除/归档：纪念馆、家族、人物、档案文件、展品、章节、时间轴事件、留言、祭奠；档案恢复。
- 编辑：家族 slug/头像、关系类型、支系、时间轴事件、传家宝、展览基本信息、展品说明/排序、留言/祭奠。
- 版本：档案版本无对比/回滚。
- 批量：档案批量编辑/标签/删除、批量审核关系。
- 筛选/分页：档案列表仅 `?q=`，`ORDER BY id DESC LIMIT 100`；时间轴无筛选；检索无分页。
- 后台缺失域：家族、档案、展馆、`payment_transactions`、`storage_quotas`、公告/广播、趋势分析、用户详情/编辑、`ai_workflows` 管理。
- 审核盲区：`/admin/moderation` 不含 tributes、gathering 条目、`memory_submissions` 与 v2 内容。

## F. 重复建设与冗余
| 项 | 说明 |
|---|---|
| AI v1 与 v2 | 各有队列/Worker/重试/管理；生平文章、档案类产出能力重叠（`life_article`/`family_archive` vs `biography_draft`/`family_history_draft`、年记、世谱） |
| `media` 与 `archive_files` | 处理能力不对称（FFmpeg、S3、EXIF、版本、语音附注分别只在一侧） |
| `life_events` 与 `family_events` | 同一人物两套时间线 |
| 三套订单 | `payment_transactions` / `ai_orders` / `service_requests` |
| 自助导出与数据权利工单 | 账号页未引导自助 ZIP |
| 小程序 `createMessage` 与 `sendMessage` | 重复调用同一端点 |

## G. 前后端/口径不一致
- Web 与 API 的搜索收录口径（`allow_search_index`）不同。
- `EnhancementsV2Controller::privateLetters()` 用 `Policy::canModerate`，Web 用 `Policy::canManage`；`createPrivateLetter()` 未校验 `canPost`/`allow_guestbook`/限流。
- 家族关系提交：`Policy` 允许全角色，Web 表单被 `$canEdit` 隐藏。
- 文案：`memorial/show.php` ~387 称"匿名与否你说了算"，Web 不支持匿名留言；`admin/ai-services.php` 称"不接入支付"而 `manage/ai.php` 已接在线结算。
- `public/assets/js/app.js` ~64 的 `window.isSecurePage` 疑似应为 `isSecureContext`（未运行验证）。

## H. 体验与长期维护短板
- 通知、日历、导出对"长期使用"场景不友好（截断、重复、遗漏、无历史下载）。
- 展馆为文字清单，无图片、无访问统计与互动。
- 迁徙图仅识别约 114 个国内城市，未匹配地点不提示。
- 世系：无字辈/排行/世代字段，称谓 BFS 硬限 4 跳。
- 小程序整体处于只读/半残状态，核心页面缺导航入口。
- AI：无自动分类/标签建议（F0）、无视频内容提取（F0）；纪念短片实为 ffmpeg 幻灯片。
