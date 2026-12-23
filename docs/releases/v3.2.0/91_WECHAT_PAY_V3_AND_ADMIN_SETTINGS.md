# 91 · 在线商业化入口与微信支付 v3 Native 接口设置

- 目标版本：`v3.2.4`
- 范围：微信支付 v3 Native 扫码协议适配、回调验签/解密、后台支付接口设置、商业化入口收银台二维码与安全门禁。
- 真实支付状态：`NOT_RUN`（尚未提供微信支付商户凭据，未连接真实微信支付；不得宣称真实支付已验收通过）。

## 实现内容

### 1. 微信支付 v3 Native 服务
- 文件：`app/Services/WechatPayService.php`
- 能力：
  - `missingConfig()` / `isConfigured()` / `assertConfigured()`：配置完整性检查（AppID、mchid、32 字节 APIv3 密钥、商户证书序列号、商户私钥路径、平台公钥/证书路径、HTTPS 通知地址）。
  - `nativeOrderPayload()`：Native 下单 JSON 载荷（含 `time_expire`、分金额、回调地址）。
  - `buildAuthorization()`：`WECHATPAY2-SHA256-RSA2048` 请求签名。
  - `createNativeOrder()`：调用 `/v3/pay/transactions/native`，返回 `code_url`，失败 fail-closed（502），不泄露密钥。
  - `verifyAndDecryptNotify()`：校验 `Wechatpay-Timestamp/Nonce/Signature/Serial`，使用平台公钥 SHA256 验签，AES-256-GCM 解密 `resource`，校验 `mchid`/`appid`。
- 约束：无第三方 SDK 运行期依赖，私钥/PEM 仅从服务器本地文件读取。

### 2. 支付网关与回调
- `app/Services/PaymentGatewayService.php`：
  - `provider=wechat` 时要求配置完整，调用 Native 下单并保存 `wechat_code_url` 到交易 payload；下单失败将交易标记 `failed` 并记录审计。
  - 生产环境显式拒绝 `provider=demo`（403），禁止演示支付流入生产。
  - `provider=alipay` 等其他未接入渠道仍返回 409。
- `app/Controllers/BillingController.php`：
  - 收银台页面解析 `wechat_code_url`，使用本地 `QrCode::svg()` 生成微信支付二维码 SVG，不依赖第三方二维码服务。
  - 新增 `POST /payments/notify/wechat`：验签、解密、校验 `trade_state=SUCCESS`、交易存在、渠道匹配、金额一致后调用 `markPaid()` 幂等核销；返回微信要求 JSON 确认。
  - 回调不依赖 `commerce_enabled`，便于关闭入口后处理遗留订单回调。

### 3. 后台支付接口设置
- 新增：`GET/POST /admin/payment-settings`
  - 控制器：`app/Controllers/Admin/PaymentSettingsController.php`
  - 视图：`app/Views/admin/payment-settings.php`
  - 导航：`app/Views/admin/_nav.php`（系统 → 支付接口设置）
- 功能：
  - 可视化切换商业化入口（`payment.commerce_enabled`）与支付驱动（demo / wechat）。
  - 配置微信支付 v3：AppID、mchid、商户证书序列号、平台证书序列号、Notify URL、API 基地址、超时、商户私钥路径、平台公钥/平台证书路径、APIv3 密钥。
  - APIv3 密钥仅写不回显，落库前通过 `SecretBox` AES-256-GCM 加密；支持留空保持、勾选清除回退环境变量。
  - 保存前服务端校验：生产不得启用 demo；开启商业化 + wechat 时必须配置完整且文件可读、回调地址 HTTPS；保存写审计（不含密钥）。
- 设置持久化：`app/Core/Settings.php` 新增 `PAYMENT_KEYS` 白名单与 `payment.*` 配置合并；`app/helpers.php` 的懒加载白名单补充 `payment` / `payment.*`。

### 4. 配置模板与运维
- `.env.example` 新增 `WECHAT_PAY_*` 变量说明，默认仍 `PAYMENT_DRIVER=demo`、`COMMERCE_ENABLED=true`（本地/测试）。
- `bin/doctor.php` 新增生产支付配置检查：
  - 生产开启商业化但 `driver=demo` → 阻断；
  - 生产开启商业化且 `driver=wechat` 但商户配置不完整 → 阻断；
  - 配置完整时输出通过项。

### 5. 版本
- `APP_VERSION` 更新为 `v3.2.4`（`app/bootstrap.php`、`config/config.php` 默认值、`.env.example`）。

## 测试

- 新增：`tests/integration/v324_wechat_pay_test.php`（4 项）
  1. Native 下单载荷与 RSA 请求签名可验证。
  2. 回调平台签名验签 + AES-256-GCM 解密通过；伪造签名 401；商户号不匹配 400。
  3. 后台支付设置：权限/页面渲染、缺少配置 422、完整保存 302、APIv3 密钥加密落库且页面不回显。
  4. 微信配置缺少时下单 503、生产禁止 demo。
- 既有测试更新：`tests/integration/v310_search_payment_test.php` 将“未接入渠道拒绝”样本改为 alipay（wechat 已实现但需完整配置）。
- 本地结果：`TEST_DB=jidian_test_v324e TEST_PORT=8254 FAKE_S3_PORT=8255 bash bin/test.sh` → 通过 611，失败 0。
- PHPStan Level 5：通过（后续复跑确认）。

## 生产启用清单（待负责人完成）

1. 在微信支付商户平台开通 Native 支付并配置回调域名/HTTPS。
2. 将商户私钥、平台公钥/平台证书放到服务器受限目录（建议 0600，仅运行用户可读），不要提交 Git。
3. 在后台「支付接口设置」填写参数并保存；确认 APIv3 密钥已加密显示。
4. 先保持 `COMMERCE_ENABLED=false`，完成配置后由管理员开启商业化并执行真实小额支付验收（当前 `real_payment_verified=false`）。
5. 在真实回调验收前，不得宣称真实支付已上线可用。

## 安全说明

- 不会将 demo 支付用于生产；二维码仅由服务端向微信下单后返回的 `code_url` 生成。
- 回调必须验签 + 解密 + 金额/渠道/交易单校验，幂等核销。
- 密钥不写日志、不回显页面、不进入 Git；APIv3 密钥使用 SecretBox 加密。
