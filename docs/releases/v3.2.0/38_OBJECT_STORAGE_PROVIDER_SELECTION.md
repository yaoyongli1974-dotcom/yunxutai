# 38 · 对象存储 Provider 选型报告（Phase 1 · 工作包 A0）

- 执行时间：2026-12-19（+08:00）
- 基线 HEAD：`46c72db977bdf48ff9b32074b3247be767d4ed73`
- 分支：`audit/v3.2.0-release-readiness`
- 性质：只读代码盘点与供应商选型建议；**未实现任何厂商专有签名，未修改业务代码**
- 依据代码：`app/Core/ObjectStorage.php`、`app/Services/StorageBackendService.php`、`app/Services/Backup/S3SyncClient.php`、`app/Core/Storage.php`、`app/Services/StorageMigrationService.php`、`docs/STORAGE_POOL.md`

---

## 1. 当前存储架构（真实代码）

| 层 | 文件 / 类 | 职责 |
|---|---|---|
| 本地存储与上传入口 | `app/Core/Storage.php` | 存储模式 `local` / `mirror`（`object_primary` 显式不支持，抛 `E_STORAGE_MODE_UNSUPPORTED`）；上传大小/MIME/SHA-256 校验；`syncMediaResult()` 同步到对象存储；媒体响应（公共走 CDN/预签名，私有走源站预签名） |
| 对象存储协议层 | `app/Core/ObjectStorage.php`（730 行，零第三方 SDK） | `putObject / headObject / getObjectResult / verifyObject / listObjects / deleteObjectResult / presignedGetUrl / objectKey / isEnabled`；AWS Signature Version 4；`addressing_style` auto/virtual/path；流式 GET/SHA-256 回读 |
| 签名实现 | `app/Services/Backup/S3SyncClient.php::buildSignedHeaders()` | AWS4-HMAC-SHA256（`host;x-amz-content-sha256;x-amz-date`）及 Query String 预签名 GET |
| 存储池后端管理 | `app/Services/StorageBackendService.php` | `PROVIDERS = ['cos','oss','s3','minio','r2','custom']`；后端配置加密（`SecretBox` / `access_key_encrypted`、`secret_key_encrypted`）；SSRF 防护（生产必须 HTTPS、拒绝私网/回环）；`providers()` 能力矩阵；`verifiedProviders()`（当前空）；`test()` 完整探针链 |
| 选路与配额 | `app/Services/StorageRouter.php`、`storage_reservations` | 按 priority 选路、容量预留、释放；容量为数据库会计口径 |
| 迁移状态机 | `app/Services/StorageMigrationService.php` | `pending → source_verified → target_uploaded → target_verified → metadata_committed → [source_cleanup_pending] → completed`；`retryable_failed` / `manual_review_required` / `cancelled`；目标 SHA-256 回读；源清理需 `--delete-source --confirm-source-delete` |
| 数据表 | `database/migrations/20261212_001/003/004` | `storage_backends`、`storage_object_migrations` 等；`archive_files.storage_backend_id`、`media.storage_backend_id` |
| 运维 CLI | `bin/storage-backend-health.php`、`bin/storage-reconcile.php`、`bin/storage-migrate-backends.php`、`bin/storage-backends-backfill.php`、`bin/file-integrity-check.php` | 健康探针、对账、迁移、回填、完整性 |

## 2. 已实现 Provider 与占位/未实现 Provider

以 `StorageBackendService::providers()` 与 `ObjectStorage::assertProviderSupported()` 为准：

| Provider ID | 展示名 | 签名实现 | code_supported | unit_tested | integration_tested | real_provider_verified | production_approved | 说明 |
|---|---|---|---:|---:|---:|---:|---:|---|
| `s3` | AWS S3 | AWS SigV4 | 是 | 是 | 否（仅本地 fake S3 仿真） | 否 | 否 | 未接入真实 AWS |
| `cos` | 腾讯云 COS | 复用 AWS SigV4 | 是 | 是 | 否 | 否 | 否 | 未真实验证 |
| `minio` | MinIO | 复用 AWS SigV4 | 是 | 是 | 否 | 否 | 否 | 未真实验证 |
| `r2` | Cloudflare R2 | 复用 AWS SigV4 | 是 | 否 | 否 | 否 | 否 | 未单独验证 |
| `custom` | 其他 S3 兼容 | 复用 AWS SigV4 | 是 | 否 | 否 | 否 | 否 | 未验证 |
| `oss` | 阿里云 OSS | **OSS4-HMAC-SHA256 未实现** | 否 | 否 | 否 | 否 | 否 | `ObjectStorage::assertProviderSupported()` 显式抛 `E_PROVIDER_SIGNER_UNSUPPORTED` 拒绝写入 |

结论：

- **无任何 Provider 为真实云验证/生产批准**（`verifiedProviders()` 返回 `[]`；`isProductionApproved()` 恒 false）。
- 本地 fake S3（`tests/Support/fake-s3-router.php`）**不做签名校验**，只能证明协议调用链与状态机，不能证明真实云签名正确性。
- `StorageBackendService::save()` 对未 production-approved 的 Provider 写审计 `storage.backend.unverified_provider`，但不阻止写入（OSS 例外，被签名能力拒绝）。

## 3. 各 Provider 认证机制与能力对照

| 维度 | 阿里云 OSS | AWS S3 | S3 兼容（COS / R2 / MinIO / custom） |
|---|---|---|---|
| 认证/签名 | OSS4-HMAC-SHA256（专有规范；**当前未实现**） | AWS SigV4 | 多数兼容 AWS SigV4（各厂商兼容边界需真实校验；COS 是否与 SigV4 完全一致需真实测试） |
| 当前代码状态 | 显式拒绝（`E_PROVIDER_SIGNER_UNSUPPORTED`） | 代码完整、仅仿真 | 代码复用 SigV4、仅仿真 |
| 寻址方式 | virtual-hosted（代码 target 支持） | virtual-hosted / path | virtual / path / auto（代码支持） |
| 预签名 GET URL | 需 OSS 签名算法（未实现） | SigV4 Query 预签名（已实现，离线） | SigV4 预签名（已实现，离线；兼容性待真实验证） |
| 分片/断点上传 | 未实现（单次 PUT，`max_upload_bytes` 默认 512 MiB） | 未实现 | 未实现 |
| 服务端加密 | 依赖厂商 bucket 配置，代码未显式发送加密头 | 同左 | 同左 |
| 客户端内容校验 | SHA-256 本地/回读校验（实现无关） | 同左 | 同左 |
| CDN 支持 | `public_cdn_base`（代码支持） | 同左 | 同左 |

## 4. 当前未实现功能 / 已知缺口（代码审查）

1. **OSS4 签名与 OSS 预签名未实现**（`ObjectStorage` L45–56 显式拒绝）。
2. **真实 Provider 验证缺失**：所有 Provider 的 `real_provider_verified=false`、`production_approved=false`；`integration_tested=false`（COS/S3/MinIO）或 `unit_tested=false`（R2/custom）。
3. **无分片/断点续传**；大文件单次 PUT 受 `max_upload_bytes`（512 MiB）和超时 `upload_timeout`（60s）约束。
4. **无显式幂等/条件写入**（`If-None-Match` 等）与 5xx 自动重试（迁移任务层有 `retryable_failed` 人工/命令重试，但单次 `putObject` 不内置重试）。
5. **`Storage::mode()` 仅 local / mirror**，`object_primary` 不支持（对象为主副本模式未建设）。
6. **Driver 契约未抽象为接口**（当前 `ObjectStorage` 静态方法 + `Storage` 门面；无独立 `StorageDriverInterface`）。若后续引入多签名实现，需要在不破坏现有 `ObjectStorage` 调用方的前提下扩展。
7. **来源/审计**：`StorageBackendService` 记录健康与审计，但真实云操作日志依赖云厂商侧，代码未归档每对象操作审计（仅业务审计）。
8. **`verifiedProviders()` 当前为空**：后台可保存未验证 Provider 并写审计，不阻止写入。

## 5. 安全风险

| 风险 | 现状 | 缓解/要求 |
|---|---|---|
| 凭据泄露 | 后端凭据使用 `SecretBox` 加密落库；`.env` / 环境变量注入；报告不输出 | 轮换机制依赖运维；禁止写入源码/报告/日志 |
| SSRF | `StorageBackendService::save()` 拒绝私网/回环/链路本地 endpoint；生产强制 HTTPS | 真实测试 Bucket 需独立账号、最小权限（仅测试桶前缀）；禁止对生产桶做删除测试 |
| 签名错误 | 仅 fake S3（不验签）覆盖，真实云可能因 Canonical Request/时钟/region/寻址差异失败 | 必须用真实测试 Bucket 验证 PUT/HEAD/GET/DELETE/预签名 |
| 私有对象泄露 | 私有档案下载走源站预签名，不走 CDN；`public_cdn_base` 禁止用于私有 | 真实环境验证未授权访问返回 403 |
| 误删源文件 | 迁移默认保留源，删除需双重确认且目标已 verify + metadata committed | 真实测试只用临时探针对象（`__g4_drill__/`），不删真实用户文件 |
| 跨环境混用 | 无强制环境隔离字段 | 测试 Bucket/账号与生产完全分离 |

## 6. 运维复杂度与迁移成本

| Provider | 接入代码改动 | 运维复杂度 | 迁移/切换成本 | 真实验证难度 |
|---|---|---|---|---|
| AWS S3 | **无代码改动**（已有 SigV4）；只需配置 + 真实验证 | 中（IAM、region、计费、跨境网络/合规需确认） | 通过既有 `storage-migrate-backends.php` 状态机迁移对象，迁移成本与 Provider 无关 | 需真实 AWS 测试桶 |
| 腾讯云 COS（S3 兼容路线） | 无代码改动（复用 SigV4）；需真实验证兼容性 | 中（国内访问/备案环境友好；控制台策略） | 同上 | 需真实 COS 测试桶 |
| Cloudflare R2 / MinIO / 其他 S3 兼容 | 无代码改动；兼容性需逐一真实验证 | R2：低；自建 MinIO：高（需自运维集群/备份） | 同上 | 需真实账号或独立 MinIO 实例 |
| 阿里云 OSS | **需实现 OSS4 签名 + 预签名**（Phase 3，代码改动） | 中 | 同上；实现后需回归签名/预签名/迁移全链路 | 需实现后真实 OSS 测试桶 |

## 7. 推荐供应商及依据

**推荐路线（首选）：S3 兼容对象存储，优先在「腾讯云 COS」或「AWS S3」中由负责人择一作为生产候选；本地验证阶段可用独立运行的真实 MinIO 实例（非测试仿真）作为补充，但 MinIO 结果不能替代真实云对象存储验收。**

依据：

1. **零代码改动即可进入真实验证**：`ObjectStorage` 已实现 AWS SigV4 全链路（PUT/HEAD/GET/DELETE/预签名/List），`StorageBackendService` 已支持 `s3/cos/minio/r2/custom`；当前 G4 的阻塞主要是缺真实测试桶和凭据，而不是缺代码。
2. **风险最小**：先真实验证现有 SigV4 实现，可将 G4 从 BLOCKED 推进为 PASS；无需在未验证基础架构前新增一套专有签名代码。
3. **OSS 的定位**：若负责人因国内合规/成本/既有账号必须使用阿里云 OSS，则需要 Phase 3 实现 OSS4-HMAC-SHA256 签名与 OSS 预签名（**当前未开始，等待负责人确认**）；实现后仍需真实 OSS 测试桶验证。
4. **COS vs AWS S3**：两者均走现有 SigV4 路径；COS 与项目现有国内部署（1Panel/国内域名语境）更贴近，但需以真实测试桶验证兼容性；AWS S3 作为标准参照兼容性最稳。最终由负责人按账号/合规/成本决定。
5. **不推荐在未获确认前直接实现 OSS4**：避免在供应商未定前引入未经真实环境验证的专有签名代码。

## 8. 负责人决策记录（待填写）

| 决策项 | 选项 | 负责人选择 | 日期 |
|---|---|---|---|
| 生产主 Provider | A. 腾讯云 COS（S3 兼容）／B. AWS S3／C. 阿里云 OSS（需 Phase 3 实现 OSS4）／D. 其他（需注明） | **待确认** | — |
| 是否授权实现 OSS4 签名 | 是（仅当选择 C 时）／否 | **待确认** | — |
| 真实测试 Bucket 与最小权限凭据提供方式 | Secret 环境变量注入 / 负责人指定路径 | **待提供** | — |
| 真实验证执行授权 | 授权在独立测试桶执行上传/下载/校验/删除探针 | **待授权** | — |

> 在负责人完成上表确认前：**不实现 OSS4 或其他厂商专有签名**；G4 保持 BLOCKED；`verifiedProviders()` 保持为空；任何 Provider 不得标记 `real_provider_verified=true`。

## 9. Phase 1 对象存储实施差距（供 Phase 2/3 排期）

| 阶段 | 待完成 | 依赖 |
|---|---|---|
| Phase 2 设计 | 文件生命周期测试矩阵（小/大文件、幂等、超时、权限、预签名、故障注入）；明确是否要抽 `StorageDriverInterface`；错误码/重试策略统一文档 | 本报告与负责人 Provider 决策 |
| Phase 3 实现 | 若选 OSS：OSS4 签名 + 预签名 + 真实测试；若选 S3/COS：主要为兼容性修复与真实 Provider 集成测试（非 Fake） | 负责人决策 + 真实测试桶 |
| Phase 4 真实环境 | 测试 Bucket、最小权限 AK/SK、TLS、隔离前缀、审计与清理授权 | 负责人提供资源与授权 |
| Phase 5 验证 | 执行 `tools/g4_real_object_storage_check.php`（需扩展覆盖：大文件、权限不足、对象不存在、预签名过期、网络中断/5xx、目标已存在、校验失败、迁移状态机真实云回归）并归档原始证据 | 以上 |
| 状态更新 | 真实通过后才可更新 `StorageBackendService::providers()` 的 `real_provider_verified` / `production_approved` 与 `verifiedProviders()` | 真实证据 + 评审 |

**当前 G4 状态：BLOCKED（无真实 Provider 凭证与测试桶）。**
