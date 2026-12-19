# 59 · COS 监控、结构化日志与告警（T05）

- 执行时间：2026-12-20（+08:00）
- 代码文件：`app/Services/StorageOperationLog.php`、`app/Services/Alert/AlertDispatcher.php`、`app/Services/Monitoring/MetricsCollector.php`、`bin/cos-diagnose.php`、`config/config.php`
- 复用：既有 AlertDispatcher 去重/恢复/Outbox 投递基础设施（未重写）

## 1. 结构化日志（`StorageOperationLog`）

- 存储：JSONL 追加写入 `storage/logs/storage-operations.jsonl`（可用 `STORAGE_OPERATION_LOG` 覆盖路径）。
- 字段：`event_id`、`request_id`、`tenant_id`、`file_id`、`object_key_hash`（SHA-256 脱敏，不写原始路径）、`operation`、`provider`、`http_status`、`provider_error_code`、`retry_count`、`duration_ms`、`result`、`recorded_at`。
- 调用点：`ObjectStorage` 的 PUT/HEAD/GET/DELETE/Multipart Init/Part/Complete/Abort（含成功/失败/校验结果与重试次数）。
- 安全：不记录 AK/SK、完整签名 URL、私有文件内容；日志失败被吞掉，不影响业务操作；`recent()` 与 `aggregate()` 只读。

## 2. 指标聚合（`StorageOperationLog::aggregate`）

窗口默认 1 小时（可传 `windowSeconds`）；输出：`cos_operation_total`、`cos_operation_failures`、`cos_upload_failures`、`cos_download_failures`、`cos_delete_failures`、`cos_head_failures`、`cos_auth_failures`、`cos_timeouts`、`cos_5xx_errors`、`cos_retry_total`、`cos_retry_exhausted`、`cos_checksum_mismatch`、`cos_multipart_stale`（数据库过期未完成）、`cos_migration_stalled`（非终态超 1h）、`cos_orphan_objects`（预留，当前 0，需对账源补充）。

`MetricsCollector::collect()` 仅在**现场采集**（未注入快照）时合并上述指标；测试注入快照不被真实日志污染。

## 3. 告警规则（`AlertDispatcher::evaluate` 新增）

| 规则 | 级别 | 条件（阈值配置见 `config.php monitoring.thresholds`） |
|---|---|---|
| `storage_checksum_mismatch` | P0 | `cos_checksum_mismatch > 0`（SHA-256 不一致） |
| `storage_auth_failure` | P1 | `cos_auth_failures > 0`（401/403/AccessDenied/Signature） |
| `storage_operation_failure` | P1 | `cos_operation_failures > storage_failure_threshold`（默认 5；`ALERT_STORAGE_FAILURE_THRESHOLD`） |
| `storage_retry_exhausted` | P1 | `cos_retry_exhausted > 3`（`ALERT_STORAGE_RETRY_EXHAUSTED_THRESHOLD`） |
| `storage_multipart_stale` | P2 | `cos_multipart_stale > 0` |
| `storage_migration_stalled` | P1 | `cos_migration_stalled > 0` |
| `storage_orphan_objects` | P1 | `cos_orphan_objects > 0`（预留，当前无数据源） |

- 去重/恢复：复用 `AlertStateStore` 的 dedup_key 行锁与 Outbox/恢复通知机制；同一规则持续存在只投递一次，指标恢复后产生 `recovered` 事件（既有测试与本地演练已覆盖）。
- 单次偶发失败不会直接触发（需超过阈值）；鉴权失败与 SHA-256 不一致即时触发，符合“配置错误/完整性异常高优先级”。
- **真实告警接收端仍未接入**（无生产 webhook URL/Secret；本地演练仅为 127.0.0.1 sink），属 G5 BLOCKED 范围。

## 4. 只读诊断 CLI（`bin/cos-diagnose.php`）

输出：storage driver、enabled、配置完整性/缺失字段名（不输出值）、Provider 状态（real/approved）、聚合指标、未完成 Multipart 数与过期数、迁移卡住数、最近失败事件（脱敏字段）、最近事件计数。

- 不读取私有文件内容，不提供下载/列举接口，不输出密钥。
- 实测（测试库，无 COS 配置）：`DB_DATABASE=jidian_test_v320_phase21 php bin/cos-diagnose.php --json` → 输出配置缺失字段 `endpoint,bucket,access_key,secret_key`，`real_provider_verified=false`、`production_approved=false`，exit 1（配置不完整，符合预期）。

## 5. 测试证据

- `v3.2 Phase 2.1 监控`：写入 put failed/get 403/get mismatch 事件 → 聚合计数正确（3 事件、upload_failures=1、download_failures=2、auth=1、5xx=1、checksum=1）；`recent()` 不含原始路径/AK；告警规则触发 `storage_checksum_mismatch`(P0)、`storage_auth_failure`、`storage_operation_failure`；健康指标恢复后不再 firing（`✓`，见 60）。
- 既有 `tests/monitoring/alert-closure.php`（V213/V214/V216 等）全部通过（在 603 内），证明未破坏既有告警去重/恢复/投递。

## 6. 残留缺口（PARTIAL）

- 孤儿对象/元数据严重不一致的数量尚无自动数据源（`cos_orphan_objects` 需接入 `storage-reconcile.php` 结果后才非零）。
- Multipart 清理失败没有单独指标/规则（当前会计入 delete/abort 失败与日志）。
- 真实 COS 环境告警接收端/值班流程未验证（G5 BLOCKED）。
- 未新增 `bin/monitor-snapshot.php` 内的存储指标（由 `MetricsCollector` 现场采集时合并，保持兼容）。
