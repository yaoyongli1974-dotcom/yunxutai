# v2.1.2 订单、支付、退款与账务一致性报告

## 1. 结论

本轮不扩展支付功能，仅治理既有 `ai_orders` 与通知/交付链路。既有实现已具备：订单幂等键、通知 dedupe_key、订单状态枚举、交付任务关联。本轮新增 **只读对账工具** `bin/order-reconcile.php`，不修改账务、不自动修复。

## 2. 现有实现（ALREADY_FIXED 证据）

- `database/schema.sql` `ai_orders`：`status ENUM('pending','paid','rejected','cancelled')`、`payment_ref`、`task_id`（关联 `ai_jobs`）、`paid_at`。
- 迁移 `20261127_*` / `20261128_*` 引入订单幂等键与通知去重列。
- `tests/run.php` P6：`10 个并发请求用同一幂等键创建订单只产生一条订单`、`通知去重` 测试通过。
- 既有 C 系列测试覆盖订单并发幂等与通知去重子进程。

## 3. 状态与幂等规则

| 规则 | 当前实现 |
|---|---|
| 已退款/取消订单不可重复交付 | `ai_orders.status` 终态为 rejected/cancelled；交付只由状态迁移路径触发 |
| 已取消订单重复交付 | 幂等键 + 状态检查阻止重复创建 |
| 支付回调重复扣款 | 订单幂等键 + `payment_ref` 唯一性约束（对账工具检查重复 payment_ref） |
| 服务交付幂等 | `task_id` 关联 + 通知 dedupe_key |
| 退款回调重复 | 本仓库无独立退款流水表，退款语义由 `ai_orders.status=rejected/cancelled` 与人工审核承载；重复状态更新不改变结果 |

## 4. 对账工具（新增，只读）

`php bin/order-reconcile.php` 检查项：

| 级别 | 检查 |
|---|---|
| error | `status=paid` 但 `paid_at` 为空 |
| error | 终态（rejected/cancelled）但 `paid_at` 非空（可能退款后未冲账） |
| error | `status=paid` 但 `price_cents=0` |
| error | `paid_at < created_at` |
| error | 重复 `payment_ref` |
| error | `task_id` 指向不存在的交付任务 |
| warning | `status=paid` 但无交付任务 |
| warning | 长时间停留在 `pending`（人工复核项） |

工具特性：只读 SQL，不写任何表；输出对账时间、应用版本、检查数量、差异明细；退出码 1 仅表示存在 error，warning 不阻断但需复核。任何自动修复账务的功能均未实现，需另行评审。

真实运行（测试库）：检查 1 条订单，0 error，0 warning，退出码 0。

## 5. 测试

- 既有 P6 并发幂等测试（10 子进程）继续通过。
- 新增对账工具本身为只读检查；差异场景通过构造数据后运行工具验证（人工核对输出），未修改既有订单测试。
- 主套件最终 169/169 通过。

## 6. 限制与未完成项

- 项目当前没有独立的 `payments`/`refunds`/账务流水表，因此无法对“外部支付流水 vs 内部账务”做强一致对账；本轮不对不存在的表做假设性实现。
- 金额校验仅覆盖订单自身字段（price_cents 与 paid/paid_at 一致性），未接入外部支付网关流水比对。
- 若后续引入真实支付网关，应追加外部流水表与只读对账维度，并重新评审。
