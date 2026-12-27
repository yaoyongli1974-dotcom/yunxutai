# v3.2.6 Stage 0：支付链路基线审计（只读）

> 任务：YXT-V3.2.6-PAYMENT-INTEGRITY-01
> 审计日期：2026-12-27
> 审计范围：当前仓库真实代码（未修改任何业务代码，仅新增本文档）
> 状态口径：Implemented ≠ Verified ≠ Released

## 1. 代码基线

| 项 | 值 |
|---|---|
| 基线分支 | `main` |
| 基线提交（开始 HEAD） | `cbf4426bfd91fdc04c4597d4d5b95a28725b2c2a` |
| `origin/main` | `cbf4426bfd91fdc04c4597d4d5b95a28725b2c2a`（一致，未前进） |
| v3.2.5 Tag | 指向 `cbf4426bfd91fdc04c4597d4d5b95a28725b2c2a` |
| 工作分支 | `fix/v326-payment-integrity` |
| 工作区 | 开始时干净（`git status --short` 为空） |
| PHP | 8.4.29（CLI）；CI 矩阵 PHP 8.4 / 8.5 × MySQL 8.4 / MariaDB 11 |
| 测试入口 | `bin/test.sh` → 重建 `jidian_test` → `bin/migrate-v2.php` ×2 → `php tests/run.php` |
| 数据库迁移 | `database/migrations/` 29 个迁移，最新 `20261219_002_cos_multipart_business_fields` |
| 相关历史提交 | `e95efb9 feat(payment): 接入微信支付 v3 Native 并增加后台支付接口设置`；`130569b fix(commerce): 支持生产显式关闭商业化入口并保留支付 fail-closed` |

## 2. 支付模块架构（真实文件与职责）

| 文件 | 职责 |
|---|---|
| `app/Services/PaymentGatewayService.php` | 创建支付交易、demo 回调验签、`markPaid()` 核销与业务履约（AI 单 / 存储套餐 / 服务申请） |
| `app/Services/WechatPayService.php` | 微信支付 v3 Native 下单载荷、商户 RSA-SHA256 请求签名、回调验签 + AES-256-GCM 解密、平台公钥/证书加载 |
| `app/Controllers/BillingController.php` | `/billing` 账单中心、`/billing/checkout` 下单、`/billing/pay/{tradeNo}` 收银台、demo 确认、`/payments/notify/{provider}` 回调 |
| `app/Controllers/Admin/PaymentSettingsController.php` | 后台支付接口设置（商业化开关、驱动、微信商户参数、APIv3 密钥只写不回显 + 加密落库） |
| `app/Services/StorageQuotaService.php` | 存储套餐配置、配额读取/上传校验/预留、`applyPlan()` 套餐履约 |
| `app/Models/AiOrder.php` | AI 付费订单读取/创建/更新（`pending/paid/rejected/cancelled`） |
| `app/Models/AiJob.php` | AI 任务创建（`ai_jobs`），无幂等唯一键 |
| `app/Models/AiService.php` | AI 服务目录（`slug / price_cents / enabled`） |
| `app/Controllers/Admin/AiOrderController.php` | 后台人工确认收款 / 驳回 AI 订单（独立于在线支付核销的并发路径） |
| `config/config.php` | `payment.driver / commerce_enabled / webhook_secret / wechat.*` 与 `quota.*` 配置 |
| `database/schema.sql` + `database/migrations/20261209_013_payments_and_quotas.php` | `payment_transactions`、`storage_quotas` 表结构；`ai_orders` / `ai_jobs` / `service_requests` 见 schema.sql |
| `bin/order-reconcile.php` | 只读账务对账（`ai_orders` 状态/支付引用/交付引用），不修改数据 |
| `app/Core/Audit.php` | 审计日志（脱敏脱敏键、写入 `audit_logs`，失败不中断业务） |
| `app/Core/Settings.php` | `platform_settings` 白名单覆盖配置，支持 `enc:v1:` 加密值 |

### 路由

- `POST /payments/notify/{provider}` → `BillingController::notify`（`wechat` 走 `notifyWechat`，其余仅非生产 demo）
- `GET /billing`、`POST /billing/checkout`、`GET /billing/pay/{tradeNo}`、`POST /billing/pay/{tradeNo}/confirm-demo`
- 后台：`GET/POST /admin/payment-settings`

## 3. 数据库表关系

| 表 | 关键字段 | 关系 / 说明 |
|---|---|---|
| `payment_transactions` | `trade_no`(UNIQUE)、`user_id`、`family_id`、`memorial_id`、`biz_type` ENUM(`ai_order`,`storage_plan`,`service_request`)、`biz_id`、`provider` ENUM(`demo`,`wechat`,`alipay`)、`amount_cents` INT UNSIGNED、`currency` VARCHAR(8) 默认 CNY、`status` ENUM(`pending`,`paid`,`failed`,`refunded`,`closed`)、`provider_trade_no`、`payload_json`、`paid_at` | `user_id` → `users.id` RESTRICT；`storage_plan` 的 `biz_id` 恒为 0，套餐/空间归属仅存 `payload_json`（`owner_type`/`owner_id`/`plan_slug`）；**无履约状态字段、无业务订单外键/唯一履约记录** |
| `ai_orders` | `memorial_id`、`user_id`、`service_slug`、`price_cents`、`input_json` JSON、`status` ENUM(`pending`,`paid`,`rejected`,`cancelled`)、`task_id` → `ai_jobs.id` SET NULL、`payment_ref`、`idempotency_key`(UNIQUE) | `payment_ref` 无唯一约束；`status='paid'` 与 `task_id` 一一对应 |
| `ai_jobs` | `memorial_id`、`user_id`、`service_slug`、`status`、`input_json`、`cost_cents` | 无与 `ai_orders.id` 的唯一关联字段（仅 `ai_orders.task_id` 单向引用） |
| `storage_quotas` | `owner_type` ENUM(`user`,`family`)、`owner_id`、`plan_slug`、`quota_bytes`、`used_bytes`、`expires_at`；UNIQUE(`owner_type`,`owner_id`) | 无履约记录表；续费/降级/过期逻辑集中在 `StorageQuotaService` |
| `storage_reservations` | `reservation_key`(UNIQUE)、`owner_type`、`owner_id`、`bytes`、`status`(`held/committed/released`)、`expires_at` | 上传预留 |
| `service_requests` | `user_id`、`quoted_price_cents`、`status` ENUM(`new`,`contacted`,`closed`)、`handled_at` | 人工服务申请，支付成功后置 `closed` |
| `audit_logs` | `action`、`target_type`、`target_id`、`meta`、`actor_user_id` | 审计追踪 |

## 4. 支付调用链（真实实现）

```text
用户购买服务
  └─ BillingController::checkout()                         app/Controllers/BillingController.php:48
       ├─ 校验 commerce_enabled / CSRF / 用户归属
       ├─ ai_order: 校验 AiOrder 属主与 pending
       ├─ service_request: 校验申请人/状态/后台报价，复用 pending 交易
       └─ storage_plan: 校验套餐价格、家族管理员权限
  └─ PaymentGatewayService::createTransaction()            app/Services/PaymentGatewayService.php:23
       ├─ 校验 commerce_enabled / biz_type / amount>0 / provider 可用
       ├─ INSERT payment_transactions(status=pending, currency=CNY)
       └─ wechat: WechatPayService::createNativeOrder()    app/Services/WechatPayService.php:100
            ├─ nativeOrderPayload()（金额、CNY、out_trade_no、notify_url）
            ├─ buildAuthorization()（商户 RSA-SHA256）
            └─ curl HTTPS（CURLOPT_SSL_VERIFYPEER=true, FOLLOWLOCATION=false）
            └─ 失败：status 置 failed（仅 pending），返回 502/上游错误
用户扫码付款
微信回调
  └─ POST /payments/notify/wechat → BillingController::notifyWechat()   app/Controllers/BillingController.php:219
       ├─ WechatPayService::verifyAndDecryptNotify()       app/Services/WechatPayService.php:208
       │    ├─ 校验 3 个验签头齐全、时间戳 ±300s、平台序列号（仅当配置了 platform_serial）
       │    ├─ openssl_verify(签名原文, 平台公钥) ← 失败抛 401，不继续
       │    ├─ AES-256-GCM 解密 resource（APIv3 Key 必须 32 字节）
       │    └─ 校验 mchid/appid（仅当配置非空时）
       ├─ trade_state !== SUCCESS → 200 忽略
       ├─ out_trade_no 非空 → findByTradeNo()（无锁读取）
       ├─ tx.provider === wechat
       ├─ amount.total === tx.amount_cents（未校验 currency）
       └─ PaymentGatewayService::markPaid(trade_no, transaction_id, notify_meta)  app/Services/PaymentGatewayService.php:154
            └─ Db::transaction()
                 ├─ SELECT payment_transactions ... FOR UPDATE
                 ├─ status=paid → 直接返回（幂等；不校验 provider_trade_no）
                 ├─ status!=pending → 409
                 ├─ UPDATE status=paid, provider_trade_no, paid_at WHERE status=pending
                 ├─ storage_plan → StorageQuotaService::applyPlan(owner_type, owner_id, plan_slug)
                 │                   （payload 缺失时默认 user/交易用户 + family_plus，无金额/归属校验）
                 ├─ ai_order → AiOrder::find(biz_id)（无锁）
                 │              if (order!==null && status==='pending') { service+input 合法则 AiJob::create + UPDATE ai_orders SET paid }
                 │              条件不满足时静默跳过，交易仍保持 paid
                 ├─ service_request → SELECT service_requests FOR UPDATE；缺失 404；否则置 closed
                 ├─ Audit::log('payment.paid', ...)
                 └─ COMMIT
            ├─ 事务提交后：ai.sync=true 时 AiStudioService::process(jobId)（异常吞掉）
  └─ 响应：HttpException → 其状态码；\Throwable → 500
```

### 事务边界

- 唯一事务：`PaymentGatewayService::markPaid()` 内部 `Db::transaction()`（`app/Core/Db.php:100` 简单 begin/commit/rollBack，无嵌套/保存点）。
- `StorageQuotaService::applyPlan()` 检测 `$pdo->inTransaction()` 后复用外层事务。
- `AiStudioService::process()` 在事务提交后执行，失败不回滚支付。
- 微信回调中的 `findByTradeNo()`、金额比较在事务之外（TOCTOU）。
- 校验失败/履约异常时整个事务回滚，付款成功事实可能随回滚丢失；异常仅返回 HTTP 错误，无持久化故障记录。

### 幂等现状

| 层 | 现状 | 缺口 |
|---|---|---|
| 支付交易 | `SELECT ... FOR UPDATE` + `UPDATE ... WHERE status='pending'` | 重放 `paid` 时不核对 `provider_trade_no`；不存在履约状态/次数；`markPaid` 无 provider 校验 |
| AI Job | 依赖交易状态 + `ai_orders.status='pending'` 条件更新 | `markPaid` 未锁 `ai_orders` 行；`AiOrderController::confirm` 与支付回调可并发；条件更新失败未检查；无唯一约束 |
| 存储套餐 | 依赖交易状态 | payload 缺失时默认 `family_plus`；无套餐价格/归属核验；无独立履约记录 |
| 微信回调 | 交易状态幂等重放 | 重复回调返回成功 OK，但未验证金额/币种/交易号一致性在锁内 |

## 5. 状态机（现状）

- 支付交易：`pending → paid / failed / closed / refunded`（无自动关闭/过期处理）
- AI 订单：`pending → paid / rejected / cancelled`（paid 即视为已创建任务）
- 服务申请：`new → contacted / closed`
- 存储配额：`plan_slug + expires_at`（过期在读取/预留时回退免费额度，但数据库行保留旧 `plan_slug`/`quota_bytes`）
- **支付成功与履约成功未分离**：交易 `status='paid'` 即被当作"已履约"。

## 6. 风险清单（需要修复的具体问题）

### P0（阻断）

1. **支付成功但业务履约静默丢失**：`markPaid()` 先将交易置 `paid`，AI 订单不存在/非 pending/服务缺失/`input_json` 损坏时静默跳过，交易仍 `paid`，无失败记录与恢复入口（`PaymentGatewayService.php:193-214`）。
2. **缺少业务订单一致性校验**：`markPaid()` 未校验 AI/服务申请订单的用户归属、金额、币种、状态合法性；`storage_plan` 不校验 payload 归属、套餐价格（`payload` 缺失时默认给交易用户开通 `family_plus`）。
3. **AI 履约并发可产生重复 Job**：支付核销未锁定 `ai_orders` 行，且未检查 `ai_orders` 条件更新影响行数；与 `AiOrderController::confirm()` 并发或回滚边界下可创建多个 `ai_jobs`。
4. **支付状态与履约状态耦合**：无独立履约状态/失败原因/重试次数/审计恢复路径，无法区分"已付款未履约/履约失败"。
5. **微信回调币种未校验**：只校验 `amount.total`，未校验 `amount.currency` 与本地 `currency`（且未显式要求 CNY）；TOCTOU 检查在事务外。

### P1（重要）

6. **API 地址可被任意自定义**：`WechatPayService::createNativeOrder()` 直接使用配置 `api_base`；后台仅校验 `https` 前缀，生产未限制允许主机，未拒绝 URL userinfo 段（`WechatPayService.php:111`，`PaymentSettingsController.php:97-101`）。
7. **平台证书序列号校验可被跳过**：`platform_serial` 为空时 `verifyAndDecryptNotify()` 不校验 `Wechatpay-Serial`；`missingConfig()` 也不要求配置该项（`WechatPayService.php:225-228`）。
8. **回调重放未核对 `provider_trade_no`**：已支付交易重放直接返回，未校验本次回调交易号与已记录交易号一致；`provider_trade_no` 无查询索引/冲突保护。
9. **履约失败无受控恢复入口**：后台无支付交易/履约异常查询、失败原因查看、受控重试与审计。
10. **`applyPlan()` 与 `getQuota()/reserve()` 额度口径不一致**：`getQuota` 按当前套餐配置计算（`planQuotaBytes`），`reserve` 直接使用存储列 `quota_bytes`；套餐配置调整后两者不一致。
11. **事务异常导致付款事实丢失**：履约异常时整个事务回滚，交易仍 `pending` 且无失败落盘；真实已付款事实只能依赖微信重试，缺少 `RECOVERY_REQUIRED` 持久化。

### P2（改进）

12. `markPaid()` 无 `expectedProvider` / `expectedAmount` / `expectedCurrency` 锁内校验；demo 确认未校验交易 `provider === 'demo'`。
13. `checkout` 中 AI 订单金额使用 `max(100, price_cents)` 可能与应用订单金额不一致。
14. `verifyAndDecryptNotify()` 未校验 `resource.algorithm`、nonce 合法性。
15. `notifyWechat` 对非 `SUCCESS` 状态直接 200 忽略，缺审计记录；`commerce_enabled=false` 时已有 pending 交易回调策略未文档化。
16. 后台支付设置页面显示 APIv3 密钥末 4 位（符合现有测试，不属完整回显，保留）；路径字段仅做长度/换行校验，未限制目录（后续治理项）。
17. `bin/order-reconcile.php` 未覆盖 `payment_transactions` 与履约一致性。

### 测试现状

- 现有支付相关测试：`tests/integration/v324_wechat_pay_test.php`（Native 载荷/请求签名、回调验签+AES 解密+伪造签名/商户号拒绝、后台设置校验与密钥加密、缺少配置拒绝下单/生产禁 demo）、`v240_eleven_features_test.php`（demo 回调签名、核销升级配额/AI 订单、幂等重放）、`v250_closure_batch4a_test.php`（服务申请支付关闭+幂等）、`v250_closure_batch5_test.php`（套餐续费/降级）、`v310_search_payment_test.php`（渠道拒绝/默认 demo）、`v323_commerce_disabled_test.php`（商业化关闭）。
- **缺口**：无业务订单缺失/用户不匹配/金额不匹配/币种不匹配/已取消/过期测试；无 AI Job 并发/重复/失败恢复测试；无存储套餐并发/家族归属/重复回调测试；无微信回调币种/商户号/序列号/时间戳/API 地址伪造/响应丢失测试；无履约状态与后台恢复测试。

## 7. 修复方向（进入 Stage 1 起实施）

1. 新增迁移：`payment_transactions` 增加独立履约字段（`fulfillment_status`、`fulfillment_error_code`、`fulfillment_error`、`fulfillment_attempts`、`fulfilled_at`）与查询索引；历史已支付交易标记为需人工核验，不自动重放履约。
2. 重构 `PaymentGatewayService::markPaid()`：锁内校验 → 业务订单核验 → 原子履约 → 更新履约状态与支付状态 → 审计；异常分类：校验失败不得标记 PAID，履约运行失败回滚后记录 `recovery_required` 保留支付事实。
3. AI 履约：行锁 `ai_orders` + 状态/归属/金额/服务启用/输入校验 + 条件更新影响行数检查，保证单 Job。
4. 存储套餐：payload 严格校验（主体与交易一致、套餐存在且价格匹配），统一 `getQuota/reserve` 有效额度口径；支付级幂等由交易锁与履约状态保证。
5. 微信回调安全：锁内校验商户订单号/金额/币种/商户号/AppID/平台序列号/算法；`api_base` 生产强制官方 HTTPS 主机、拒绝 userinfo/非 HTTPS。
6. 新增后台支付交易与履约异常查询/受控重试（管理员鉴权 + CSRF + 审计）。
7. 补齐 Stage 8 测试矩阵，不跳过原有完整测试集与 CI 门禁。
8. 同步 README/CHANGELOG/CURRENT_STATE/PRODUCT_ROADMAP/AGENTS 与最终报告。
