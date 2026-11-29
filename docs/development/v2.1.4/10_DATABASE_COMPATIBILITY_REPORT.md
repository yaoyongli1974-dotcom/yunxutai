# v2.1.4 数据库兼容性与迁移报告

## 1. 结论：本轮不新增迁移

本轮全部变更为 PHP 逻辑、配置与测试；既有 `ai_workflow_steps` 表已包含 `step_attempt`、`execution_id`、`step_error_code`、`step_updated_at`（`database/migrations/20261128_006_ai_workflow_step_state_machine.php`），唯一键 `(workflow_id, step_no)` 已存在。无需为版本号创建空迁移，也无需重建步骤表。

- 迁移总数保持不变：`jidian_test.schema_migrations` 39 行，最高版本 `20261129_001`。
- 证据：`storage/logs/v214/baseline-migrations.txt`（基线快照）与 `php bin/migrate-v2.php --status` 输出。

## 2. 实际验证

| 项目 | 结果 | 证据 |
|---|---|---|
| 全新数据库迁移（`--fresh --demo`） | 通过；四档压测库均从空库建成 | `storage/logs/v214/install-*.log` |
| v2.1.3 库升级 | 通过；主测试库 `jidian_test` 保持原数据，状态机代码直接在旧表结构上运行并通过全部测试 | `storage/logs/v214/tests-final5.log` |
| 重复执行迁移 | 通过：`php bin/migrate-v2.php` 两次后 `--status` 全部 applied | 本轮命令输出 |
| Doctor | 退出 0，无阻断项（3 条环境警告：APP_DEBUG=true、APP_ENV=local、未配置备份密钥） | `storage/logs/v214/doctor.log` |
| 恢复库中迁移状态 | 通过：恢复演练阶段 `migration_status` ok | `/tmp/yunxutai-restore-drill-v214/restore-drill-report.md` |
| 旧数据读取 | 通过：恢复演练业务统计一致（工作流 554、步骤 1662、状态历史 876、步骤转换 1142） | `storage/logs/v214/restore-drill-workflow-history.txt` |

## 3. 兼容性边界

- SQL 仅使用 MySQL 8.4 / MariaDB 11 共同支持的语法：`SELECT ... FOR UPDATE`、CAS `UPDATE ... WHERE ...`、普通索引、`ENUM`。
- 未引入生成列、部分索引、触发器或 CHECK 约束。
- `ai_workflows.status` 枚举未改动；`ai_workflow_steps.status` 枚举沿用 9 个既有值。
- 单活动步骤由行锁 + 事务 + 应用层 `assertSingleActiveStep()` 保证，未依赖数据库部分唯一索引（避免引擎差异）。

## 4. 环境限制

本机只有 MariaDB 11.8.9；MySQL 8.4 与 PHP 8.5 未安装。CI 矩阵 `.github/workflows/ci.yml` 同时覆盖 PHP 8.4/8.5 × MySQL 8.4/MariaDB 11，并运行迁移检查、完整测试、Doctor；本机无法执行的矩阵项标记为 **BLOCKED（本机环境）**，以 CI 为最终证据。
