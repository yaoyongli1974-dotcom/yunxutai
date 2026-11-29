# 阶段 3：告警状态机与多进程并发一致性（专项 C）

## 状态：部分缓解（Webhook 出站安全已完成），核心并发状态机未实施

### 本轮完成
- `WebhookChannel` 统一接入 `ProviderNetworkPolicy`：URL 合法性、HTTPS 强制、DNS/IP 校验、目标 IP 固定、响应体上限、禁重定向、错误码脱敏。
- 修复 stream 路径未定义 `$http_response_header` 触发的 PHP Warning（原测试日志可见，现已消失）。

### 已核实的核心缺口（仍未解决）
- `AlertDispatcher` 仍以 `monitoring.state_file` JSON 文件保存状态；`loadState()` → 判断 → Webhook 投递 → `saveState()` 不是单一互斥事务。
- 数据库当前无 `alert_states` / `alert_deliveries` / outbox 表；无 `dedup_key` 唯一约束、无 `version` 乐观锁。
- 无 Outbox 模式，状态变更与待投递事件不具备事务一致性。
- 未实现死信、手动重投、手动关闭审计、投递积压的本地可视化。

### 本轮未运行/未验证
- 20 进程同告警触发/恢复/竞争、Webhook 投递竞争、监控命令 10 进程重复运行、事务故障注入、Worker 崩溃恢复均未执行。
- 测试目录 `tests/concurrency/` 中无告警并发用例。

### 后续实施前置条件
需要新增 Migration（告警状态表、投递表、Outbox），并按 dedup_key + version 原子状态转换改造；网络调用必须在数据库事务之外完成。

**判定：核心并发一致性未达成，列入发布阻断项。**
