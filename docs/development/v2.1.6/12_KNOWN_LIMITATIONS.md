# 已知限制（12）

## 本轮引入/保留的限制

1. **出站策略覆盖范围**：`app/Core/Notify.php`（本地通知）、`app/Core/Kv/RespClient.php`（Redis）、`app/Api/WechatLogin.php`（固定微信官方 Endpoint）尚未迁移到 `ProviderNetworkPolicy`。前两者目标来自本地可信配置，后者为固定官方域名，但按任务书“全仓统一入口”的最终要求仍需在后续专项中收敛。
2. **非 443 端口**：统一策略对远程 HTTPS 仅允许 443；若未来 Provider 使用非标端口，需经安全评审后扩展策略，不得在客户端各自放行。
3. **图片格式**：仅校验 PNG/JPEG/GIF/WebP；AVIF/HEIC 不在现有上传白名单内，未支持。
4. **DNS 混合记录**：通过测试注入 resolver 确定性验证；真实公网 DNS 环境未做伪造声明。
5. **告警生产运行形态**：数据库状态机已实现并实测，但生产部署必须关闭旧式 `--state` 文件模式；该兼容路径仍保留给 v2.1.3~v2.1.5 脚本，仅建议用于单进程兼容场景。详见 `03_*.md`。
6. **审批令牌**：已数据库化并实现一次性消费、撤销与并发锁；v2.1.5 文件令牌兼容路径首次使用时也会登记为数据库消费记录。仍未提供管理员 UI 可视化审批队列（CLI 可查询）。
7. **容量/灾备**：1000 任务 / 8 Worker / 30 分钟长跑已在 MariaDB 11.8.9 真实隔离库完成并 PASS（1801 秒、47 轮、46656 任务、0 失败、P95 ≤116 ms、P99 ≤137 ms、Worker 崩溃注入生效、不变量全通过）；本地隔离库联合恢复已 PASS（演练报告 RPO 107 秒、CI 证据报告 RPO 1 秒、RTO 2 秒，目标 24h/4h），但生产异地备份与真实故障时间点 RPO 未复核；MySQL 8.4 未本地演练；超过 512 MiB 的 tar 因内存安全上限拒绝解压，需分片或流式校验后再纳入恢复。长跑明确未覆盖真实 Provider 超时、生产 Webhook 风暴、存储卷/磁盘/时间异常，详见报告 `not_exercised`。
7a. **告警并发证据边界**：20 进程并发使用真实 CLI 子进程与 MariaDB 11.8.9；未使用生产 Webhook 端点做多进程投递竞争，需在发布窗口补测。
8. **Provider 对账**：状态机、并发预约与人工对账已本地实测；真实 Provider 是否扣费、远端任务 ID 与 5xx 实际处理结果需生产凭证/对账接口验证。项目无余额/退款账本，`cost_status` 不生成用户账务流水。
9. **遗留 retryable 标志**：既有测试构造 `ProcessingException('server_error', …, true)` 并断言 `retryable=true`；本轮未修改该兼容标志，但实际重试决策由 `ProviderRequestRegistry::classify()` 覆盖，5xx 不会被自动重发。
10. **PHPStan 基线**：沿用现有 baseline 机制，本轮未新增 ignore 条目。
11. **发布门禁外部证据**：本地门禁 12 项检查 9 项 PASS，剩余 `gitleaks_evidence`、`four_matrix_ci`、`production_window` 因缺少真实 GitHub Actions Run ID / 四矩阵证据 / 生产变更单号而 FAIL；本轮未创建 Tag/Release。

## 明确未做的禁止操作（自查）
- 未重写 AI 工作流 / 文件存储 / 告警系统。
- 未用内存状态替代持久化状态。
- 未删除测试、未关闭 TLS、未启用任意 HTTP 内网 Provider。
- 未自动删除孤儿文件/历史备份/用户纪念资料。
- 未把 5xx 统一标记为可重试。
- 未在生产库做恢复试验、未修改用户隐私默认值。
- 未记录用户照片/音视频/纪念文字到普通日志。
- 未宣称未经实测的 RPO/RTO、未将 skipped 记为 PASS、未创建 Release。
