# 存储池（多后端扩容）

v2.8 起，云叙台支持把多个对象存储后端组成一个“存储池”，按优先级依次写满后自动切换到下一个，用于横向扩容。后端可以是同一厂商的多个桶，也可以是不同厂商。

> 当前状态：v2.8 代码已实现并通过本地 S3 协议仿真测试；**尚未接入真实云账号做生产验证**，生产尚未部署。Provider 能力以 `StorageBackendService::providers()` 的能力矩阵为准：阿里云 OSS 的 OSS4 签名未实现，禁止写入；COS/S3/MinIO 仅完成协议级验证，不得宣传为“真实云已验证”或“生产可用”。

## 1. 数据模型

`storage_backends`：

| 列 | 说明 |
| --- | --- |
| `provider` | `cos` / `s3` / `minio` / `oss` / `r2` / `custom`，仅影响默认寻址与提示 |
| `endpoint` | 服务域名，例如 `https://cos.ap-guangzhou.myqcloud.com`；不要填桶域名 |
| `bucket` / `region` / `object_prefix` | 桶、地域、对象前缀（默认 `media`） |
| `addressing_style` | `auto` / `virtual` / `path`；COS、OSS 自动 virtual，MinIO/IP 自动 path |
| `public_cdn_base` | 可选，该后端专属 CDN 域名；留空用全局配置 |
| `access_key_encrypted` / `secret_key_encrypted` | AES-256-GCM 密文，`enc:v1:` 前缀 |
| `capacity_bytes` | 逻辑容量上限；**NULL = 兜底后端，不参与写满切换** |
| `priority` | 数值越小越先写 |
| `status` | `active` 可写；`draining` 只读/可删、不接新写入；`disabled` 完全停用 |

文件归属记录在 `archive_files.storage_backend_id` 与 `media.storage_backend_id`。历史文件为空时表示单后端时期，可用回填命令归属。

## 2. 写入与选路

上传顺序：

1. 计算本次文件大小（含 JPEG 原始副本）。
2. owner 配额预留（`storage_reservations`）。
3. `StorageRouter::reserve()` 在后端行锁内选择后端：按 `priority` 升序，校验 `used + held + bytes <= capacity`。
4. 本地落盘、大小与 SHA-256 校验。
5. 同步处理后文件与原始副本；成功后写 `archive_files.storage_backend_id` 并提交预留。
6. 当前后端同步失败时，释放该后端预留并尝试下一个候选；全部失败则 413，本地文件回滚。

规则：

- 填了 `capacity_bytes` 的后端按 fill-first 依次写满；`NULL` 后端只会在所有有限容量后端都放不下时兜底。
- 并发安全依赖 `storage_backends` 行锁与 `storage_reservations.backend_bytes` 汇总，不依赖进程内锁。
- 容量统计（`usedBytes()`）是**数据库会计口径**，包含 `file_size` 与保留的 `original_size`，**不等于对象存储远端真实占用**；远端差异用 `bin/storage-reconcile.php` 只读对账。

## 3. 读取、删除与失败恢复

- 下载/预览按文件行的 `storage_backend_id` 解析后端；后端记录缺失时 **fail-closed**，不退回旧 `storage.s3.*`。
- 删除由 `ArchiveDeletionService` 编排：本地、远端、数据库记录、容量四者一致后才删除行；远端 `unknown/failed` 进入可重试状态。
- 上传时远端同步失败会记录 `remote_sync_status=pending`，由 `bin/archive-cleanup.php` 启动时的 `StorageSyncService::retryPending()` 重试（含原始副本）。后端记录缺失的文件会被跳过并保留状态，等待人工修复。
- 跨后端迁移使用持久状态机 `storage_object_migrations`：`pending → source_verified → target_uploaded → target_verified → metadata_committed → [source_cleanup_pending] → completed`，失败进入 `retryable_failed`，无法判定时进入 `manual_review_required`。主档案与原始副本各自独立任务，任一组件失败都不会提交归属或清理源对象。
- `manual_review_required` 不会自动重试。人工核验源/目标对象与数据库归属后，可在后台任务面板选择“重新排队”或“标记跳过”；CLI 同等操作见第 5 节。`skip` 仅在资源仍归属源后端时允许，会保留源对象且不改变数据库归属。
- `--resume` 只推进已存在任务，**不会**重置 `retryable_failed`；需要重试失败任务时加 `--retry`。已持久化为 `source_cleanup_pending` 的任务在 `--resume` 时会继续清理源对象，不会假报完成。
- 目标对象完整性一律通过流式 GET 回读并计算 SHA-256 校验，不把 S3 ETag 当作内容摘要。
- 私有档案下载始终使用源站 SigV4 预签名地址，**不经过 CDN**；`public_cdn_base` 不得用于私有资料，避免 CDN 缓存/日志绕过应用鉴权。

## 4. 后台操作

入口：后台 → 系统 → 存储池（扩容）。

- **新增**：填名称、厂商、服务 Endpoint、桶、地域、前缀、AK/SK、容量、优先级。AK/SK 保存后只显示“已配置”，不会回显。
- **测试**：执行完整 PUT → HEAD → GET（长度 + SHA-256）→ DELETE 探针链路；任一步失败即 `unhealthy`，删除失败进入 `cleanup_pending` 并登记残留。`draining` 后端只做只读 HEAD 探测，不产生新对象；`disabled` 返回 `unknown`。
- **优先级**：数字小的先写；建议按“容量小/低成本 → 容量大/高成本”排序。
- **draining**：停止接收新写入，已有文件仍可读取和删除；适合下架旧桶前迁移。
- **容量**：留空表示兜底后端；如果要实现“写满再切换”，每个参与 fill-first 的后端都必须填写容量。

## 5. 运维命令

```bash
# 健康巡检（建议每小时一次）；非 healthy 退出码 1
php bin/storage-backend-health.php
php bin/storage-backend-health.php --json

# 探针残留清理（默认 dry-run；仅清理 __storage_pool_probe__/ 前缀）
php bin/storage-backend-health.php --cleanup-probes
php bin/storage-backend-health.php --cleanup-probes --apply --backend=1 --limit=200

# 容量对账（只读；对比数据库登记与远端 ListObjectsV2，不删除孤儿）
php bin/storage-reconcile.php
php bin/storage-reconcile.php --backend=1 --json
php bin/storage-reconcile.php --output=/tmp/reconcile.json

# 历史文件归属到某个后端（只改元数据，不移动对象）
php bin/storage-backends-backfill.php --list
php bin/storage-backends-backfill.php --backend=1
php bin/storage-backends-backfill.php --backend=1 --apply

# 后端之间迁移（默认 dry-run；默认保留源对象）
php bin/storage-migrate-backends.php --status
php bin/storage-migrate-backends.php --from=1 --to=2
php bin/storage-migrate-backends.php --from=1 --to=2 --apply --limit=50
php bin/storage-migrate-backends.php --from=1 --to=2 --apply --resume
php bin/storage-migrate-backends.php --from=1 --to=2 --apply --failed-only --retry
php bin/storage-migrate-backends.php --verify-only --from=1 --to=2
# 安全终止未提交归属的任务（必须限定 --task 或 --batch）
php bin/storage-migrate-backends.php --cancel --task=123 --apply
php bin/storage-migrate-backends.php --cancel --batch=mig-20261212 --apply
# 人工核验后处置 manual_review_required（必须 --task + --confirm-manual-review + --apply）
php bin/storage-migrate-backends.php --resolve-manual-review=requeue --task=123 --confirm-manual-review --apply
php bin/storage-migrate-backends.php --resolve-manual-review=skip --task=123 --confirm-manual-review --apply
# 删除源对象必须同时显式确认，且只在归属提交后执行
php bin/storage-migrate-backends.php --from=1 --to=2 --apply --delete-source --confirm-source-delete

# 旧单后端本地→对象存储迁移 / 孤儿扫描（只读，不自动删除）
php bin/storage-migrate.php
php bin/storage-migrate.php --orphans

# 密钥轮换（覆盖平台配置与存储池凭据）
php bin/settings-reencrypt.php --check
php bin/settings-reencrypt.php --apply
```

`storage-reconcile.php` 发现 orphan/missing/size mismatch 等异常时退出码为 1；`--strict` 会把仍在途的对象也视为异常；参数或后端错误退出码为 2。`--output` 写入的是本地 JSON 报告，不会修改远端对象。

## 6. 厂商支持矩阵

| provider | 寻址 | 签名 | code_supported | 单元测试 | 本地协议仿真 | 真实云验证 | 生产批准 |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `cos`（腾讯云） | virtual | AWS SigV4 | 是 | 是 | 是 | **否** | **否** |
| `s3`（AWS） | virtual | AWS SigV4 | 是 | 是 | 是 | **否** | **否** |
| `minio` | path | AWS SigV4 | 是 | 是 | 是 | **否** | **否** |
| `oss`（阿里云） | virtual | OSS4-HMAC-SHA256 | **否（未实现）** | 否 | 否 | 否 | 否 |
| `r2` / `custom` | auto | AWS SigV4 | 是（协议兼容） | 否 | 否 | **否** | **否** |

阿里云 OSS 的签名算法与 AWS SigV4 不同，选择 `oss` 时系统会抛 `E_PROVIDER_SIGNER_UNSUPPORTED`，避免“看起来配好了但上传失败”。

## 7. 已知限制

- 没有自动重平衡：写满后新文件会去下一个后端，旧文件不会自动搬走，需手动执行迁移命令。
- 没有 multipart 分片上传：单对象上限由 `storage.s3.max_upload_bytes` 控制（默认 512 MiB）。
- 后端健康巡检、探针残留清理与容量对账需要外部 cron 触发；系统不会自动定时执行。
- 管理后台展示最近 20 条迁移任务，支持重试与安全终止；批量迁移、verify-only 与源清理仍通过 CLI。
- 用量统计为实时 SUM，后端数量很多时会有查询开销。
- 私有档案下载始终使用源站 SigV4 预签名，**不会**改用 `public_cdn_base`；该配置仅可用于明确公开的对象，不做私有鉴权绕过。
- `bin/backup.php` 只归档本地 `storage/uploads` 与核验材料，**不包含对象存储桶内独有对象**。执行 `--delete-source` 后桶可能成为唯一副本，必须提前为桶启用版本控制/跨区复制/独立备份；备份命令检测到 active/draining 后端时会输出警告。
- 回滚顺序：先把后端置为 `draining` 停止新写入，确认 `storage_object_migrations` 中没有 `metadata_committed`/`source_cleanup_pending` 的在途任务，再回滚代码并按迁移文件注释执行 SQL 回滚；禁止在存在已提交归属任务时直接回滚表结构。
- 生产尚未部署存储池；部署需按正式发布流程重新预检、演练与 Gate。
