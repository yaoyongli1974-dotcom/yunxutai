# 云叙台 YunXuTai v2.9.0

[![CI](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/workflows/ci.yml/badge.svg)](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/workflows/ci.yml)

以个人和家族为核心，以数字档案为载体，以 AI 为整理工具，以家族协作为基础的家族记忆与数字文化传承平台。
保留原有纪念馆业务，并扩展家族空间、谱系、档案馆、AI 家族记忆工坊、时间轴、展馆与统一通知中心。

## 能力总览
- **纪念空间**：个人纪念馆、追思互动、生平资料、身份核验后公开与收录；纪念馆可归属家族，并与家族人物、档案双向关联。
- **家族空间**：家族创建/资料/头像/隐私、成员邀请与角色、多家族协作；家族归档/停用/恢复全生命周期与人物转移。
- **家族谱系**：人物档案（可无账户）、关系提交与审核、支系（增改删）、人物合并与软删除恢复、按需加载的谱系图。
- **数字档案馆**：照片/视频/音频/文献、标签、版本、人物关联、照片区域标注、授权下载与导出；类型/隐私/状态筛选、分页、批量操作、版本回滚与归档恢复。
- **AI 家族记忆工坊**：OCR、语音转写、口述历史、事实候选与人工审核、人物传记/家族史草稿；统一 Provider 适配层与独立 Worker。
- **家族时间轴**：家族/人物/迁徙事件、纪念日、来源追踪；事件编辑与归档恢复，人物页聚合家族事件与纪念馆生平为统一时间线。
- **数字展馆**：专题展览、展品权限复核、草稿→发布→下线；展览信息与展品说明/排序编辑、展品删除。
- **统一通知中心**：站内/邮件、偏好、失败旁路。
- **后台运营**：家族/档案/展馆/配额的检索与处置（暂停、删除申请审批、下线），审核队列覆盖留言/文章/媒体/祭奠/记忆征集。
- **小程序编辑对等**：档案编辑/恢复、家族事件新增/编辑/归档、纪念日订阅授权，复用 Web 端 Service 与 Policy。
- **机构能力预留**：仅平台管理员管理，显式家族归属，不构成完整多租户。

## 技术架构
PHP 8.4+ 原生模块化、MySQL 8.4 / MariaDB 11、PDO、服务端渲染、原生 JavaScript；
小程序通过 `/api/v1` 接入；Web 与 API 共用 Service + Policy；运行时零 Composer 依赖。

关键目录：
```
app/Core/           # Router / Auth / ApiAuth / Policy / Audit / Storage / RateLimiter / Kv
app/Api/            # API 入口、Input、Presenter、Controllers（/api/v1）
app/Services/       # 业务服务：Family / Genealogy / Archive / AiWorkflow / Timeline / Exhibition / Notification
app/Services/Ai/    # AiClientFactory / OpenAiClient / ProcessingClient（OCR/ASR）
app/Controllers/    # Web 控制器（含 admin/ 家族/档案/展馆/配额管理域）
app/Views/          # 服务端模板（含 family/、archive/、ai/、timeline/、exhibition/）
database/migrations/# 独立增量迁移（schema_migrations + checksum）
bin/                # install / migrate-v2 / ai-worker（旧）/ ai-workflow-worker（2.0）/ backup / restore-check / doctor
#                     storage-migrate-backends / storage-backend-health / storage-reconcile / storage-backends-backfill（v2.8 存储池）
deploy/             # nginx.conf、php.ini、ai-workflow-worker.service
miniprogram/        # 微信小程序
tests/              # 集成测试（bin/test.sh 统一入口）
docs/development/   # 架构、数据模型与阶段报告
```

## 快速开始
```bash
git clone https://github.com/yaoyongli1974-dotcom/yunxutai.git
cd yunxutai
cp .env.example .env
# 编辑 .env：DB_DATABASE=yunxutai，配置 APP_KEY / DB 账号 / SMTP
php bin/install.php --fresh --demo
php -S 127.0.0.1:8110 -t public
```
生产请使用 `deploy/nginx.conf` 指向 `public/`，并配置 PHP-FPM。

## 测试与迁移
```bash
bash bin/test.sh                  # 全量集成测试（自动建测试库、执行迁移）
php bin/migrate-v2.php --status   # 迁移状态（只读）
php bin/migrate-v2.php            # 执行增量迁移
php bin/doctor.php                # 环境与健康检查
```

## 权限模型
纪念馆维度：访客 / 只读 / 协作者 / 馆主 / 平台管理员（由现有 Policy 管理）。
家族维度：`owner` / `admin` / `genealogy_editor` / `archive_editor` / `member` / `guest`；
能力包括 family.view/manage、person.view/edit/merge、relationship.submit/review、
archive.view/upload/edit/delete、file.download、ai.workflow.create、ai.result.review、
timeline.edit、exhibition.edit/publish、data.export。
默认拒绝、资源级校验、平台管理员无隐式家族权限；未授权资源统一 404。

## AI Worker
```bash
php bin/ai-workflow-worker.php --limit=5 --max-runtime=300 --once
```
常驻部署参考 `deploy/ai-workflow-worker.service`（systemd）。旧版 `bin/ai-worker.php` 仅处理现有 AiJob，不执行 2.0 工作流。

## 版本与许可
当前版本：v2.9.0（数据融合与全生命周期维护）。代码已合入 `main` 并打 tag `v2.9.0`；`app/bootstrap.php` 的 `APP_VERSION`、`.env.example` 与版本号一致（`v2.9.0`）。生产环境需同步更新 `.env` 的 `APP_VERSION` 以通过发版门禁的版本一致性检查，并走完整 `release-gate` 流程正式放行。v2.9.0 打通纪念馆 ↔ 家族 ↔ 人物 ↔ 档案双向关联，补齐档案（筛选/分页/批量/版本回滚/归档恢复）、家族（归档/停用/恢复）、人物（软删除/恢复/转移）、支系（增改删）、时间线事件（编辑/归档恢复）与展馆（信息/展品编辑、删除）的全生命周期维护，将人物页聚合家族事件与纪念馆生平为统一时间线，新增后台家族/档案/展馆/配额运营管理域并扩展审核队列至祭奠与记忆征集，小程序达成核心编辑对等。**真实在线支付（A9）仍未接入**，无商户资质；对象存储仅本地 S3 协议仿真，未取得真实云验证、生产未启用跨后端迁移。v2.8.0 为存储可靠性专项：跨后端迁移持久状态机（SHA-256 回读校验、原始副本独立校验、数据库归属提交影响行数校验、源删除安全门、断点恢复、安全终止与人工核验）、健康探针完整读写校验与残留治理、draining 停止新写入、容量口径拆分与只读对账、私有档案下载不经过 CDN、Provider 能力矩阵区分协议仿真与真实云验证，并在后台提供最近迁移任务的重试/终止入口。v2.7.0（新增后台「空间容量设置」：纪念馆个人空间与家族档案库的基础免费容量、付费套餐容量均可配置，保存后即时生效；新增后台「对象存储（OSS）」：支持 S3 兼容的 AWS S3、腾讯云 COS、Cloudflare R2 与 MinIO，媒体上传可切换至对象存储并提供连接测试（阿里云 OSS4 签名未实现，选择即拒绝；以上厂商仅协议级验证，均未取得真实云/生产验证）；新增全站外观模板与首页版式：宣纸墨、青瓷、暮山、夜读四套主题，经典、影像、时间轴三种首页版式；v2.6.0 新增后台「站点基础信息」：网站名称与副标题、Logo 上传/替换/移除、ICP 与公安备案、联系人与客服渠道、运营主体与版权信息，统一写入 platform_settings 并全站生效，Logo 经 /site/logo 安全输出；v2.5.0 的 30 项闭环修复、v2.5.1 恢复演练测试夹具修复、v2.5.2 发布门禁版本动态解析，以及 v2.5.3 tag 门禁分支身份与证据绝对路径修复：档案删除审批与编辑字段保全、纪念馆影音文献画廊与留言隐私、家族时间轴/年记隐私过滤、AI Provider 响应体与语音转写链路、候选事实自动落库、家族问答降级、CLI Worker 配置加载、机构暂停状态、服务申请支付闭环、代管移交、日历订阅、站内通知、失败工作流重试、可选邮箱邀请、人物合并关联迁移、双人共审写路径、单负责人提升、分片上传配额复核与账号设置重渲染；A9 真实支付仍不在此版本范围）。历史版本见 Releases：v2.9.0、v2.8.0、v2.7.1、v2.7.0、v2.6.0、v2.5.3、v2.5.2、v2.5.1、v2.5.0、v2.4.0、v2.3.1、v2.3.0、v2.2.0、v2.1.9、v2.1.8、v2.1.7、v2.1.6、v2.1.5、v2.1.4、v2.1.3、v2.1.2、v2.1.1、v2.1.0、v2.0.0（基于 `784bc2b`）、v2.0.0-rc1、v1.0.0。
本仓库为专有/内部代码，仅公开审阅，详见 `LICENSE`；安全披露见 `SECURITY.md`。
根目录 `需求.md` 为早期产品设计草稿，商业化设想不代表已实现功能。
