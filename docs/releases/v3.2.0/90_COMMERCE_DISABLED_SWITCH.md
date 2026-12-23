# 90 · 生产商业化关闭开关（v3.2.3 最小修复）

- 分支：`main`（基于 v3.2.0 提交 `90ce0fa077df04c32006da42f77d5b65e65f4b6f`）
- 目标：允许生产环境在未接入真实支付渠道时，显式关闭商业化入口启动应用，避免以 demo 支付冒充真实收款；基础纪念与家族记忆功能永久免费不受影响。

## 变更文件

- `config/config.php`：新增 `COMMERCE_ENABLED`（默认 `true`）；仅当 `APP_ENV=production && COMMERCE_ENABLED=true && PAYMENT_DRIVER=demo` 时继续 fail-closed 拒绝启动；`payment.commerce_enabled` 写入配置。
- `app/Controllers/BillingController.php`：所有入口（index/checkout/pay/confirmDemo/notify）调用 `assertCommerceAvailable()`，商业化关闭时返回 503；视图传 `commerceEnabled`。
- `app/Services/PaymentGatewayService.php::createTransaction()`：商业化关闭时拒绝创建交易（503）。
- `app/Views/billing/index.php`、`app/Views/pages/services.php`、`app/Views/manage/ai.php`：商业化关闭时隐藏付费/收银台表单并展示明确说明。
- `.env.example`：新增 `COMMERCE_ENABLED=true` 与生产说明。
- `tests/integration/v323_commerce_disabled_test.php` + `tests/run.php`：两项回归测试。

## 生产配置

生产未接入真实支付时应显式配置：

```env
COMMERCE_ENABLED=false
```

此时不得调用付费/收银台入口；免费纪念与家族功能不受影响。
