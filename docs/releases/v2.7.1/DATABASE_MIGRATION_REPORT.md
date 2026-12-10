# 云叙台 v2.7.1 数据库迁移报告

## 1. 迁移清单

| 版本 | 文件 | 类型 | 依赖 |
| --- | --- | --- | --- |
| `20261211_001` | `database/migrations/20261211_001_storage_lifecycle_reservations_migration.php` | 新增表 + 增列 + 枚举扩展 | 需先执行 `20261209_012`（`archive_files.storage_driver`、`chunk_upload_sessions`）与 `20261209_013`（`storage_quotas`） |

迁移器：`php bin/migrate-v2.php`。执行顺序由版本号决定；本迁移无跨表数据回填，不依赖业务代码先上线。

## 2. 结构变化

### 2.1 新表 `storage_reservations`

| 列 | 类型 | 说明 |
| --- | --- | --- |
| id | BIGINT UNSIGNED PK AI | |
| reservation_key | VARCHAR(191) NOT NULL | 幂等键，**UNIQUE** |
| owner_type | ENUM('user','family') | 容量归属主体 |
| owner_id | BIGINT UNSIGNED | |
| resource_scope | VARCHAR(32) | archive/chunk/media/test 等 |
| resource_id | BIGINT UNSIGNED NULL | 提交后关联资源 |
| bytes | BIGINT UNSIGNED | 预留字节 |
| status | ENUM('held','committed','released') | 账本状态 |
| expires_at | DATETIME NULL | held 过期时间 |
| created_at / updated_at / committed_at / released_at | DATETIME | 生命周期时间 |

索引：`(owner_type, owner_id, status)`、`(status, expires_at)`。

### 2.2 新表 `archive_deletion_tasks`

| 列 | 类型 | 说明 |
| --- | --- | --- |
| id | BIGINT UNSIGNED PK AI | |
| resource_type | VARCHAR(32) | 当前为 `archive_file` |
| resource_id | BIGINT UNSIGNED | 与 resource_type 组成 **UNIQUE** |
| owner_type / owner_id | | 容量主体 |
| storage_key | VARCHAR(600) | 处理后文件键 |
| object_key | VARCHAR(600) NULL | 远端键（启用时） |
| deletion_status | ENUM('pending','deleting','remote_pending','completed','failed') | 状态机 |
| local_status / remote_status | VARCHAR(24) | 分侧结果 |
| retry_count | INT UNSIGNED | 重试次数，上限 10 |
| last_error_code | VARCHAR(64) NULL | 错误码 |
| next_retry_at | DATETIME NULL | 指数退避 |
| created_at / updated_at / completed_at | DATETIME | |

索引：唯一 `(resource_type, resource_id)`、`(deletion_status, next_retry_at)`、`(owner_type, owner_id)`。

### 2.3 新表 `storage_migration_tasks`

| 列 | 类型 | 说明 |
| --- | --- | --- |
| id | BIGINT UNSIGNED PK AI | |
| migration_id | VARCHAR(64) | 批次标识 |
| resource_id | BIGINT UNSIGNED | 与 migration_id 组成 **UNIQUE** |
| source_driver / target_driver | VARCHAR(16) | local → s3 |
| source_key / target_key | VARCHAR(600) | |
| expected_size / actual_size | BIGINT UNSIGNED | |
| expected_checksum / actual_checksum | CHAR(64) NULL | SHA-256 |
| status | ENUM('pending','running','completed','failed','skipped') | |
| retry_count | INT UNSIGNED | |
| error_code | VARCHAR(64) NULL | |
| started_at / completed_at / created_at / updated_at | DATETIME | |

索引：唯一 `(migration_id, resource_id)`、`(status, next_retry_at)` 语义索引（`status` 单列）、`resource_id`。

> 说明：任务表列以实际迁移文件为准；`next_retry_at` 仅在删除任务表存在，迁移任务通过 `--retry` 重新领取失败项，避免两套退避语义。

### 2.4 `archive_files` 增列

| 列 | 类型 | 默认 | 说明 |
| --- | --- | --- | --- |
| remote_sync_status | VARCHAR(24) NOT NULL | `local_only` | local_only / pending / synced |
| object_key | VARCHAR(600) NULL | NULL | 远端对象键 |
| deletion_status | VARCHAR(16) NOT NULL | `active` | active / deleting |

历史行自动获得默认值，无需回填；读取路径 `WHERE deletion_status = 'active'`，因此迁移完成前不存在“旧行不可见”的窗口。

### 2.5 `chunk_upload_sessions` 扩展

- 新增 `result_id BIGINT UNSIGNED NULL`，记录完成后的 `archive_files.id` 或 `media.id`，支持幂等回放。
- `status` 枚举扩展为 `('uploading','completing','completed','aborted','expired')`，用于原子领取与陈旧会话接管。

## 3. 可重跑与幂等

- 建表使用 `CREATE TABLE IF NOT EXISTS`。
- 增列/改枚举先查 `information_schema.COLUMNS`（库名 `DATABASE()`），用 `PREPARE/EXECUTE/DEALLOCATE` 条件执行，重复运行输出 `DO 0`。
- 不使用“删除列再重建”或数据重写。

## 4. 回滚策略

迁移文件末尾保留反向 SQL：

```sql
ALTER TABLE archive_files
  DROP COLUMN deletion_status,
  DROP COLUMN object_key,
  DROP COLUMN remote_sync_status;
ALTER TABLE chunk_upload_sessions
  DROP COLUMN result_id,
  MODIFY status ENUM('uploading','completed','aborted','expired') NOT NULL DEFAULT 'uploading';
DROP TABLE IF EXISTS storage_migration_tasks;
DROP TABLE IF EXISTS archive_deletion_tasks;
DROP TABLE IF EXISTS storage_reservations;
```

约束与风险：

1. 若已产生 `deletion_status='deleting'` 或 `remote_sync_status='synced'` 数据，回滚会丢失这些状态，**必须先停止上传/删除任务并备份**。
2. 回滚 `chunk_upload_sessions.status` 前必须确保无 `completing` 会话，否则枚举截断报错；先执行 `UPDATE ... SET status='uploading' WHERE status='completing'` 并确认。
3. 删除任务表回滚会丢失未完成重试队列，需先跑 `--retry` 或人工核对远端对象。
4. 无法安全回滚时采用前向修复：保留新列/新表，回退代码到兼容读取（旧代码忽略新列）。

## 5. 真实执行结果

### 5.1 空库完整安装

`bash bin/test.sh` 每次执行 `php bin/install.php --fresh --demo` 后连续执行两次 `php bin/migrate-v2.php`，全量测试通过 425，说明：

- 空库可完整安装；
- 迁移可连续执行；
- 二次执行无重复建表/重复加列错误。

### 5.2 既有库升级

在本地 MariaDB 11.8.9（127.0.0.1:3307，库 `jidian_test`，由 v2.7.0 结构 + 演示数据构成）执行：

```
DB_HOST=127.0.0.1 DB_PORT=3307 DB_USERNAME=root DB_PASSWORD="" DB_DATABASE=jidian_test \
  php bin/migrate-v2.php
```

结果：`20261211_001 storage_lifecycle_reservations_migration` 应用成功。核验：

- `storage_reservations`、`archive_deletion_tasks`、`storage_migration_tasks` 存在；
- `archive_files.remote_sync_status` = varchar(24) default `local_only`；`deletion_status` = varchar(16) default `active`；`object_key` = varchar(600) null；
- `chunk_upload_sessions.result_id` = bigint unsigned null；`status` 枚举包含 `completing`。

### 5.3 数据兼容性

- 既有 `archive_files` 行全部 `deletion_status='active'`，列表/下载行为不变。
- 既有 `media` 行无新列依赖。
- 既有 `chunk_upload_sessions` 行 `result_id=NULL`，已完成的旧会话仍按 `completed` 分支处理。
- 历史明文 Secret 不阻塞迁移；生产启动需先运行 `bin/settings-reencrypt.php --apply`。

### 5.4 未验证

- 未在真实生产库快照上执行（无生产访问权限）。
- 未执行真实故障注入下的迁移中断/回滚演练；回滚 SQL 仅做静态审查。
- 未在 MySQL 8.4 与 MariaDB 11 双引擎上分别跑升级（本地仅 MariaDB 11.8.9；CI 矩阵覆盖 8.4/8.5 属基线，未在本轮真实运行）。
