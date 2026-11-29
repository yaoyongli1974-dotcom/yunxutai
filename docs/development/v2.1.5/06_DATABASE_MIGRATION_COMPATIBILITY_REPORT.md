# 数据库迁移与兼容性报告（06）

## 1. 迁移变化

本轮**未新增、未修改、未删除任何数据库迁移文件**。基线 39 个 PHP 迁移，最高版本 `20261129_001`，全部可重复执行且 checksum 匹配。

## 2. 新增的迁移校验（非 DDL）

- `AiWorkflowService::assertWorkflowSchemaReady()` 在新建工作流时校验 4 个必需版本、2 张必需表、5 个必需列。
- `bin/doctor.php` 增加同等阻断检查。
- `reconcileWorkflowStatus()` 增加 `required_migration_missing` 只读检查。
- `bin/restore-drill.php` 既有 `migration_status` 阶段在隔离库执行，本轮演练输出 ok。

注意：`lock_version` 属于 `ai_workflows`，不属于 `ai_workflow_steps`；Doctor 列检查已按真实 schema 校正。

## 3. 兼容性矩阵

| 组合 | 本地 | CI |
| --- | --- | --- |
| PHP 8.4 + MySQL 8.4 | BLOCKED（本地无 MySQL 8.4） | 待 GitHub Actions 实跑 |
| PHP 8.5 + MySQL 8.4 | BLOCKED（本地无 PHP 8.5） | 待 GitHub Actions 实跑 |
| PHP 8.4 + MariaDB 11 | 本地 MariaDB 11.8.9 通过 | 待 GitHub Actions 实跑 |
| PHP 8.5 + MariaDB 11 | BLOCKED（本地无 PHP 8.5） | 待 GitHub Actions 实跑 |

未删除业务数据、未重建表、未改变字段语义；无新增表或字段。
