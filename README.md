# 云叙台 YunXuTai v3.2.6（候选）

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
- **支付与权益履约**：微信支付 v3 Native 协议适配、回调验签与 AES-256-GCM 解密、后台支付接口设置；支付交易与业务订单一致性校验、履约状态分离、幂等与异常恢复入口；默认演示支付，真实商户联调与生产收款授权尚未完成，生产默认 fail-closed。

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
当前版本：v3.2.6（候选，支付业务一致性、订单履约安全与回调完整性专项）。`app/bootstrap.php` 的 `APP_VERSION`、`.env.example`、`config/config.php` 默认版本与文档一致；本版本尚未创建正式 Tag/Release，未经负责人批准不得发布或部署。生产环境需同步 `.env` 的 `APP_VERSION` 并通过 `release-gate` 版本一致性检查后正式放行。

**状态与限制**：详见 `docs/CURRENT_STATE.md`（架构、十域成熟度、已知限制）。
**版本历史**：详见 `CHANGELOG.md` 与 GitHub Releases。

v3.2.6（候选）：支付交易与业务订单一致性校验、支付/履约状态分离、AI Job 与存储套餐并发幂等、微信回调金额/币种/商户号校验、API 地址生产白名单、履约异常恢复与审计；后台新增支付交易履约查询与受控重试。v3.2.4 完成微信支付 v3 Native 协议适配与后台支付设置；v3.2.5 放宽启用对象存储时的媒体 CSP 白名单；v3.1.0 为人物主数据统一与运维加固。
**真实在线支付尚未与真实微信商户完成联调，生产商业化收款未获授权且默认关闭**；GitHub Release 不等于生产部署，代码测试通过不等于真实支付联调通过，Fake COS 测试不等于真实 COS 验收通过。对象存储真实云验收仍为独立未完成任务。

本仓库为专有/内部代码，仅公开审阅，详见 `LICENSE`；安全披露见 `SECURITY.md`。
根目录 `需求.md` 为早期产品设计草稿，商业化设想不代表已实现功能。
