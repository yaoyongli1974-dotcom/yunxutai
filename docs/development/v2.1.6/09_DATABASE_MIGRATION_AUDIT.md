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
- 迁移后 301/301 集成测试通过，其中 9 项告警并发测试、8 项 Provider 幂等测试、8 项资产生命周期测试、3 项灾备测试直接读写上述新表。
- 不使用 `BASE_PATH` 等与 PHPStan 基线冲突的写法；PHPStan L5 无错误。

## 回滚策略（向前兼容）
- 本轮所有迁移只做 `CREATE TABLE IF NOT EXISTS`，不修改既有表结构、不删除数据，因此无需编写破坏性 down 迁移。
- 回滚方式：停止写入 → 使用迁移前已验证备份恢复到新实例 → 校验 `schema_migrations` 版本与业务快照 → 再切换流量；绝不直接在生产库执行 DROP。
- 若只需临时回退应用代码而保留新增表，新增表在无写入时保持空表，旧版本应用可继续运行；审批令牌与告警状态由新表承载，回退期间必须暂停相应后台任务，避免双写不一致。
- 迁移中断恢复：`bin/migrate-v2.php` 将失败记录保留为 `status=failed`，修复后重跑同一文件即可继续；校验和变更会拒绝重跑，避免历史迁移被静默替换。

## 未验证项（不得宣称通过）
- 空库安装、v2.1.5 已有业务数据升级、升级中断恢复、MySQL 8.4 与 MariaDB 11 双库行为一致性：本轮仅在本机 MariaDB 11.8.9 上执行；需在 RC 窗口补齐 MySQL 8.4 实测。
- 告警表在真实生产数据量下的锁竞争与 DDL 耗时未评估。
