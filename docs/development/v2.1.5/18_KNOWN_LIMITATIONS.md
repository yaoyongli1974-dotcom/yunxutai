# 已知限制（18）

1. **DNS 时间边界**：PHP 流套接字 DNS 解析由 libc 控制，无法严格纳入 deadline；不宣称总超时完全覆盖 DNS。
2. **建连超时本地不可复现**：本地透明 TCP 代理使真实 connect timeout 场景 BLOCKED（沿用 v2.1.4 记录）；代码路径存在，CI/生产需另验。
3. **Provider 幂等**：无官方稳定幂等键；结果不确定请求保持不可重试与可追踪状态，不伪造成功；真实账单对账未执行。
4. **Webhook 传输**：本地无 curl，实测走 stream 回退；curl 路径仅在 CI 矩阵验证。生产地址投递未执行。
5. **告警指标命名**：既有指标名沿用，任务书列举的部分名称（如 `storage_hash_mismatch`）尚未作为独立指标实现；相关异常通过文件审计报告与 `workflow_consistency_anomalies` 体现。
6. **文件审计口径**：新旧扫描器范围不同，453（旧）与 415（新）不可直接比较；D 类 909 个备份/原始副本未计入孤儿。
7. **路径穿越防护**：既有下载/删除路径仍以 `..`/前导 `/` 子串判断为主；隔离工具使用 realpath 包含校验。未全面改造既有路径。
8. **签名媒体 URL**：仅绑定 `media.visibility` 与 TTL，不重新校验纪念馆后续状态变化。
9. **备份 RPO**：工具不自动判定 RPO 达标；生产 RPO/RTO 未量化。
10. **本地环境**：无 MySQL 8.4、无 PHP 8.5、无 Gitleaks 二进制、无生产访问；相关项标 BLOCKED/NOT_RUN，不伪造通过。
11. **永久删除**：未纳入本轮自动化；隔离保留期与二次审批流程需管理制度配套。
12. **restore-drill migration 阶段**：仍主要依赖既有检查逻辑，本轮演练输出 ok，但未增强其失败判定算法。

---

## CI 实跑回填（2026-11-29）

GitHub Actions `CI` 运行 `46250803965`（push 事件，head commit `9d76929b6e4560841c98f21344b8642a7a2aae57`），`conclusion=success`。Job 结论：

- `tests (8.4, mysql:8.4)` — success
- `tests (8.5, mysql:8.4)` — success
- `tests (8.4, mariadb:11)` — success
- `tests (8.5, mariadb:11)` — success
- `load-matrix` — skipped（该 job 仅在 `workflow_dispatch` 触发，属容量验证，非四矩阵门禁）

每个 `tests` job 均执行 gitleaks、`bin/secret-scan.sh`、PHP/JS 语法检查、PHPStan level 5、247 项集成测试、迁移状态与可重复执行、Doctor，全部通过。四矩阵门禁已完成；`load-matrix` 容量验证待发布窗口以 `workflow_dispatch` 触发。
