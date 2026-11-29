# 数据库迁移审查（09）

## 本轮新增
- `20261129_002_alert_outbox_state_machine.php`：新增 `alert_states`、`alert_outbox`、`alert_deliveries`、`alert_runtime_state`、`alert_ops_log` 五张 InnoDB 表（utf8mb4）。
  - 全部语句使用 `CREATE TABLE IF NOT EXISTS`，可重复执行。
  - `dedup_key`、`event_id`、`(event_id, attempt)` 建立唯一约束；新建唯一索引前无历史数据冲突（全新表）。
  - 未删除、未重置任何既有数据；无用户数据变更。
  - MySQL 8.4 / MariaDB 11 兼容：未使用版本专属语法；`INSERT IGNORE`、`ON DUPLICATE KEY UPDATE`、`SELECT … FOR UPDATE` 均为两者通用。

- `20261130_003_provider_request_state.php`：新增 `ai_provider_requests`、`ai_provider_request_ops` 两张 InnoDB 表（utf8mb4）。
  - `CREATE TABLE IF NOT EXISTS`，可重复执行；`request_id` 唯一索引，`business_key` 普通索引；全新表无历史重复数据冲突。
  - 不改动 `ai_workflows` / `ai_orders` 既有结构；不删除、不重置任何数据；不虚构用户账务流水。
  - `GET_LOCK` / `RELEASE_LOCK`、`SELECT … FOR UPDATE`、version CAS 均为 MySQL 8.4 / MariaDB 11 通用能力。

- `20261130_004_file_asset_lifecycle.php`：新增 `file_assets`、`file_asset_approvals`、`file_asset_events` 三张 InnoDB 表（utf8mb4）。
  - `CREATE TABLE IF NOT EXISTS`；`asset_id`、`relative_path`、令牌摘要均建唯一约束，新表无历史重复数据。
  - 审批令牌只保存 SHA-256 摘要，不保存明文；不修改/删除既有文件与用户数据。
  - `GET_LOCK`、`FOR UPDATE`、version CAS 与 `INSERT IGNORE` 为两库通用能力。

## 迁移执行验证（真实）
- `bin/test.sh` 内 `bin/migrate-v2.php` 连续执行两次（含重复执行验证），日志 `storage/logs/test-migrate.log`、`storage/logs/test-migrate-rerun.log`。
- 迁移后 292/292 集成测试通过，其中 9 项告警并发测试、8 项 Provider 幂等测试、8 项资产生命周期测试直接读写上述新表。
- 不使用 `BASE_PATH` 等与 PHPStan 基线冲突的写法；PHPStan L5 无错误。

## 未验证项（不得宣称通过）
- 空库安装、v2.1.5 已有业务数据升级、升级中断恢复、MySQL 8.4 与 MariaDB 11 双库行为一致性：本轮仅在本机 MariaDB 11.8.9 上执行；需在 RC 窗口补齐 MySQL 8.4 实测。
- 告警表在真实生产数据量下的锁竞争与 DDL 耗时未评估。
