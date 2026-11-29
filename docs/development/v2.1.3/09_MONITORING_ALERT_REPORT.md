# Phase 4 · 生产监控与告警闭环报告

## 实现

- `app/Services/Monitoring/MetricsCollector.php`：只读采集 `bin/monitor-snapshot.php` 指标 + 系统指标（DB 状态/延迟、磁盘剩余、目录可写、最近备份时间、Worker 心跳、Provider 错误）+ 安全指标（登录异常、权限拒绝、文件完整性异常、工作流一致性异常、账务异常）。仅白名单数值字段，过滤用户内容/密钥/令牌。
- `app/Services/Alert/AlertChannelInterface.php`、`LogChannel.php`、`WebhookChannel.php`：通道由配置决定；Webhook 使用 HMAC 签名且不记录地址/密钥；LogChannel 以 JSONL 落盘形成送达证据。
- `app/Services/Alert/AlertDispatcher.php`：10 条规则（队列积压 P2、心跳/租约/失败率/Provider 连续失败/磁盘/备份陈旧/一致性 P1、账务/恢复演练 P0）；阈值全部配置化；去重键 sha256(rule) 前 16 位；持续时间门槛；observing 状态；失败重试 3 次；恢复通知；错误码白名单脱敏。
- `bin/alert-dispatcher.php`：`--snapshot/--state/--log/--channel`；发送失败退出 1，采集失败退出 2——不把发送失败当成功。
- `config/config.php` 新增 `monitoring` 配置节（环境变量覆盖，含阈值为 0 的正确处理）。

## 真实送达证据

`tests/monitoring/alert-closure.php` 通过真实 CLI 子进程 + 临时 state/log 验证 7 项：正常不告警、超阈值触发并送达（日志含 dedup_key 与 delivered=true）、同告警去重、恢复通知送达、通道失败重试 3 次且退出 1（核心 DB 查询仍成功）、敏感字段未进入日志、采集白名单。全部通过；总套件 194/194。

## 指标清单与阈值

queue_depth>100/5min(P2)；worker_heartbeat、lease_expired>0/5min(P1)；failure_rate>10%/10min(P1)；provider 连续失败≥5(P1)；磁盘<10%(P1)；备份>26h(P1)；一致性>0(P1)；账务>0(P0)；恢复演练失败(P0)。
