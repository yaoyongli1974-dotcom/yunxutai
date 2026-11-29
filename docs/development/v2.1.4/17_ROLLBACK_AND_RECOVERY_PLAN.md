# v2.1.4 回滚与恢复方案

## 1. 变更性质

本轮无新增数据库迁移、无表结构变更、无状态枚举变更。回滚主要是应用代码与配置回退，不需要数据回滚。

## 2. 代码级回滚（推荐）

1. 停止 AI Worker（`systemctl stop ai-workflow-worker`，或对应进程管理器）。
2. 将部署目录切换回 v2.1.3 的 commit `518b5831`（或 tag `v2.1.3`）后重启 Web/PHP-FPM。
3. 恢复 v2.1.3 的 `.env`（新增 `AI_PROVIDER_*` 项被忽略，v2.1.3 代码不读取）。
4. 检查 `php bin/doctor.php` 与 `php bin/migrate-v2.php --status` 正常。

兼容性说明：v2.1.4 写入的 `ai_workflow_steps` 数据完全沿用 v2.1.3 列与状态值；v2.1.3 代码可直接读取，无需清洗。

## 3. 数据级恢复（仅在数据损坏时）

1. 使用最近成功备份：`bin/restore-check.php` 验证 manifest HMAC 与密文完整性。
2. 在隔离库执行 `bin/restore-drill.php --backup=<备份> --database=<含 restore_drill 的独立库> --restore-dir=<独立临时目录> --recreate`，确认 PASS 后再按生产变更流程切换到恢复库。
3. 演练证据模板见 `12_BACKUP_RESTORE_VERIFICATION.md`；本轮实测恢复 926ms、文件哈希 100%、工作流与步骤历史计数一致。

禁止在生产库直接执行 DROP/TRUNCATE 或对本轮孤儿文件执行清理。

## 4. 向前修复而非数据回滚的情形

- 若发现某步骤因未知状态被 `assertSingleActiveStep()` 拒绝：先通过审计日志 `ai.workflow.illegal_step_state` 定位，不自动修正；由管理员经统一状态机（`applyStepTransition()`）人工处理，或按备份恢复。
- 若 Provider 超时参数导致任务积压：调大 `AI_PROVIDER_TOTAL_TIMEOUT` 或调小并发 Worker，无需回滚代码；总超时仍受步骤预算约束。
- 若告警阈值过敏感：通过 `ALERT_*` 环境变量调整，无需改代码。

## 5. 回滚后验证清单

- `bin/doctor.php` 退出 0、无阻断项。
- `bin/migrate-v2.php --status` 全部 applied。
- 随机抽查 3 条工作流：`status` 与步骤终态一致、步骤历史完整。
- Worker 单任务领取与 Web 手动执行各成功一次。

## 6. 禁止事项

- 不得为了回滚删除 v2.1.4 新增测试或降低断言。
- 不得删除孤儿文件、备份文件或修改历史档案。
- 不得先打 v2.1.4 Tag 再补验证。
