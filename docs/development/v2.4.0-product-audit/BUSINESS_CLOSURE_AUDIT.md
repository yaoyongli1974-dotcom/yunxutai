# 云叙台 v2.4.0 业务闭环审计（BUSINESS_CLOSURE_AUDIT）

基线：`main` @ `3523987`，v2.4.0。证据来自源码调用链（路由 → 控制器 → Service → 数据 → 视图），非 README。
闭环判定：✅ 已实现；⚠️ 有缺陷；❌ 缺失。

## 旅程 1：注册 → 创建纪念馆 → 上传资料 → 展示 → 邀请亲友 → 持续维护

| 步骤 | 状态 | 证据 / 问题 |
|---|---|---|
| 注册/登录（邮箱、手机、微信、公众号） | ✅ | `AuthController`、`PhoneAuthService`、`WechatQrLoginService`；后台可配（`AuthSettingsController`） |
| 创建纪念馆 | ✅ | `Manage\MemorialController::store`，新馆强制私密草稿 |
| 身份核验后公开 | ✅ | `Manage\VerificationController`、`Admin\VerificationController` |
| 上传照片 | ✅ | `Manage\ContentController::mediaStore`、批量/分片 |
| 上传视频/音频/文档并展示 | ❌ | `MemorialController::gallery()` 只保留 `kind==='photo'`；管理页也无播放器 |
| 栏目计数 | ⚠️ | `Memorial::counts()` 枚举值与 key 错误，照片/文章数恒为 0 |
| 邀请亲友 | ⚠️ | 后端强制邮箱并发信、接受时校验邮箱匹配；`manage/members.php` 文案却称邮箱可选、不发信 |
| 小程序端邀请/成员管理 | ❌ | `listMembers` 重名覆盖；`POST /api/v1/invitations/accept` 只处理家族邀请 |
| 访客互动（祭奠/留言） | ⚠️ | 可用；无编辑/撤回/回复（`messages.parent_id` 死列）；`tributes.php` 统计变量缺失 |
| 亲友征集投稿并入库 | ❌ | 选择"收录为留言"时 `MemoryCollectionService::review()` 写入不存在的 `moderated_by/at`，必 500；入库语音无处播放 |
| 私密寄语 | ⚠️ | `Api\TributeController::messages()` 对成员返回含私密；协作者审核页可见私密 |
| 持续维护（编辑/暂停/导出） | ⚠️ | 无删除/归档纪念馆；改 slug 无跳转；导出缺私密寄语/农历/追思会等 |

**结论**：创建→核验→发布的主干可用；媒体展示、征集入库与隐私三个环节存在阻断或泄露。

## 旅程 2：创建家族 → 邀请 → 人物关系 → 谱系 → 档案 → 家族历史 → 分享

| 步骤 | 状态 | 证据 / 问题 |
|---|---|---|
| 创建家族 | ✅ | `FamilyController::store` |
| 邀请成员 | ⚠️ | `FamilyService::invite` 仅精确邮箱、不发信；微信/手机登录用户邮箱不符则无法加入；离开者不能重新加入 |
| 人物建档 | ⚠️ | 无删除；编辑页缺性别/出生地/逝世地；`is_deceased` 勾选后无法取消；`verification_status` 无核验入口导致"公开"永不生效 |
| 关联纪念馆 | ⚠️ | 仅从家族人物页发起；纪念馆下拉查询全站 active 馆标题（`FamilyPersonController::show`） |
| 建立关系/支系 | ⚠️ | 只能提交/审核/撤销，不可编辑；普通成员提交表单被 `$canEdit` 隐藏；支系无编辑删除 |
| 谱系图/世谱 | ⚠️ | 只读；`KinshipService` BFS 硬限 4 跳；无字辈/排行 |
| 重复人物合并 | ⚠️ | `mergePersons()` 漏迁档案关联、照片标注、事件、事实、口述 |
| 家族档案 | ⚠️ | 见旅程 3 |
| 家族历史/时间轴 | ⚠️ | 无编辑；私密事件对成员可见；与纪念馆 `life_events` 割裂 |
| 分享 | ⚠️ | 仅展馆分享链接；年度年记不按隐私过滤 |
| 家族所有权移交/解散 | ❌ | 无路由；`updateRole` 升 owner 既不更新 `families.owner_user_id` 也不降级旧 owner |
| 小程序 | ❌ | 家族/人物/谱系/时间轴基本只读，且有语法错误与字段缺失 |

**结论**：能搭起一个小型家族并展示，但维护成本高（改错只能撤销重建），多项隐私口径与 Policy 不一致。

## 旅程 3：上传历史资料 → AI 识别 → 人工纠错 → 关联 → 专题 → 展馆

| 步骤 | 状态 | 证据 / 问题 |
|---|---|---|
| 上传档案 | ✅ | `ArchiveService::addFile`（SHA-256、EXIF 重编码、原图备份） |
| 编辑档案元数据 | ❌ | `archive/show.php` 编辑表单缺字段，`ArchiveService::normalize()` 保存时重置类型并清空日期/地点/来源 |
| OCR | ❌ | Web 表单不传 `file_id`；`ProcessingClient` 存储根路径错（`dirname(__DIR__,2)`）；`CURLOPT_WRITEFUNCTION` 丢弃响应体 |
| ASR | ❌ | 同上；语音附注只传 `audio_path`，`AiWorkflowService::run()` 只认 `file_id`；结果不写 `oral_history_segments` |
| 事实提取 | ❌ | `extractCandidates` 仅两条正则；`addFactCandidate()` 在 `app/` 无调用 → 候选事实面板恒空 |
| 人工纠错 | ⚠️ | 事实 `fact_content` 不可编辑；口述片段 Web 仅有"确认"，API 才有 correct/review |
| 失败重试 | ❌ | v2 工作流 `failed` 后 `claimOneById` 要求 `retry_count < max_retries`，无重置入口 |
| 后台配置生效 | ❌ | `bin/ai-workflow-worker.php` 不调用 `Settings::load()`，后台 AI 设置被 CLI 忽略 |
| 事实入时间轴 | ⚠️ | `promoteFactToTimeline` 存在，但上游无数据；`source_id` 实存的是 `memory_facts.id` 却标为 archive |
| 档案→专题 | ⚠️ | 无收藏/精选/批量；无移动 |
| 展馆呈现 | ⚠️ | 展品只显示文字标签，不渲染图片；`hideItem()` 无入口；无章节编辑 |
| 对照：旧链路 `life_article` | ✅ | `AiStudioService::runArticle` 生成可编辑草稿文章，是唯一真正闭环的 AI 路径 |
| 家族问答 | ⚠️ | 默认 `AI_ENABLED=false` 时 `FamilyQaService.php:101` 未捕获异常 → 500 |

**结论**：旅程 3 在"识别→入库→纠错→入轴"处断裂，**v2 AI 工坊目前不能完成真实业务**；旧纪念馆 AI 工作室相对完整。

## 旅程 4：机构 → 成员 → 征集 → 整理 → 策展 → 发布 → 运营

| 步骤 | 状态 | 证据 / 问题 |
|---|---|---|
| 机构开通 | ⚠️ | 仅管理员建档（`InstitutionService::create`）；无自助申请 |
| 成员管理 | ❌ | 机构工作台无成员路由；后台只有"添加"，无移除/改角色（`setRole()` 无入口） |
| 暂停机构 | ❌ | `updateStatus()` 写 `'suspended'`，表 ENUM 仅 `active/disabled` |
| 代建纪念馆 | ✅ | `InstitutionPortalController::createMemorial` |
| 移交家属 | ⚠️ | 家属须已注册；`acceptTransfer` 不更新 `handover_status`；过期后无重发入口 |
| 资料征集 | ❌ | 机构层无；仅有纪念馆级征集 |
| 档案整理/策展 | ❌ | `ExhibitionService::create` 写死 `owner_type='family'`；机构无档案/展馆能力 |
| 套餐/配额 | ❌ | `storage_quotas.owner_type` 仅 `user/family` |
| 统计运营 | ❌ | 无任何机构统计 |

**结论**：只有"代建→移交"一条窄路径；旅程 4 整体未闭环。

## 旅程 5：购买 → 权益 → 增值服务 → 续费/升级 → 到期/退出

| 步骤 | 状态 | 证据 / 问题 |
|---|---|---|
| 选择套餐/下单 | ✅(demo) | `BillingController::checkout` |
| 支付 | ❌(生产) | `config` 中微信/支付宝密钥无任何读取；非 demo 的 `checkout.php` 仅文字 |
| 回调开通 | ⚠️ | HMAC 自定义协议，非官方 v3/RSA2；`markPaid()` 幂等可用 |
| 权益 | ❌ | 仅存储字节；`plan_slug` 无功能判断（`heritage_pro` 文案宣称的分片上传并未限制免费用户） |
| 续费 | ⚠️ | `applyPlan()` 以当前时间重算 `expires_at`，提前续费丢失剩余天数 |
| 升降级 | ⚠️ | `GREATEST(quota_bytes, …)` 使降级后字节不降 |
| 到期 | ❌ | 无定时任务；`getQuota()` 仅读时回退，不写库、不通知 |
| 取消/退款/发票 | ❌ | `closed`/`refunded` 枚举无任何写入 |
| 后台可见 | ❌ | 无 `payment_transactions`/`storage_quotas` 管理；对账脚本只覆盖 `ai_orders` |
| 增值服务 | ⚠️ | 服务报价线下闭环；`BillingController::checkout` 无 `service_request` 分支；`markPaid()` 写 `'confirmed'` 违反枚举 |
| 配额拦截完整性 | ⚠️ | 已拦：`mediaStore`、`ArchiveService::addFile`、`ChunkUploadService::init`；未拦：语音附注、征集、AI 产出；`complete()` 不复核 |

**结论**：只有 demo 环境能走完；生产环境付款即中断。

## 旅程 6：长期积累 → 迁移/导出/继承/交接 → 持续保存

| 步骤 | 状态 | 证据 / 问题 |
|---|---|---|
| 自助导出 | ⚠️ | `OfflineExportService` 纪念馆/家族 ZIP 可用，但遗漏私密寄语、农历、追思会、投稿、成员、支系、传家宝、胶囊、展馆、语音附注、照片标注、口述、事实；200MiB 静默丢弃；S3 缺失文件跳过；`export_packages.expires_at` 无清理，无历史下载页 |
| 标准格式迁移 | ✅/⚠️ | GEDCOM 导入导出可用；无 CSV 导出 |
| 账号数据权利 | ❌ | `AccountController::requestData` 仅建工单；后台提示"不会删除任何数据" |
| 继承/接任保管人 | ❌ | `memorial_stewards.inactivity_days` 无任何读取任务 |
| 主动移交馆主 | ✅ | `StewardshipService::initiateTransfer/acceptTransfer`（事务切换角色），但不更新 `memorials.created_by` |
| 家族所有权移交 | ❌ | 无 |
| 长期保存治理 | ⚠️ | 文件资产生命周期体系存在但与运行时脱钩，隔离执行仅 CLI |
| 数据保鲜 | ⚠️ | 无版本回滚、无档案恢复 |

**结论**：导出与主动移交可用，"继承/注销/失联"类长期场景基本是占位。

## 跨模块数据孤岛与断点

```mermaid
flowchart LR
  subgraph 纪念馆
    LE[life_events]; MD[media]; MSG[messages]
  end
  subgraph 家族
    FE[family_events]; AR[archives/archive_files]; FP[family_persons]
  end
  FP -- person_memorial_links 单向 --> 纪念馆
  LE -. 无同步 .- FE
  MD -. 无转换 .- AR
  subgraph AI
    V1[ai_jobs v1]; V2[ai_workflows v2]
  end
  V1 -. 两套队列/Worker .- V2
  subgraph 订单
    PT[payment_transactions]; AO[ai_orders]; SR[service_requests]
  end
```

| 孤岛 | 现象 | 影响 |
|---|---|---|
| `media` vs `archive_files` | 表、路径、配额桶（user vs family）、导出、处理能力均不同；无转换 | 纪念馆素材无法沉淀为家族档案 |
| `life_events` vs `family_events` | 零同步；人物详情页也不聚合 | 同一人物两套时间线 |
| 纪念馆 → 家族 | 纪念馆页面无任何家族/人物/档案入口 | 纪念馆是孤立入口 |
| AI v1 vs v2 | 各自队列、Worker、重试；v1 只有 Web，v2 缺后台管理 | 能力重复且体验割裂 |
| 三套订单 | `payment_transactions` 后台不可见且不对账；`ai_orders` 两条履约路径；`service_requests` 与支付脱钩且写非法枚举 | 财务不可审计 |
| Web vs 小程序 | 小程序几乎只读，且有 4 处语法/契约缺陷 | 移动端难以协作 |
