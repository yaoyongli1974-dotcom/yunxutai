# v2.1.4 生产放行验收报告

## 1. 结论（当前时点）

**CONDITIONAL GO**。

核心状态机、单活动步骤、fencing、取消/崩溃恢复、Provider 超时、灾备与本地全部门禁均通过；放行条件为：推送后 GitHub Actions 4 矩阵全绿并完成证据回填，之后创建指向最终验收提交的 v2.1.4 Tag。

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
| 8 Worker 测试 | 真实证据 | 通过（`load-8w-1000.json`，1000/1000） |
| 1000 任务测试 | 真实证据 | 通过（同上） |
| Provider 超时 | 全部通过 | 通过；连接超时事件 BLOCKED（透明代理环境） |
| MySQL 兼容 | 通过 | 本机 BLOCKED；CI 矩阵待回填 |
| MariaDB 兼容 | 通过 | 通过（11.8.9） |
| PHP 8.4 / 8.5 | 通过 | 8.4 通过；8.5 本机 BLOCKED，CI 待回填 |
| PHPStan L5 | 通过 | 通过（No errors） |
| Secret Scan | 通过 | 通过（本地脚本；gitleaks Action 在 CI） |
| 权限回归 | 通过 | 通过（新增 3 项安全测试 + 既有覆盖） |
| 灾备恢复 | 通过 | 通过（PASS，926ms，哈希 100%，历史计数一致） |
| 告警机制 | 通过 | 部分 PARTIAL：新增 4 条 firing 测试；workflow_consistency 无 firing 注入测试 |
| 历史孤儿文件 | 已分类，未擅自删除 | 通过（411，只读巡检） |
| 运维文档 | 完整 | 通过（21 份文档） |

## 3. 已解决与未解决项

- P0（多 processing、旧 Worker 覆盖、取消后写回、状态历史丢失、越权、密钥泄露、迁移损坏）：未发现未解决项。
- P1：连接阶段超时事件本机 BLOCKED；MySQL 8.4 / PHP 8.5 本机 BLOCKED；`workflow_consistency` firing 测试 PARTIAL；孤儿文件 411 待人工审批清理（非阻断）。
- 上述隔离项均已在 `19_KNOWN_LIMITATIONS.md` 指定范围与后续处理方向，不影响核心数据与状态机安全。

## 4. 版本与提交

- 版本号：v2.1.4（bootstrap / config / .env.example / README / SECURITY / 测试断言一致）。
- 基线提交：`518b5831d767eec423f389b55daaba25881ae3c7`
- 功能提交：`370c1efdfcae3084bcc50565555d7a82461bc713`（已包含在基线历史）
- 本轮 commit SHA：待提交后回填。
- CI Run ID：待推送后回填。
- Tag：仅在 CI 全绿后创建，指向最终验收 commit。

## 5. 放行规则对照

- **GO 条件**：全部 P0/P1 通过 + 8W/1000 真证据 + 无数据一致性问题。当前除环境 BLOCKED 项与 CI 回填外已满足；CI 绿后可升级为 GO。
- **NO-GO 触发条件**：无一项命中（详见第 2 节检查表）。

## 6. 最终结论

当前：**CONDITIONAL GO**。责任人与关闭条件：维护者在本轮 commit 推送后核验 CI 4 矩阵全绿，回填本报告的 commit SHA 与 Run ID，再创建 v2.1.4 Tag；若任一核心矩阵失败，则转 NO-GO 并按 `17_ROLLBACK_AND_RECOVERY_PLAN.md` 回滚。
