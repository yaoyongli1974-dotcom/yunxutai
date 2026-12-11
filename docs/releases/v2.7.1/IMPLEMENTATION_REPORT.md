# 云叙台 v2.7.1 技术实施报告

## 1. 基线与范围

| 项 | 值 |
| --- | --- |
| 产品版本 | v2.7.1（基线 v2.7.0） |
| 基线 commit | `bf99d0820e81f5be8bc911515b096387011ab9a4` |
| 基线 tag | v2.7.0 |
| 专项分支 | `fix/v2.7.1-production-consistency` |
| 分支基点 | `bf99d08`（main） |
| 最终 commit | `3772c046a7fea07b94b240dd230f7dc36ab0f686`（tag `v2.7.1`） |
| 工作树 | 全部改动已纳入本地提交，未 push/tag/release |

基线与远程 main 一致；专项分支从上述 commit 创建。任务书要求不直接在 main 开发，本分支满足该约束。

## 2. 变更文件

共 25 个文件（15 修改、10 新增）。

### 2.1 新增

| 文件 | 作用 |
| --- | --- |
| `app/Core/SecretBox.php` | AES-256-GCM 敏感配置加解密，`enc:v1:` 版本前缀，支持当前/上一密钥 |
| `app/Services/ArchiveStorageService.php` | 统一归档上传编排（普通上传、分片合并、导入、重试共用） |
| `app/Services/ArchiveDeletionService.php` | 统一删除编排与可重试删除任务状态机 |
| `app/Services/EntitlementService.php` | 套餐、容量、权益、单文件上限统一判定 |
| `app/Services/ResourceOwnershipService.php` | 资源归属、计费主体、共享与删除策略 |
| `bin/settings-reencrypt.php` | 敏感配置加密迁移与密钥轮换命令 |
| `bin/storage-migrate.php` | 本地→对象存储迁移、校验、重试、孤儿只读扫描 |
| `database/migrations/20261211_001_storage_lifecycle_reservations_migration.php` | 预留、删除任务、迁移任务与新列 |
| `tests/integration/v271-storage-lifecycle.php` | v2.7.1 专项集成测试（7 个用例） |
| `.github/workflows/release-authorization.yml` | 正式 Release 授权创建与已发布 Release 违规审计 |

### 2.2 修改

`app/Core/Storage.php`、`app/Core/ObjectStorage.php`、`app/Core/Settings.php`、`app/Models/Media.php`、`app/Controllers/Manage/ContentController.php`、`app/Controllers/Admin/OssSettingsController.php`、`app/Services/ArchiveService.php`、`app/Services/ChunkUploadService.php`、`app/Services/StorageQuotaService.php`、`app/Release/ReleaseIdentity.php`、`bin/release-gate.php`、`bin/archive-cleanup.php`、`.github/workflows/ci.yml`、`tests/run.php`、`tests/integration/v217-release-evidence.php`。

## 3. 核心实现

### 3.1 统一上传（YXT-271）

`ArchiveStorageService` 是归档文件唯一写入编排：

1. `archiveForUpload()`：可见性 404、已删除 409、`Policy::require('archive.upload')`、归属 orphan 检查、存储模式校验。
2. `EntitlementService::assertCanWrite()` + `StorageQuotaService::reserve()`：写文件前完成权益与容量预留。
3. `Storage::storeArchiveFile()` 落盘（沿用既有 MIME 白名单、EXIF 清理、原始副本、sha256）。
4. `persist()`：复核文件存在、大小一致、SHA-256 一致；`Storage::syncMediaResult()` 决定 driver 与远端同步状态。
5. 短事务写 `archive_files`、`archive_file_processing`、Audit；失败补偿本地与已同步远端。
6. 事务外 `commitReservation()`；失败保留 held 由过期回收兜底。

调用方：`ArchiveService::addFile()`、`ChunkUploadService::complete()`（archive 分支）统一委托该服务；纪念馆媒体上传（`ContentController::mediaStore`）也接入同一容量预留与远端同步结果判定。

### 3.2 统一删除（YXT-272）

`ArchiveDeletionService::purgeArchiveFile()`：

- 以数据库记录中的 `storage_key` / `original_storage_key` 为准，路径校验拒绝空值、`..`、绝对路径、NUL。
- `archive_deletion_tasks` 唯一键 `(resource_type, resource_id)`；重复调用返回 `already`。
- 状态机：`pending → deleting → completed | remote_pending | failed`，指数退避，最多 10 次。
- 本地缺失视为达成目标；远端 404 记为 `not_found`；网络超时/未知记 `unknown`，**不视为成功**。
- 仅本地与远端都完成才在短事务内删除 `archive_files` 并刷新容量，保证容量只释放一次。
- 远端失败时资源 `deletion_status=deleting`，对下载/列表不可见，但不误报“彻底删除”。

接入点：`bin/archive-cleanup.php`（含历史队列项）、`Media::delete()`（远端失败时隐藏而非删行）。

### 3.3 容量并发（YXT-273）

`StorageQuotaService` 新增：

- `reserve(ownerType, ownerId, bytes, key, scope, ttl, resourceId)`：事务内 `SELECT ... FOR UPDATE` 配额行，汇总未过期 held 预留，按 `used + held + bytes <= quota` 校验；同 key 幂等复用，大小冲突 409。
- `commitReservation()`：held → committed，幂等。
- `releaseReservation()`：held → released，幂等并留 Audit。
- `releaseExpiredReservations()`：由 `archive-cleanup` 启动时调用。
- held 复用路径会重新校验额度，覆盖“先预留、后降套餐/改额度”的竞态。

### 3.4 凭据安全（YXT-274）

- `Settings::set()` 对 `storage.s3.secret_key` / `storage.s3.access_key` 加密后落库；读取路径统一解密。
- 生产环境遇到历史明文抛 `E_SECRET_PLAINTEXT`，拒绝静默降级。
- 管理接口不再返回密钥尾部，仅“已配置/未配置”。
- `bin/settings-reencrypt.php` 支持 dry-run、`--apply`、`--rotate`、`--check`；轮换使用 `SETTINGS_ENCRYPTION_KEY_PREVIOUS` 兼容旧密文。
- 日志与命令输出只含统计/键名/指纹，不含明文或密文。

### 3.5 存储语义（YXT-276）

- `Storage::mode()` 明确 `local` / `mirror` / `object_primary`。
- 当前仅支持 `local` 与 `mirror`；`assertModeSupported()` 对 `object_primary` 明确拒绝，因为对象存储读取、下载、缓存回收链路未实现，**不宣称支持 Offload**。
- Mirror 模式：本地保留权威副本，远端同步状态写入 `remote_sync_status`（`local_only` / `synced` / `pending`）。

### 3.6 流式上传（YXT-277）

- `ObjectStorage::putObject()` 使用 `fopen(..., 'rb')` 流作为 HTTP content，不再 `file_get_contents` 全量入内存。
- 新增 `storage.s3.max_upload_bytes`（默认 512 MiB）与 `storage.s3.upload_timeout`（默认 60s）。
- `deleteObjectResult()` 区分 `deleted / not_found / failed / unknown / disabled`；新增 `headObject()` 供迁移校验。

### 3.7 迁移与修复（YXT-278）

`bin/storage-migrate.php`：

- 默认 dry-run；`--apply --limit` 分批；`--retry` 重试失败任务；`--orphans` 只读扫描。
- `(migration_id, resource_id)` 幂等；上传前 checksum 复核，远端已存在且大小一致则跳过；上传后 HEAD 校验。
- 成功更新 `archive_files` 的 `storage_driver/remote_sync_status/object_key` 与任务状态。
- 孤儿扫描输出数量与路径，`auto_delete=false`，不自动删除任何文件。

### 3.8 权益与归属（YXT-279/280）

- `EntitlementService`：套餐有效性、容量上限、单文件上限、成员上限、功能开关、降级策略；降级为 `retain_readonly`，不删除既有资料。
- `ResourceOwnershipService`：资源存储归属、计费主体、scope、共享状态、orphan 风险；家族终止策略 `retain_on_family_end`。
- 上传/分片入口统一调用权益校验，避免各模块各自判断。

### 3.9 发布门禁（YXT-275）

- `ReleaseIdentity::validateLoadReport()` 增加：完整 40 位 SHA、`run_id` 绑定、`generated_at` 时效。
- `bin/release-gate.php`：`--load-report-dir` 模式要求至少 2 份矩阵报告并逐份校验；解析错误区分 `E_LOAD_REPORT_MISSING/UNREADABLE/INVALID_JSON`；单份失败即 `capacity_long_running=FAIL`。
- CI：load 产物下载到 `ci-load-raw` 不合并，按 artifact 目录归一化，避免同名报告互相覆盖；导出 `LOAD_REPORT_DIR` 并传给 Gate。
- 新增 `release-authorization.yml`：正式 Release 只能从 `workflow_dispatch` 经 Gate 证据校验后创建；`release[published]` 事件审计已发布 Release，Gate 非 GO 时明确失败。

## 4. 事务与一致性策略

- 数据库事务只覆盖短写操作，不包裹文件写入或网络上传。
- 外部副作用通过状态机 + 幂等键 + 补偿 + 重试闭环处理。
- 上传：预留 → 文件 → 校验 → 短事务 → commit；任一步失败回收文件并释放预留。
- 删除：任务标记 → 本地/远端幂等删除 → 短事务删记录 → 容量刷新；失败进入可重试状态。
- 容量账本唯一键与幂等键防止重复计费/重复扣减。

## 5. API 与兼容性

- 归档文件列表新增返回 `storage_driver`、`remote_sync_status`、`object_key`（增量字段，向后兼容）。
- `Media::delete()` 由 `void` 改为返回结果数组，唯一调用方已同步适配。
- `ChunkUploadService::complete()` 增加幂等回放语义：已完成会话返回原 `record_id`，不重复入库。
- 新增迁移只加表/列/枚举值，不删除字段、不改既有语义。
- 未引入新框架、微服务或消息队列。

## 6. 安全影响

- OSS Secret 不再明文落库；生产缺密钥拒绝启动配置写入。
- 管理端不返回密钥内容与尾部。
- 删除路径统一经过 `FilePathPolicy` 语义校验，拒绝穿越。
- 容量与归属校验集中，减少越权写入面。
- 对象存储上传设置大小与超时上限，降低内存放大与长挂风险。

## 7. 已知限制

1. 无真实 OSS/MinIO 环境：流式 PUT/GET/DELETE/HEAD、超时、权限拒绝等仅完成代码与本地负向校验，**未做真实对象存储验收**。
2. `object_primary` 明确不支持；未实现对象存储权威读取、下载与缓存回收。
3. 未执行真实 GitHub Actions CI 与 Release Gate（无推送授权），CI/Gate 结论以本地证据与基线事实为准。
4. 基线 v2.7.0 Release 在 Gate NO_GO 下已存在，属历史违规；本轮未删除、未重写历史 Release。
5. 本地全量测试 14 项失败均为子进程环境/恢复演练类，详见 `TEST_REPORT.md`，未通过降低阈值或跳过用例掩盖。
