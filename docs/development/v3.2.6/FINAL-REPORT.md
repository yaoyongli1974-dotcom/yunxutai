# 云叙台 v3.2.6 支付业务一致性、订单履约安全、支付回调完整性与产品文档基线同步 — 最终报告

**任务编号：** YXT-V3.2.6-PAYMENT-INTEGRITY-01
**基线分支：** main
**基线提交：** `cbf4426bfd91fdc04c4597d4d5b95a28725b2c2a`
**基线版本：** v3.2.5
**目标版本：** v3.2.6（候选版本，未经负责人批准不得正式发布）
**工作分支：** `fix/v326-payment-integrity`
**最终结论：** **CONDITIONAL_PASS** — 代码、迁移、本地完整测试、静态分析与安全检查通过；真实微信商户联调、MariaDB/PHP 8.5 CI 矩阵与腾讯云 COS 真实环境验收等外部证据尚未具备，不能描述为真实商户联调通过或生产收款已获准。

---

## A. 基线

| 项 | 结果 |
|---|---|
| 开始 HEAD | `cbf4426bfd91fdc04c4597d4d5b95a28725b2c2a` |
| origin/main（开始与最终核验） | `cbf4426bfd91fdc04c4597d4d5b95a28725b2c2a`（未前进） |
| v3.2.5 Tag | 指向已发布基线提交，未修改 |
| 工作分支 | `fix/v326-payment-integrity`（未直接在 main 开发） |
| 开始工作区 | 干净 |
| 最终 HEAD | 提交后由本报告 H 节记录（本报告由后续 commit 更新 PR 信息） |
| 最终工作区 | 提交后干净（见 H 节） |
| 本地环境 | PHP 8.4.29；本地 MySQL 测试库 `jidian_test`（`bin/test.sh` 自动重建并重复执行迁移） |
| 未修改项 | 未修改 v3.2.5 Tag；未合并 PR；未创建 v3.2.6 Tag/Release；未部署生产；未操作生产数据库或真实支付 |

Stage 0 只读审查交付见：`docs/development/v3.2.6/00-payment-baseline-audit.md`。

---

## B. 审查结果

### B.1 真实支付调用链（审查时状态）

```text
用户购买 AI 服务 / 存储套餐 / 服务申请
  → BillingController::checkout()                        app/Controllers/BillingController.php
  → PaymentGatewayService::createTransaction()            app/Services/PaymentGatewayService.php
  → payment_transactions（status=pending，currency=CNY） app/Core/Db.php / 表 payment_transactions
  → 微信 Native 下单 WechatPayService::createNativeOrder() app/Services/WechatPayService.php
  → 用户扫码付款
  → 微信支付回调 POST /payments/notify/wechat             app/routes.php → BillingController::notify()
  → BillingController::notifyWechat()
  → WechatPayService::verifyAndDecryptNotify()            平台证书验签 + AES-256-GCM 解密
  → 商户订单号/金额校验
  → PaymentGatewayService::markPaid()                     事务开始（SELECT payment_transactions FOR UPDATE）
      → 原实现：先 UPDATE payment_transactions SET status='paid'
      → 再按 biz_type 尝试履约（AI 订单 / 存储套餐 / 服务申请）
      → Audit payment.paid，事务提交
  → 事务外按 ai.sync 触发 AiStudioService::process()
```

**审查发现的核心缺陷：** 原 `markPaid()` 在事务内先无条件把支付交易更新为 `paid`，之后才尝试读取业务订单；业务订单不存在、属主不一致、金额不符、状态不允许、AI 服务缺失、`input_json` 损坏等情况只做条件判断并**静默跳过**，支付交易仍保持 `paid`；同时缺少独立履约状态、幂等约束与异常恢复路径。此外回调侧仅比较金额，未严格校验币种/渠道/商户号/非成功状态；AI 订单下单金额被 `max(100, ...)` 改写；付费套餐过期后 `getQuota()` 与 `reserve()` 额度口径可能不一致。

### B.2 状态机（改造后）

**支付状态（`payment_transactions.status`，沿用现有 ENUM）：**
`pending → paid`；`pending → failed`（微信下单失败/关闭）；`paid → refunded`（既有保留）；`pending → closed`。
**不把支付成功等同于履约成功。**

**履约状态（新增 `payment_transactions.fulfillment_status`）：**
`not_required`（无需业务履约，例如下单失败/无业务订单类型）；`pending`（待履约）；`processing`（预留）；`fulfilled`（履约成功）；`failed`（履约前校验失败；支付交易仍为 `pending`）；`recovery_required`（付款事实已成立但履约运行失败，待人工受控恢复；支付状态为 `paid`）。

**业务订单状态：**
- AI 订单 `ai_orders.status`：`pending / paid / rejected / cancelled`（履约成功置 `paid` 并绑定 `task_id`、`payment_ref`、`paid_at`）。
- 存储套餐：`storage_quotas`（`plan_slug / quota_bytes / used_bytes / expires_at`；支付履约调用 `StorageQuotaService::applyPlan()`）。
- 服务申请 `service_requests.status`：`new / contacted / closed`（支付履约置 `closed` 并记录 `handled_at`）。

### B.3 数据库关系

- `payment_transactions`：`trade_no` 唯一；`user_id` 外键；`biz_type` ENUM(`ai_order`,`storage_plan`,`service_request`) + `biz_id` 业务关联；`provider` ENUM(`demo`,`wechat`,`alipay`)；`amount_cents`、`currency`；`provider_trade_no`；`payload_json` 保存套餐归属/服务申请类型等附加信息。
- `ai_orders.task_id → ai_jobs.id`；`ai_jobs` 为实际任务。
- `storage_quotas` UNIQUE(`owner_type`,`owner_id`)；`service_requests` 为服务申请。
- 新增 `payment_transactions` 履约字段与索引，不删除历史交易、不改历史金额、不重置订单状态。

### B.4 事务边界

改造后 `markPaid()` / `retryFulfillment()` 核心事务顺序：

```text
锁定 payment_transactions 行（SELECT ... FOR UPDATE）
  → 校验 status（pending 才核销；paid 仅做幂等重放校验）
  → 校验期望渠道/金额/币种/渠道交易号与 DB 权威记录一致
  → 校验渠道交易号未绑定其他交易
  → 校验交易金额 > 0、币种为 CNY
  → 按 biz_type 锁定并严格校验业务订单（ai_orders / service_requests FOR UPDATE；存储套餐校验归属与配置）
  → 执行履约（创建 AI Job + 条件更新 ai_orders；applyPlan；条件更新 service_requests）
  → 条件更新 payment_transactions（status=paid + fulfillment_status=fulfilled + error 清空 + attempts+1 + fulfilled_at）
  → 写 Audit payment.paid
  → 提交
事务外：仅成功创建 AI Job 且 ai.sync 开启时触发 AiStudioService::process()（失败不回滚支付）
```

- 业务校验失败：回滚履约事务；另起独立事务仅在交易仍为 `pending` 时记录 `fulfillment_status=failed`、错误码/原因、尝试次数与审计，然后抛出 `PaymentIntegrityException`；不标记已支付、不产生权益副作用。
- 履约运行失败（校验通过但执行异常）：回滚交易/履约全部数据库更新；另起独立事务记录付款事实 `status=paid`、`fulfillment_status=recovery_required`、`fulfillment_error_code=FULFILLMENT_FAILED`、错误原因、尝试次数与审计；不虚构履约成功，不丢弃付款事实。
- 数据库/系统异常：不吞异常，返回可重试错误（回调 500 FAIL），事务回滚。
- 事务内不涉及外部不可回滚资金调用；`AiStudioService::process()` 在提交后执行且失败不回滚支付。

### B.5 风险清单（审查发现并在本轮处理）

1. 支付交易先标 `PAID`，业务订单缺失/错配/状态不符时静默跳过 → 已改为先校验业务订单并在同一事务履约成功后才标记 `paid`。
2. 支付与履约状态混为一谈、无法发现付款后权益丢失 → 已拆分为独立支付状态与履约状态。
3. 重复/并发回调可能重复创建 AI Job 或重复顺延套餐 → 行锁 + 条件更新 + 幂等重放校验 + 并发测试。
4. 回调接口未在锁内校验币种/金额/渠道交易号；未严格拒绝非成功交易状态 → 已补齐。
5. 履约运行异常缺少恢复与审计路径 → 已增加 `recovery_required`、后台仅管理员查询与受控重试（CSRF + 审计）。
6. AI 订单下单金额 `max(100, ...)` 与订单快照不一致 → 改为严格使用 `price_cents`。
7. 套餐过期后 `getQuota()` / `reserve()` 额度口径不一致 → 统一 `effectiveQuotaBytes()`。
8. 微信支付 API 基地址未限制生产第三方主机 / `platform_serial` 非必填 → 已增加生产白名单与必填/算法/nonce 校验。
9. 历史已支付旧交易缺少履约证据 → 迁移标记 `LEGACY_UNVERIFIED`（`recovery_required`），不自动重放，交人工核验。

### B.6 测试现状（基线）

改造前本地完整测试集 613 项通过。新增 7 组 v3.2.6 集成测试（含并发子进程与临时触发器故障注入），最终本地完整测试集 **620 项通过、0 项失败**。

---

## C. 修改明细

| 文件路径 | 修改函数/内容 | 修改目的 | 关键逻辑 | 影响范围 |
|---|---|---|---|---|
| `app/Services/PaymentGatewayService.php` | `createTransaction()`、重构 `markPaid()`、新增 `retryFulfillment()`、`validateBusinessOrder()`、`performFulfillment()`、`recordValidationFailure()`、`recordRecoveryRequired()`、`recordRecoveryFailed()` 等 | 建立支付确认→订单核验→权益履约→状态确认→审计→异常恢复闭环 | 履约成功后才在事务内标 `paid`；严格校验用户/金额/币种/状态/配置/输入；事务回滚后区分校验失败与履约失败；重试幂等且不修改原始金额/币种/用户/渠道/支付状态 | 支付回调、演示确认、AI 订单、存储套餐、服务申请、后台恢复 |
| `app/Services/PaymentIntegrityException.php`（新增） | 异常类 | 区分业务校验失败并携带稳定错误码 | 继承 `HttpException`，含 `errorCode` | 调用方可按错误码返回/记录 |
| `app/Services/PaymentFulfillmentFailure.php`（新增） | 异常类 | 区分校验通过后的履约运行失败 | 继承 `RuntimeException` 包装底层异常 | 触发 `recovery_required` 路径 |
| `app/Services/WechatPayService.php` | `missingConfig()`、`assertConfigured()`、`apiBaseProblem()`、`assertApiBaseAllowed()`、`createNativeOrder()`、`verifyAndDecryptNotify()` | 加强微信支付配置与回调安全 | `platform_serial` 必填；生产只允许官方 HTTPS 根地址；拒绝 userinfo/query/fragment/非法主机端口；回调严格校验算法 `AEAD_AES_256_GCM`、nonce、序列号、商户号/AppID | 微信下单、支付设置保存、回调验签与解密 |
| `app/Controllers/BillingController.php` | `checkout()`、`confirmDemo()`、`notify()`、`notifyWechat()` | 修正下单金额与回调/确认安全，准确反馈履约状态 | AI 订单金额严格取 `price_cents`；确认仅限 demo 渠道；微信回调金额必须严格正整数、币种非空，传入期望值在锁内校验；忽略非成功状态并审计；履约待恢复时返回明确提示/响应 | 账单页面、演示确认、微信回调 |
| `app/Services/StorageQuotaService.php` | 新增 `effectiveQuotaBytes()`；`getQuota()`、`reserve()` 使用统一口径 | 统一套餐有效额度与过期回退计算 | 过期回退默认额度；免费/付费口径一致；`getQuota`/`reserve` 不再分叉 | 存储配额查询、上传预留 |
| `app/Controllers/Admin/PaymentSettingsController.php` | 保存校验逻辑 | 同步微信支付安全配置要求 | API 地址改用 `WechatPayService::apiBaseProblem()` 校验；开启 wechat 时 `platform_serial` 必填 | 后台支付接口设置 |
| `app/Controllers/Admin/PaymentTransactionController.php`（新增） | `index()`、`retry()` | 提供异常履约查询与受控恢复 | 管理员鉴权、筛选/分页、关联业务摘要与审计；重试前 CSRF 校验、调用 `retryFulfillment()`、写管理员审计 | 后台支付交易履约管理 |
| `app/Views/admin/payment-transactions.php`（新增） | 后台列表/筛选/重试表单 | 展示支付与履约分离状态、错误码、尝试次数与审计 | 所有输出 `e()` 转义；仅已支付未履约交易提供受控重试按钮与 CSRF | 后台界面 |
| `app/Views/admin/_nav.php` | 系统组导航 | 增加后台入口 | `payment-transactions` | 后台导航 |
| `app/routes.php` | 新增路由与 use | 暴露后台查询与重试接口 | `GET /admin/payment-transactions`、`POST /admin/payment-transactions/{tradeNo}/retry`，均挂 `admin` 中间件 | 路由 |
| `database/migrations/20261227_001_v326_payment_fulfillment.php`（新增） | 迁移 `20261227_001` | 持久化履约状态与关联索引 | 见 D 节 | 数据库结构（向前兼容） |
| `tests/integration/v326_payment_integrity_test.php`（新增） | 7 组集成测试 | 覆盖新业务闭环与回归 | PAY/AI/QUOTA/WX 矩阵、并发、故障注入、权限/CSRF/恢复 | 测试 |
| `tests/concurrency/payment-fulfillment.php`（新增） | 并发测试 CLI 辅助 | 模拟真实并发回调竞争 | 子进程持锁/并发调用 `markPaid()`，输出 JSON 供断言 | 测试辅助 |
| `tests/run.php` | 引入 v3.2.6 测试 | 纳入完整测试入口 | 在 v3.2.5 之后、结果输出前 require | 测试入口 |
| `app/bootstrap.php`、`.env.example`、`config/config.php` | 版本号同步为 `v3.2.6` | 候选版本基线一致 | 与 README/CHANGELOG/CURRENT_STATE 对齐；未创建正式 Tag | 版本信息 |
| `README.md`、`CHANGELOG.md`、`docs/CURRENT_STATE.md` | 产品与版本基线同步 | 准确描述支付真实状态与限制 | 明确候选版本、未联调、未发布、未部署、不代表生产收款获准 | 产品文档 |
| `docs/development/v3.2.6/00-payment-baseline-audit.md`（新增） | Stage 0 审计 | 记录真实基线、调用链与风险 | 只读审查产出 | 开发文档 |
| `docs/development/v3.2.6/FINAL-REPORT.md`（新增） | 最终报告 | 汇总证据与交付 | 本文件 | 开发文档 |

**未修改：** `PRODUCT_ROADMAP.md`、`AGENTS.md`（检查后确认长期战略与开发规则无需变更，未做无关改动）。

---

## D. 数据库变更

**新增迁移：** `database/migrations/20261227_001_v326_payment_fulfillment.php`
**迁移名称：** `payment_fulfillment_state`
**目标表：** `payment_transactions`（未删除历史交易、未修改历史金额/币种/用户/支付状态）

**新增字段：**
- `fulfillment_status ENUM('not_required','pending','processing','fulfilled','failed','recovery_required') NOT NULL DEFAULT 'pending'`
- `fulfillment_error_code VARCHAR(64) NULL`
- `fulfillment_error VARCHAR(500) NULL`
- `fulfillment_attempts INT UNSIGNED NOT NULL DEFAULT 0`
- `fulfilled_at DATETIME NULL`

**新增索引：**
- `idx_payment_fulfillment (fulfillment_status, status)`
- `idx_payment_provider_trade (provider, provider_trade_no)`

**数据兼容与回填：**
- 借助 `information_schema` 守卫实现可重复执行；已存在字段/索引会跳过。
- 历史 `status='paid' AND fulfillment_status='pending'` 的交易回填为 `fulfillment_status='recovery_required'`、`fulfillment_error_code='LEGACY_UNVERIFIED'`，**不自动重新履约**，避免对历史交易重复发放权益，需人工核验。
- 新交易默认 `pending`；无需业务履约的下单失败场景由代码置 `not_required`。
- 迁移文件内包含迁移前后检查 SQL 说明。
- 本地验证：`bin/test.sh` 执行全新数据库迁移并对同一数据库二次执行 `bin/migrate-v2.php`，日志显示 `20261227_001 payment_fulfillment_state 已执行，跳过`（幂等）；`jidian_test` 中字段/索引存在。

**回滚策略：**
- 本迁移为向前兼容增量字段/索引；应用回滚到 v3.2.5 代码时新增列可保留（旧代码忽略），不需要破坏性删除。
- 如需结构回滚（仅限无历史回滚后数据依赖时）：先停写并备份，确认无代码引用后删除两个新增索引与五个新增列；不得修改/删除历史支付记录或重置支付状态。具体 SQL 建议保留在迁移文件注释中，生产回滚必须经负责人审批。

---

## E. 测试证据

### E.1 完整测试（最终代码状态）

- 命令：`bash bin/test.sh`（自动重建 `jidian_test`、执行迁移两次、启动本地测试服务 8110 与 fake S3 8111、运行 `tests/run.php`）
- 结果：**通过 620，失败 0，EXIT=0**
- 日志：`/tmp/opencode/v326_test_final.log`
- 原有测试：613 项通过（全部保留，未删除/跳过/降低断言）
- 新增测试：7 组（v3.2.6 支付完整性），覆盖：
  - PAY-001/002/003/004/005/006/007/008/009/010（正常支付、交易不存在、业务订单缺失/用户错配/金额/币种/取消/状态非法、重复回调、并发回调）
  - AI-001/002/003/004/005/006/007（正常/重复/订单缺失/服务停用与缺失/输入损坏/任务创建失败事务回滚+恢复/并发唯一）
  - QUOTA-001..008（首次/续费/重复回调/降级/过期回退与口径一致/家族隔离/用户错配/并发幂等）
  - WX-001..012（离线验签/篡改/序列号/时间戳/AES 解密失败/商户号/API 地址生产白名单；HTTP 端到端合法/重放/金额/币种/商户号/非成功状态/数据库提交失败）
  - 后台恢复：普通用户 403、管理员查询、无 CSRF 419、带 CSRF 重试成功、审计记录
- 测试隔离：不访问真实微信支付网络；使用测试 RSA 密钥、测试平台公钥、测试 AES-256-GCM 数据；使用隔离测试数据库与临时 MySQL 触发器故障注入并在 `finally`/shutdown 清理。

**GitHub Actions CI 矩阵（验证提交 `b75ecd55df97d5ee3c5c94a37c536b05229018fc`，Run https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/52051700503）：** 全部 success — `tests (8.4, mysql:8.4)`、`tests (8.5, mysql:8.4)`、`tests (8.4, mariadb:11)`、`tests (8.5, mariadb:11)`、`load-matrix (8.4, mysql:8.4)`、`load-matrix (8.5, mariadb:11)`、`release_gate`。

### E.2 静态分析与安全检查

| 检查 | 命令 | 结果 |
|---|---|---|
| PHP 语法 | `php -l`（全部修改/新增 PHP 文件） | 通过 |
| PHPStan | `vendor/bin/phpstan analyse --no-progress` | **0 errors，EXIT=0**（日志 `/tmp/opencode/v326_phpstan_final.log`） |
| Secret Scan | `bash bin/secret-scan.sh` | **通过，未发现疑似凭据，EXIT=0**（日志 `/tmp/opencode/v326_secret_final.log`） |
| diff 检查 | `git diff --check` | **通过，EXIT=0** |
| 迁移幂等 | `bin/test.sh` 内两次迁移执行 | 通过，第二次跳过已应用迁移 |
| 数据库矩阵 | 本地 MySQL | **通过**；MariaDB 11 / PHP 8.5 CI 矩阵尚未在本地执行（等待 PR CI） |
| CI | GitHub Actions | **成功**：Run 52051700503（SHA `b75ecd55df97d5ee3c5c94a37c536b05229018fc`）全部 4 个测试矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）、2 个 load-matrix 与 release_gate 均 success；详见 H 节。真实 COS provider 测试仍为 NOT_RUN（未配置 COS secrets）。 |

---

## F. 支付履约验收

| 项目 | 验收结果 |
|---|---|
| 微信支付交易 | 交易与业务订单/用户/金额/币种/渠道交易号严格校验；履约成功后才标记 `paid`；非法回调不修改交易状态；数据库失败返回可重试 500 且事务回滚。源码与本地模拟测试通过；**真实商户联调未执行**。 |
| AI 服务订单 | 订单不存在/属主错配/金额错配/状态非法/服务停用或缺失/输入损坏均拒绝履约且交易保持 `pending`；正常支付创建唯一 AI Job 并记录 `task_id/payment_ref/paid_at`；并发/重复回调只创建一个 Job；任务创建失败事务回滚并进入 `recovery_required`，可受控重试恢复。 |
| AI Job | 业务订单行锁 + 条件更新 `WHERE id=? AND status='pending' AND task_id IS NULL` 影响行数校验；未依赖单纯 PHP 状态判断；并发测试验证唯一。 |
| 存储套餐 | 首次购买/续费/降级/过期回退/家族归属隔离/用户错配/非管理员越权均覆盖；重复与并发回调只顺延一次；过期套餐 `getQuota()`、`assertCanUpload()`、`reserve()` 口径统一。 |
| 异常恢复 | 校验失败写 `failed` + 错误码并保留 `pending`；履约运行失败写付款事实 `paid` + `recovery_required` + `FULFILLMENT_FAILED`；后台仅管理员可查询与受控重试，CSRF 校验、幂等、保留/追加审计、不修改原始金额/币种/用户/渠道/支付状态。 |
| 幂等 | 同一交易重复回调幂等返回；渠道交易号不得绑定其他交易；已支付交易渠道交易号不一致返回 `DUPLICATE_CALLBACK`；并发回调仅履约一次。 |
| 回调安全 | 平台证书序列号必须匹配且配置必填；时间戳窗口、签名校验、AES-256-GCM 算法/nonce/解密校验；金额为严格整数分比较、币种必须 CNY、商户号/AppID 一致；非 `SUCCESS` 状态不履约；API 基地址生产白名单、拒绝不安全 URL；敏感密钥不回显、不写日志。 |

---

## G. 剩余风险

- **P0：无。** 未发现仍会导致支付成功后静默不履约、重复履约、金额/币种校验缺失、事务不完整或密钥泄露的已确认缺陷。
- **P1（外部环境/授权缺口，非本轮代码未处理项）：** 微信支付仅完成协议适配与本地隔离测试，**尚未与真实微信商户完成联调**（真实商户号、真实平台证书轮换、真实回调网络、真实资金流程未验证）；生产商业化收款**未获授权**且默认关闭；生产部署未执行。该缺口需独立环境与负责人授权后验收。
- **P2：** 当前仅支持人民币 CNY，其他币种显式拒绝；未实现真实退款与自动资金补偿；履约异常仅支持管理员核验后受控重试；历史已支付旧交易迁移标记 `LEGACY_UNVERIFIED`，需要人工逐笔核验（不自动重放以免重复发放权益）。
- **P3：** 未执行真实微信商户端到端回归、真实证书自动轮换演练、MariaDB/PHP8.5 本地矩阵（由 CI 补证据）；腾讯云 COS Phase 2.2 真实环境验收仍是独立未完成任务（Fake COS 测试不等同真实 COS 验收）。

**真实商户联调状态：** 未执行（本环境无真实商户凭据，任务书禁止真实支付交易）。
**生产收款授权状态：** 未获授权（本轮未启用生产商业化开关，未修改生产配置/数据）。
**发布/部署状态：** 未发布正式版本，未部署生产。

---

## H. GitHub 交付

| 项 | 结果 |
|---|---|
| 分支 | `fix/v326-payment-integrity` |
| 最终提交 SHA | 代码/测试/文档验证提交 `b75ecd55df97d5ee3c5c94a37c536b05229018fc`（CI 全绿）；本报告追加 CI 结果后的文档更新提交与 PR 最新 HEAD 以 GitHub PR #25 页面为准 |
| PR 编号 | #25 |
| PR 地址 | https://github.com/yaoyongli1974-dotcom/yunxutai/pull/25 |
| CI 状态 | **成功**（验证提交 `b75ecd55df97d5ee3c5c94a37c536b05229018fc`）：Run https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/52051700503 — 4 个 tests 矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）全部 success；2 个 load-matrix success；release_gate success。历史 Run：① https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/52051643672（SHA `0d11039...`，failure：并发推送文档提交导致 gitleaks 扫描范围 `05d8b12^..b75ecd` 在旧 checkout 中缺少新提交，属 CI 并发/浅层时序问题，非代码或密钥泄露；已被后续 Run 取代）；② https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/52051681198（SHA `26ba818...`，报告更新时 queued，仅文档提交）。本报告 CI 证据更新提交仅改文档，其触发的最终文档 CI Run 状态以 PR #25 Checks 为准。 |
| 是否合并 | 否（仅创建 PR，等待负责人审查） |
| 是否创建 v3.2.6 Tag/Release | 否 |
| 是否部署生产 | 否 |

PR #25 已创建（OPEN，未合并）；本报告随 PR 更新补充 PR 编号、地址与 CI 运行地址。不会将“本地测试通过”描述为“真实商户联调通过”，也不会将“创建 PR”描述为“已合并/已发布/已部署”。
