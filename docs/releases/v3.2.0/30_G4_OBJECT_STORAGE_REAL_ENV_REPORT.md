# 30 · G4 真实云对象存储环境验证报告

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`096f140194407dc5a496e1acb0b3a849e47339a5`
- 执行工具：OpenCode（只读代码审查 + 环境核验 + 校验脚本准备；未执行真实云端操作）

---

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_REAL_OBJECT_STORAGE_CREDENTIALS
```

当前环境不存在任何真实云对象存储凭据（`env | grep -iE 'AWS_|S3_|COS_|R2_|MINIO_|OSS_|ALIYUN'` 无输出），也没有独立测试 Bucket / 账号 / 访问策略。按任务书 §2.3 / §5，**未执行**任何真实对象存储操作，**未用本地 fake S3 或 Mock 结果冒充真实云验证**；G4 保持 **BLOCKED**。

## 2. 当前存储实现盘点（T03.1，代码审查）

| 组件 | 文件 | 现状 |
|---|---|---|
| 对象存储适配器 | `app/Core/ObjectStorage.php`（730 行，零第三方 SDK） | AWS Signature Version 4（PUT/GET/HEAD/DELETE、Query String 预签名 GET URL）；`putObject`、`headObject`、`getObjectResult`、`verifyObject`、`listObjects`、`deleteObjectResult`、`presignedGetUrl`；支持 `addressing_style` auto/virtual/path |
| 存储后端配置/元数据 | `app/Services/StorageBackendService.php` | `PROVIDERS = ['cos','oss','s3','minio','r2','custom']`；`providers()` 中全部厂商 `real_provider_verified=false`、`production_approved=false`；`verifiedProviders()` 返回空 → `isProductionApproved()` 对所有厂商为 false；非 production-approved 保存时写审计 `storage.backend.unverified_provider` |
| 阿里云 OSS | `ObjectStorage::assertProviderSupported()`（L50–56）、`StorageBackendService` L103 | **OSS4-HMAC-SHA256 未实现**：显式抛 `E_PROVIDER_SIGNER_UNSUPPORTED` 并拒绝写入。不得将 S3 兼容测试描述为阿里云 OSS 验证通过 |
| 后端配置校验 | `StorageBackendService::save()` | endpoint 必须 http/https URL；production 下必须 https；拒绝 URL 中 userinfo/query/fragment；**拒绝私网/回环/链路本地地址**（SSRF 防护）；凭据以 SecretBox 加密存储（`access_key_encrypted`/`secret_key_encrypted`） |
| 存储路由/配额 | `app/Services/StorageRouter.php` | `candidates`、`pick`、`reserve`、`reserveOn`、`releaseBackend`、`heldBytes`（预留/容量） |
| 存储迁移状态机 | `app/Services/StorageMigrationService.php` | 状态：`pending → source_verified → target_uploaded → target_verified → metadata_committed → [source_cleanup_pending] → completed`；可重试/人工复核/终止/恢复；源清理状态独立；详见 `31` 报告 |
| 存储迁移 CLI | `bin/storage-migrate-backends.php` | `--status`、dry-run 默认、`--apply`、`--resume`、`--retry`、`--verify-only`、`--failed-only`、`--cancel`、`--resolve-manual-review`+`--confirm-manual-review`、`--delete-source`+`--confirm-source-delete`、`--json` |
| 存储对账/健康 | `bin/storage-reconcile.php`、`bin/storage-backend-health.php`、`bin/file-integrity-check.php` | 对账、探针、文件完整性检查（本地可用；真实桶未测） |
| 后端测试 | `tests/integration/v280_storage_p1_test.php`、`v280_storage_p2_test.php`、`v280-storage-pool.php`、`v280_storage_reliability_test.php`、`v271-storage-lifecycle.php` | 仅在 `tests/Support/fake-s3-router.php`（本地 S3 协议仿真，**不做签名校验**）上运行 |

**结论**：除阿里云 OSS 外，S3/COS/R2/MinIO 走同一 AWS SigV4 实现，但当前没有任何真实厂商验证记录；OSS4 需单独实现签名（不在本任务范围）。

## 3. 真实环境前置检查（T03.2）

| 检查项 | 当前状态 |
|---|---|
| 独立测试 Bucket | 无 |
| 独立测试账号 / 最小权限 AK/SK | 无 |
| TLS endpoint | 无 |
| 服务端加密 / Bucket 访问策略 / 生命周期策略 | 无 |
| 跨环境隔离 / 费用配额 | 无 |
| 可追溯操作日志 | 无 |
| 环境变量注入凭据 | 未设置 |

## 4. 真实对象存储必测项映射（T03.3，全部待真实环境执行）

| # | 测试项 | 代码能力 | 当前证据状态 |
|---|---|---|---|
| 1 | 上传小文件 | `putObject` | 仅 fake S3 仿真（不校验签名）— **NOT VERIFIED（真实云）** |
| 2 | 上传较大文件 | `putObject`（单次 PUT，`max_upload_bytes` 默认 512 MiB） | 同上 |
| 3 | 下载并验证内容 | `getObjectResult` | 同上 |
| 4 | SHA-256 回读一致性 | `getObjectResult` / `verifyObject` | 同上 |
| 5 | 文件大小一致性 | `headObject` / `getObjectResult` | 同上 |
| 6 | MIME 类型校验 | 应用层上传校验 + `putObject` Content-Type | 本地测试覆盖；真实云未测 |
| 7 | 重复上传幂等性 | 对象键按磁盘路径确定性生成；`StorageMigrationService::ensureTask` 唯一 task_key | 仿真覆盖；真实云未测 |
| 8 | 网络中断 | 超时/异常处理 | 仿真故障注入；真实云未测 |
| 9 | 上传失败重试 | 迁移任务 `retryable_failed` / `resume` | 仿真覆盖；真实云未测 |
| 10 | 迁移任务中断恢复 | `resume`、租约 `LOCK_SECONDS=900`、`recover` | 仿真覆盖；真实云未测 |
| 11 | 目标文件已存在时处理 | 先 `verifyObject` 目标；一致则复用，不一致拒绝 | 仿真覆盖；真实云未测 |
| 12 | 目标文件校验失败 | 状态停留/失败，不提交归属 | 仿真覆盖；真实云未测 |
| 13 | 源文件删除安全门 | 默认保留源；需 `--delete-source --confirm-source-delete`；源清理前要求目标 verified + 元数据已提交 | 仿真覆盖；真实云未测 |
| 14 | 权限不足（403/凭据无效） | 适配器返回错误 | 未测 |
| 15 | 对象不存在 | `headObject` 返回 missing；`deleteObjectResult` not_found | 仿真覆盖；真实云未测 |
| 16 | 临时 URL 过期 | `presignedGetUrl` 支持 `ttlSeconds`/时间戳 | 仅离线签名生成测试；真实服务未测 |
| 17 | 非法路径/越权访问 | 路径策略 `app/Core/FilePathPolicy.php`、`Storage` 访问控制、Policy | 本地测试覆盖；真实云未测 |

- **关键安全属性**：`StorageMigrationService` 仅在目标 `verifyObject` 通过、元数据已提交（`metadata_committed`）且源删除双重确认后才清理源文件（见 `31` 报告）。本轮**未删除任何真实用户文件**。
- 所有真实测试必须在独立测试桶的独立前缀进行（脚本默认 `__g4_drill__/`），不触碰生产桶与真实用户对象。

## 5. 验证脚本（本轮新增，未对真实云执行）

- 文件：`docs/releases/v3.2.0/tools/g4_real_object_storage_check.php`
- 功能：读取环境变量 `G4_PROVIDER/G4_ENDPOINT/G4_BUCKET/G4_REGION/G4_ACCESS_KEY/G4_SECRET_KEY/G4_PREFIX/G4_CONFIRM`；对独立探针 key `__g4_drill__/probe-<random>.bin` 执行：PUT → HEAD（状态+大小）→ GET（内容长度 + SHA-256）→ `verifyObject` → 预签名 URL 生成（离线）→ DELETE 探针 → 确认已删除；输出 JSON（不含密钥）。
- 安全守卫：`G4_PROVIDER=oss` 直接拒绝（`E_PROVIDER_SIGNER_UNSUPPORTED`）；`G4_CONFIRM=YES` 必需；`G4_PREFIX` 必需且不为空。
- 验证结果：`php -l` 无语法错误；无 `G4_CONFIRM` 时实际运行返回 JSON `ok=false` 且 exit 1（precheck FAIL，未发起任何网络请求）。
- **未配置真实凭据，未执行真实云端步骤。**

## 6. 解除阻断所需资源

- 任一真实提供商（AWS S3 / 腾讯云 COS / Cloudflare R2 / 独立真实 MinIO 实例）的独立测试 Bucket 与最小权限凭据：`endpoint`、`bucket`、`region`、`access_key`、`secret_key`、`addressing_style`、可选 `public_cdn_base`；仅经受控环境变量/Secret 注入，禁止写入仓库/报告/`.env.example`/CI 日志。
- 如需阿里云 OSS：须先实现 OSS4 签名适配器（本轮不做）。
- 授权用于测试桶探针操作（含删除临时探针对象）。

## 7. 是否影响生产发布

**是**。G4 保持 **BLOCKED**；在真实云对象存储核心读写、回读校验、失败恢复与源删除安全门验证完成前，不能将特定云厂商标记为生产可用。
