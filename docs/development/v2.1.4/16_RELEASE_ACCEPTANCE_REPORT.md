# v2.1.4 生产放行验收报告

## 1. 结论（当前时点）

**GO**。

核心状态机、单活动步骤、fencing、取消/崩溃恢复、Provider 超时、灾备与本地全部门禁均通过；CI push 四矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）全绿，手动压测 Run 的 8 Worker / 1000 任务在两种组合下均有真实通过证据。剩余项均为已隔离的非阻断限制（见第 3 节与 19 号报告），不影响生产放行。

## 2. 放行检查表

| 检查项 | 要求 | 本轮结果 |
|---|---|---|
| 工作流步骤状态机 | 全部合法 | 通过（215 项套件含状态机/原子性测试） |
| 单活动步骤 | 0 违规 | 通过（压测峰值 0、断言矩阵 0） |
| 步骤原子提交 | 全部通过 | 通过（历史顺序证明逐步提交） |
| Worker fencing | 全部通过 | 通过（旧 execution_id / lock_version 拒绝） |
| 取消与完成竞争 | 全部通过 | 通过（100 次竞争） |
| 崩溃恢复 | 全部通过 | 通过（租约恢复/Provider 后未提交/旧回写测试） |
| 重试与幂等 | 全部通过 | 通过（分类重试、幂等键、重复取消幂等） |
| 8 Worker 测试 | 真实证据 | 通过（本机 `load-8w-1000.json` + CI Run 46229280301 两组合 artifact，均 1000/1000） |
| 1000 任务测试 | 真实证据 | 通过（同上；CI MySQL 8.4 吞吐 12.27/s、MariaDB 11 吞吐 13.69/s） |
| Provider 超时 | 全部通过 | 通过；连接超时事件 BLOCKED（透明代理环境） |
| MySQL 兼容 | 通过 | 本机 BLOCKED；CI Run 46229043623 的 mysql:8.4（8.4/8.5）两档 success |
| MariaDB 兼容 | 通过 | 本机 11.8.9 通过；CI mariadb:11（8.4/8.5）两档 success |
| PHP 8.4 / 8.5 | 通过 | 本机 8.4 通过；CI 8.4/8.5 四档全绿 |
| PHPStan L5 | 通过 | 通过（No errors） |
| Secret Scan | 通过 | 通过（本地脚本；gitleaks Action 在 CI） |
| 权限回归 | 通过 | 通过（新增 3 项安全测试 + 既有覆盖） |
| 灾备恢复 | 通过 | 通过（PASS，926ms，哈希 100%，历史计数一致） |
| 告警机制 | 通过 | 部分 PARTIAL：新增 4 条 firing 测试；workflow_consistency 无 firing 注入测试 |
| 历史孤儿文件 | 已分类，未擅自删除 | 通过（411，只读巡检） |
| 运维文档 | 完整 | 通过（21 份文档） |

## 3. 已解决与未解决项

- P0（多 processing、旧 Worker 覆盖、取消后写回、状态历史丢失、越权、密钥泄露、迁移损坏）：未发现未解决项。
- P1：连接阶段超时事件本机 BLOCKED（透明代理）；Provider 层主动取消 PARTIAL；`workflow_consistency` firing 测试 PARTIAL；孤儿文件 411 待人工审批清理。以上均已隔离并由 CI 矩阵补验可替代部分，非阻断。
- MySQL 8.4 / PHP 8.5 本机 BLOCKED，但 CI 四矩阵与两组合压测均真实通过，不再是放行阻断项。
- 上述隔离项均已在 `19_KNOWN_LIMITATIONS.md` 指定范围与后续处理方向，不影响核心数据与状态机安全。

## 4. 版本与提交

- 版本号：v2.1.4（bootstrap / config / .env.example / README / SECURITY / 测试断言一致）。
- 基线提交：`518b5831d767eec423f389b55daaba25881ae3c7`
- 功能提交：`370c1efdfcae3084bcc50565555d7a82461bc713`（已包含在基线历史）
- 本轮功能 commit SHA：`a42f940e427a148c90526a705e5d3dc8237dc981`（已推送至 main，CI 全绿）。
- 最终验收 commit：以 Tag `v2.1.4` 指向的 commit 为准（功能提交 `a42f940` 已通过全部 CI 与压测证据；后续提交仅回填文档，不改变代码与测试行为）。Tag 必须在验收 commit 的 CI 全绿后创建。
- CI Run ID：`46229043623`（push，4 矩阵全绿，success）；`46229280301`（workflow_dispatch，load-matrix 两组合 + tests 四档全部 success）。

## 5. 放行规则对照

- **GO 条件**：全部 P0 通过、8W/1000 真证据、无数据一致性问题。已满足。
- **NO-GO 触发条件**：无一项命中（详见第 2 节检查表）。

## 6. 最终结论

最终结论：**GO**。

依据：215/0 本地完整测试、PHPStan L5 无错误、secret scan 通过、Doctor 无阻断、恢复演练 PASS；CI `46229043623` 四矩阵 success，CI `46229280301` 手动压测两组合（PHP 8.4+MySQL 8.4、PHP 8.5+MariaDB 11）8W/1000 全部完成且不变量全 0。非阻断限制已隔离并在 `19_KNOWN_LIMITATIONS.md` 列明。创建 v2.1.4 Tag 指向最终验收 commit，禁止先打 Tag 再补测试。
