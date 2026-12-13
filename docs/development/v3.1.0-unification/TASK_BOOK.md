# 云叙台 v3.1.0 数据统一与上线就绪 · 实施任务书

- 文档状态：**已确认并进入实施（2026-12-14）**。用户决策：U4 = 路线 B（收敛为 demo）；U1 = 方案 A（新增 `persons` 主表，`deceased` 回填后冻结只读）。
- 编写时间：2026-12-14
- 编写依据：`main` @ `801d383` 真实代码核查 + 实时运行证据（见 §2）+ `PRODUCT_ROADMAP.md` 阶段 F/G + `AGENTS.md`
- 文档性质：可执行任务书；每项给出根因、方案、影响文件、测试用例、验收标准

> 说明：本文所有文件路径与方法名均来自 2026-12-14 源码定位，**实施前必须重新定位行号**，禁止按行号打补丁。
>
> Git 纪律：本任务书**不**授权 commit / push / tag / release / 生产部署。任何提交需另行明确授权。

---

## 1. 背景与目标

### 1.1 本轮来源

对 v2.9.0 全仓审查后确认：工程质量已达标（555 集成用例全绿、PHPStan level 5 零错误），但存在三处**非功能数量问题**的真实缺口——数据体系双轨、商业化链路演示态、生产运行缺定时编排。本版本**不新增业务域**，只做"现有能力的正确性与可运营性"。

### 1.2 本轮目标

1. **一个 person 主键**：纪念馆逝者与家族人物收敛为同一事实，不再双份存储（AGENTS.md §5.3）。
2. **检索可扩展**：全局检索从 `LIKE '%q%'` 升级为 FULLTEXT ngram，保留 LIKE 兜底。
3. **生产可运行**：定时任务清单化、可部署、可告警；生产配置基线可验收。
4. **商业化去伪**：支付要么做真，要么显式收敛为 demo 并删除死配置（不得停在中间态）。
5. **文档可接手**：新增当前状态总览，README 版本史迁出。

### 1.3 本轮不做

- 不新增业务模块、不做全站 UI 改版、不做机构多租户 SaaS；
- 不做全面安全/合规/灾备专项（§9 边界除外）；
- 不删除或重置任何现有业务数据（迁移一律向后兼容，含回滚语句）；
- 不在未授权情况下提交 Git。

### 1.4 完成定义（Definition of Done）

每项必须同时满足：

- [ ] 先写失败回归测试复现（或说明无法自动化的原因）；
- [ ] 代码改动仅覆盖本项范围；
- [ ] 目标测试通过；
- [ ] `bash bin/test.sh` 全量通过（含新增用例，**基线 555 起只增不减**）；
- [ ] `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` 0 错误；
- [ ] `php bin/migrate-v2.php --status` 与实际一致，新迁移在空库可执行（`php bin/install.php --fresh --demo` 验证）；
- [ ] `php bin/doctor.php` 无新增警告；
- [ ] `git diff --check` 无空白错误；
- [ ] 交付报告列出真实命令、退出码、通过/失败数量；
- [ ] 不虚报"已完成"。

---

## 2. 当前基线（2026-12-14 实测）

| 项 | 值 |
|---|---|
| 分支 / HEAD | `main` / `801d383` |
| 工作区 | 干净（`git status` 空、`git diff --check` 通过） |
| 测试 | `bash bin/test.sh` → **555 通过 / 0 失败** |
| PHPStan | level 5，app/bin/config，0 错误 |
| doctor | 无阻断项，6 条警告（见 §7 基线配置项） |
| 数据量（本机库） | `memorials` 20、`deceased` 21、`families` 175、`family_persons` 88、`person_memorial_links` 5、`archives` 62、`memorials.family_id IS NOT NULL` **0** |
| 迁移 | 最新 `20261212_006 memorial_family_link` 已应用 |

### 2.1 关键事实（源码已确认）

- 旧链：`memorials → deceased → media/articles/tributes/messages`（`Memorial.php:16,45` join/insert `deceased`）。
- 新链：`families → family_persons → family_events → archives → archive_files`。
- 现有桥接**只有两处**：`person_memorial_links`（person↔memorial，5 行）与 `memorials.family_id`（family↔memorial，本机 0 行使用，**无指向 family_persons 的 FK**）。
- `deceased` 在 app/ 下被 **33 个文件、135 处**引用，含 `Policy`、`ModerationQueries`、`GatheringService`、`OfflineExportService`、`InstitutionService`、`AnniversaryReminderService`、`GenealogyTransferService` 等。
- `FamilySearchService::SCOPES = ['all','persons','archives','events','oral','heirlooms']`，仅扫家族表；`memorials`/`deceased` 不在检索范围。
- 全仓**无 FULLTEXT / ngram / MATCH()**。
- 支付：`PaymentGatewayService` 支持 `demo/wechat/alipay`，`config.php:184-192` 有 `WECHAT_PAY_MCHID` / `WECHAT_PAY_API_V3_KEY` / `ALIPAY_*`，但 app/ 下对这些 key 的引用为 **0**；`verifyWebhookSignature` 仅是 `HMAC_SHA256(provider|body, app.key)`；`/payments/notify/{provider}` 存在但不验平台证书。小程序端无任何支付调用。
- 定时任务：`bin/` 有 35 个脚本，其中 `anniversary-remind`、`alert-dispatcher`、`monitor-snapshot`、`backup`、`archive-cleanup`、`order-reconcile`、`storage-reconcile`、`ai-workflow-reconcile` 依赖调度，但 `deploy/` 只有 `nginx.conf`、`php.ini`、`ai-workflow-worker.service`、`ai-workflow-worker.sh`，**无 crontab / *.timer**；runbook 无 cron 段。
- 小程序：684K、25 页、`app.json` 无 subPackages。

---

## 3. 批次划分与依赖

| 批次 | 范围 | 目标 | 依赖 | 风险 |
|---|---|---|---|---|
| Batch 0 | 基线与夹具 | 固定计数基线、迁移约定、测试分区 | 无 | 低 |
| Batch 1 | U1 person 统一化 | 消除核心数据双轨 | Batch 0 + §9-2 决策 | **高** |
| Batch 2 | U2 FULLTEXT 检索 | 检索可扩展，纪念馆进入统一检索 | Batch 1 | 中 |
| Batch 3 | U3 定时任务与生产配置 | 生产可运行、可告警 | Batch 0（可与 Batch 1/2 并行） | 低 |
| Batch 4 | U4 支付去伪 | 商业化无中间态 | §9-1 决策 | 中 |
| Batch 5 | U5 文档与小程序分包 | 可接手、不返工 | Batch 1–4 | 低 |

**执行原则**：每批独立可验收；上一批全量测试通过后再进入下一批。禁止多批混在一次提交/验收。Batch 3 与 Batch 1/2 写集不相交，可并行开工，但不得合并验收。

---

## 4. Batch 0 · 基线与夹具

### B0-1 测试基线固定

- 目标：记录本轮起点 555 用例，建立新增用例分区与命名。
- 影响文件：`tests/run.php`（新增分区注释）、`tests/integration/`（新用例文件）。
- 测试命名：`v3.1 U1 …` / `v3.1 U2 …` / `v3.1 U3 …` / `v3.1 U4 …`。
- 夹具命名：`v31_*`，复用现有 `Harness`（`test/check/http/api/login`）。
- 验收：`bash bin/test.sh` 仍 555/555，不改业务代码。

### B0-2 迁移与回滚约定

- 命名：`database/migrations/20261215_NNN_v310_*.php`。
- 每条迁移必须：`information_schema` / `IF NOT EXISTS` 守卫、`DO 0` 结尾、文件头注释含**回滚语句**。
- 同步更新 `database/schema.sql`（空库安装必须等价）。
- 验收：`php bin/install.php --fresh --demo` 通过 + `php bin/migrate-v2.php --status` 全绿。

---

## 5. Batch 1 · U1 person 统一化（最高优先级，高风险）

> 根因：`deceased`（纪念馆侧人物事实）与 `family_persons`（家族侧人物事实）字段高度重叠（name/full_name、gender、birth_date、death_date、birth_place、death_place、bio/biography、头像、verification_status），却无结构关系，导致同一人在两处各存一份，检索、时间轴、档案关联各认一套主键。这是 AGENTS.md §5.3「避免重复存储相同业务事实」的直接违反，也是 v2.9.0 只做"桥接"未做"合并"的遗留。

### U1-1 引入 person 主体与 deceased 收敛（取决于 §9-2 方案 A/B）

- 方案 A（**推荐，渐进**）：新增 `persons` 主表作为唯一人物主体；`family_persons` 保留为"家族内可见的人物条目"并 `person_id` 外键指向 `persons`；`memorials.deceased_id` 语义改指 `persons.id`（迁移期保留 `deceased` 表为只读镜像，一次性回填后冻结）。
- 方案 B（激进）：直接以 `family_persons` 为唯一主体，`deceased` 全部回填为 `family_persons` 并删除 `deceased_id` 语义。
- 两者均需：字段映射表、冲突合并策略、回填脚本（幂等、可重跑）、回滚脚本。

### U1-2 回填与兼容层

- 迁移脚本 `bin/migrate-persons.php`（新 CLI，支持 `--dry-run` / `--batch` / `--resume`）：
  - 逐条把 `deceased` 写入 `persons`（保留 `legacy_deceased_id` 以便回查）；
  - `family_persons` 同名同日期同家族者尝试自动关联，冲突者进入 `person_merge_candidates` 待人工复核，**禁止自动合并有冲突的记录**；
  - `person_memorial_links` 与 `memorials.family_id` 继续保持有效。
- 兼容层：`app/Models/Memorial.php`、`Policy`、`ModerationQueries` 等 33 个 `deceased` 引用点统一改为读 person 视图（`person_directory` 视图 = persons ∪ 家族侧字段），保证**一次改动、全站生效**。
- 验收：
  - `deceased` 回填后 `COUNT(persons) >= COUNT(deceased)`，抽样 100 条字段一致；
  - 纪念馆页、家族人物页、档案关联、审核队列在回填后行为不变（回归用例全覆盖）；
  - 合并冲突记录**不自动处理**，后台有可查看队列。

### U1-3 检索/时间轴接入统一主体

- `FamilySearchService` 增加 `memorials` 维度（纪念馆标题/逝者人物/生平），NAV/结果渲染与家族人物统一。
- `MemorialController` 纪念馆详情生成"关联人物/档案/事件"区块，数据源统一走 person 主体。
- 测试：
  - `v3.1 U1 纪念馆侧人物与家族侧人物回填后同 id 可查`；
  - `v3.1 U1 冲突合并候选不自动合并`；
  - `v3.1 U1 统一检索命中纪念馆侧人物`；
  - `v3.1 U1 回填幂等：重复执行行数不变`。
- 风险与缓解：迁移前强制 `bin/backup.php` + `bin/restore-check.php`；迁移在事务批内执行（每批 ≤ 500 行）；提供 `--rollback` 依据 `legacy_deceased_id` 还原；先在 `jidian_test` 与 demo 库演练。

---

## 6. Batch 2 · U2 FULLTEXT 检索

> 根因：`FamilySearchService` 全域 `LIKE '%q%'`（第 69–196 行），档案正文/OCR 文本一多即全表扫。

### U2-1 全文索引与查询切换

- 迁移为以下列添加 `FULLTEXT ... WITH PARSER ngram`：
  - `family_persons(name, biography)`
  - `archives(title, description)`
  - `family_events(title, description, location)`
  - `heirlooms(title, story, provenance)`
  - `oral_segments(transcript, corrected_transcript)`（若列类型为 TEXT，需确认 ngram 最小 token 参数）
- `FamilySearchService` 优先 `MATCH ... AGAINST (? IN BOOLEAN MODE)`，无结果或短词（< ngram_token_size，默认 2）回退现有 LIKE；结果排序：全文相关度 > 更新时间。
- 配置项：`SEARCH_FULLTEXT_ENABLED`（默认 true，可回滚为纯 LIKE）。
- 影响文件：新迁移、`database/schema.sql`、`app/Services/FamilySearchService.php`、`config/config.php`、`.env.example`。
- 测试：
  - `v3.1 U2 全文检索命中中文子串`；
  - `v3.1 U2 单字查询回退 LIKE`；
  - `v3.1 U2 关闭开关后行为等同旧版`；
  - `v3.1 U2 隐私过滤在全文路径同样生效`（**关键：不得因改用 MATCH 绕过 Policy**）。
- 验收：隐私越权零泄露；`EXPLAIN` 显示命中 FULLTEXT 索引；hydration 不变。

### U2-2 纪念馆进入统一检索

- 合并至 U1-3，若 U1 未完成则本项单列为 `memorials` LIKE 维度兜底（不阻塞）。

---

## 7. Batch 3 · U3 定时任务编排与生产配置基线

> 根因：8 个依赖调度的 CLI 无任何已提交的调度定义；`doctor` 警告 `APP_DEBUG=true`、`APP_ENV=local`、`upload_max_filesize=2M` 小于应用 20MB 照片上限、`BACKUP_ENCRYPTION_KEY` 未配置、AI 队列 113 待处理 / 217 失败。

### U3-1 调度定义（systemd timer 优先，cron 兜底）

- 新增：
  - `deploy/systemd/yunxutai-ai-workflow-worker.service`
  - `deploy/systemd/yunxutai-alert-dispatcher.{service,timer}` —— 每 5 分钟
  - `deploy/systemd/yunxutai-monitor-snapshot.{service,timer}` —— 每 15 分钟
  - `deploy/systemd/yunxutai-anniversary-remind.{service,timer}` —— 每日 08:00
  - `deploy/systemd/yunxutai-backup.{service,timer}` —— 每日 03:00
  - `deploy/systemd/yunxutai-order-reconcile.{service,timer}` —— 每 10 分钟
  - `deploy/systemd/yunxutai-storage-reconcile.{service,timer}` —— 每小时
  - `deploy/systemd/yunxutai-maintenance.{service,timer}` —— `archive-cleanup` + `ai-workflow-reconcile`，每日 04:00
  - `deploy/crontab.example` —— 上述等价 crontab（1Panel/无 systemd 环境）
- 每个脚本必须：`set -euo pipefail`、日志写 `storage/logs/`、退出码非 0 触发 `alert-dispatcher`。
- 验收：`systemd-analyze verify` 通过；在测试容器内手工触发任一 timer 的 `OnCalendar` 解析正确。

### U3-2 定时任务清单文档化

- 新增 `docs/OPERATIONS.md`：调度表（任务 / 频率 / 脚本 / 失败影响 / 告警通道）+ 部署步骤（systemd 与 cron 两套）+ 健康检查。
- runbook 补交叉引用（不重写旧报告）。

### U3-3 生产配置基线

- `deploy/php.ini` 确认 `upload_max_filesize=20M`、`post_max_size=24M`（若已改，核对应用上限一致性）。
- `.env.example` 增加：`APP_ENV=production`、`APP_DEBUG=false` 注释说明、`BACKUP_ENCRYPTION_KEY=` 生成提示、`SEARCH_FULLTEXT_ENABLED`。
- `bin/doctor.php` 增加：定时任务最近执行时间检查（读 `storage/logs/cron-*.last`），超期告警。
- 测试：`v3.1 U3 doctor 检测定时任务超期`。

### U3-4 修复：用户停用后未清理 Policy 角色缓存

- 根因：`Admin/UserController::updateStatus` 停用后调用 `Auth::clear()`，未调用 `Policy::clearCache()`（`app/Core/Policy.php:305`）。长驻进程下有越权窗口。
- 改动：停用分支补 `Policy::clearCache()`。
- 测试：`v3.1 U3 停用用户后家族角色缓存失效`。

---

## 8. Batch 4 · U4 支付去伪（取决于 §9-1 决策）

### 路线 A · 接入真实微信支付 v3（小程序 JSAPI）

- 范围：`PaymentGatewayService` 增加 `wechat` 实现（APIv3 签名、平台证书下载与轮换、`jsapi` 下单、小程序 `wx.requestPayment`、回调验签 + 金额核对 + 幂等核销、查询补偿、退款）。
- 影响文件：`app/Services/PaymentGatewayService.php`（拆分为 `Payment/Provider/*`）、`app/Controllers/BillingController.php`、`app/routes.php`、`app/routes-api.php`（新增 `POST /api/v1/billing/prepay`）、`app/Api/Controllers/*`、`miniprogram/pages/billing/*`、`.env.example`、`config/config.php`。
- 必须：回调验签用平台证书公钥（非 app.key HMAC）；`markPaid` 前校验 `amount_cents` 与订单一致；支付状态机 `pending → paid / closed / refunded`；`order-reconcile` 对接主动查单。
- 前置：商户号、APIv3 密钥、商户证书、平台证书、支付回调域名备案——**这属于外部资质，未取得前本路线不可验收**。
- 测试：`v3.1 U4 伪造签名回调被拒`、`v3.1 U4 金额不一致不核销`、`v3.1 U4 重复回调幂等`、`v3.1 U4 预支付单签名可校验`（用官方 sandbox/本地 mock 证书）。

### 路线 B · 收敛为 demo（推荐，若无商户资质）

- 范围：
  - `PaymentGatewayService` 只保留 `demo`；`createTransaction` 对 `wechat/alipay` 显式 `HttpException(409, '该支付渠道尚未开通')`，不静默降级 `demo`；
  - 删除 `config.php` 的 `WECHAT_PAY_MCHID` / `WECHAT_PAY_API_V3_KEY` / `ALIPAY_*` 与 `.env.example` 对应项；
  - `/payments/notify/{provider}` 仅接受 `demo`，并在后台账单页与 README 标注"演示支付，不产生真实资金流"；
  - 保留 `biz_type` 履约逻辑与测试。
- 测试：`v3.1 U4 wechat 渠道显式拒绝`、`v3.1 U4 账单页显示演示支付标识`、`v3.1 U4 demo 核销幂等不变`。
- 验收：全仓 grep `wechat_mchid|alipay_` 为 0（或仅在明确的功能开关集）；doctor 不再显示死配置。

---

## 9. Batch 5 · U5 文档与小程序分包

### U5-1 `docs/CURRENT_STATE.md`

- 内容：架构总览（6 层：Core / Api / Services / Controllers / Views / Models）+ 10 能力域成熟度（M0–M4 逐域标注）+ 已知限制 + 未验证项 + 数据模型现状（v3.1 之后统一主体图）。
- 作用：新人 / 新 Agent 不需读历史报告即可接手。

### U5-2 README 瘦身

- README 第 76 行版本史迁至 `CHANGELOG.md`（按版本分节，保留原内容）。
- README 只留：一句话定位、能力总览、技术架构、快速开始、测试、权限模型、版本与许可（链接 CHANGELOG / CURRENT_STATE）。

### U5-3 小程序分包

- `miniprogram/app.json` 增加 `subPackages`：`pkgArchive`（档案详情/编辑）、`pkgExhibition`（展馆/展品）、`pkgSettings`（设置/通知偏好）。
- 验证：开发者工具手动构建体积 < 主包 1.5MB 阈值；分包间共享 `utils/api.js` 无重复打包。
- 测试：`node --check` 全部 JS 通过；页面跳转路径正确（无 404）。

### U5-4 测试文件拆分（可选，最低优先级）

- 将 `tests/run.php`（243KB）按域拆为 `tests/integration/{memorial,family,archive,ai,billing,admin}.php`，由 `run.php` require 汇总；不改断言、不改计数。
- 仅在 Batch 1–4 完成后执行，避免与进行中的改动冲突。

---

## 10. 用户决策（已确认，2026-12-14）

### 决策 1 · 支付方向 = **路线 B（收敛为 demo）**

实施 U4 时按 §8 路线 B 执行：`wechat/alipay` 显式拒绝、删除死配置与 `.env` 项、后台标注演示支付。

### 决策 2 · person 统一化 = **方案 A（新增 `persons` 主表）**

实施 U1 时按 §5 方案 A 执行：新增 `persons` 主表；`family_persons.person_id` 外键；`memorials.deceased_id` 语义改指 `persons.id`；`deceased` 回填后冻结只读；33 处引用点经兼容视图 `person_directory` 统一读取。

---

## 11. 验收与交付报告

每个 Batch 交付时按 `AGENTS.md` §15 输出：执行摘要 / Git 基线 / 修改清单 / 功能交付 / 测试证据（真实命令、退出码、通过失败数）/ 剩余问题 / 后续建议。

额外要求（本版本特有）：

- 迁移类改动必须附"空库安装 + 存量库升级 + 回滚"三份证据；
- person 统一化必须附"抽样 100 条字段比对"与"冲突候选队列截图/计数"；
- 支付类改动必须附"伪造回调被拒"与"金额不一致被拒"的实测日志；
- 调度类改动必须附 `systemd-analyze verify` 与一次真实触发的日志。

---

## 12. 版本范围声明

本版本**只做**上述 U1–U5，**不新增**任何 4.x 能力域。若实施中发现新缺口，登记到 `docs/CURRENT_STATE.md` 的"已知限制"，不扩大本版本范围。

---

## 13. 实施状态（2026-12-14 更新）

| 批次 | 内容 | 状态 | 证据 |
|---|---|---|---|
| Batch 1 (U1) | persons 主表 + person_directory 视图 + 回填 | 完成 | 迁移 20261215_001/002；抽样比对 0 不一致；`migrate-persons.php` 幂等 |
| Batch 2 (U2) | 全文检索（FULLTEXT + LIKE 兜底） | 完成 | 迁移 20261215_003；`v310_search_payment_test.php` |
| Batch 3 (U3) | 定时任务编排 + doctor 心跳 + 生产配置 | 完成 | `deploy/systemd/`、`docs/OPERATIONS.md`、`v310_doctor_schedule_test.php` |
| Batch 4 (U4) | 支付收敛为 demo | 完成 | 非 demo 渠道 409；死配置已删 |
| 安全修复 | Policy 停用用户不再解析家族角色 | 完成 | `Policy::familyRole` JOIN users.status |
| Batch 5 (U5-1/2) | `docs/CURRENT_STATE.md` + `CHANGELOG.md` + README 精简 | 完成 | 新增两文档，README 版本段收敛 |
| Batch 5 (U5-3) | 小程序分包 | **取消** | 实测 miniprogram 仅 684K、无图片资源，远低于 2MB 主包上限，分包无收益且增加复杂度 |
| Batch 5 (U5-4) | tests/run.php 拆分 | 未做（可选） | 保持现状，避免影响计数；登记为后续优化 |

最终验证：`TEST_PORT=8130 FAKE_S3_PORT=8131 bash bin/test.sh` → 通过 563、失败 0；
`php -d memory_limit=1G vendor/bin/phpstan analyse` → [OK] No errors；`git diff --check` 干净。
