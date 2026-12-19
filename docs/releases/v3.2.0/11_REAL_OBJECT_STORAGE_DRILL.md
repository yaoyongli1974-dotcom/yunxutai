# 11 · 真实云对象存储验证

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 执行工具：OpenCode（环境变量/代码/网络只读核查）

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_REAL_OBJECT_STORAGE_CREDENTIALS
```

本轮环境变量中**不存在**任何真实云对象存储凭据（`AWS_*` / `S3_*` / `COS_*` / `R2_*` / `MINIO_*` / `OSS_*` 均未设置；`env | grep -iE 'AWS_|S3_|COS_|R2_|MINIO_|OSS_|ALIYUN'` 无输出）。按任务书 §6.5，不得以本地 fake S3 结果替代真实云验证；本阶段标记 **BLOCKED**，未对任何真实对象存储执行读写/删除。

## 2. 适配器能力核查（代码只读）

`app/Core/ObjectStorage.php`（730 行，零第三方 SDK）：

| 能力 | 实现情况 |
|---|---|
| 签名 | AWS Signature Version 4（PUT/GET/HEAD/DELETE）+ Query String 预签名 GET URL |
| 寻址 | `addressing_style` = auto/virtual/path；virtual-hosted 适配 COS/OSS 等 |
| 端点安全 | 非 local 后端拒绝私网/回环/链路本地地址（`StorageBackendService` 校验） |
| 已实现 `putObject / headObject / getObjectResult / verifyObject / listObjects / deleteObjectResult / presignedGetUrl` | 是 |
| 阿里云 OSS | **不支持**：OSS4-HMAC-SHA256 与 AWS SigV4 不兼容，`StorageBackendService::assertProviderSupported` 抛 `E_PROVIDER_SIGNER_UNSUPPORTED` 并拒绝 |
| 生产准入 | `StorageBackendService::isProductionApproved()`——`verifiedProviders()` 当前为空；所有云厂商 `real_provider_verified=false`、`production_approved=false`（`StorageBackendService::providers()` 元数据） |

厂商可用性（`StorageBackendService::PROVIDERS`）：`cos`、`oss`（禁止）、`s3`、`minio`、`r2`、`custom`。元数据自述均“仅通过本地 S3 协议仿真，未验证真实 X”。

## 3. 任务书 §6.3 必测能力状态

| # | 能力 | 状态 | 说明 |
|---|---|---|---|
| 1 | 身份认证（SigV4） | 仅仿真验证 | fake S3 不做签名校验（`tests/Support/fake-s3-router.php` 注释明示） |
| 2 | Bucket 访问 | 未验证真实 | — |
| 3–4 | 上传 / 大文件上传 | 未验证真实 | 集成测试覆盖本地仿真 |
| 5–7 | 下载 / HEAD / SHA-256 校验 | 未验证真实 | 仿真覆盖 |
| 8–9 | 覆盖 / 重名文件处理 | 未验证真实 | — |
| 10 | 私有对象访问 | 未验证真实 | — |
| 11 | 预签名 URL | 代码实现（离线签名计算），未对真实服务验证 | — |
| 12–13 | 网络超时 / 5xx 重试 | 仅代码路径（fake S3 故障注入 Key 片段） | — |
| 14 | 分片/断点上传 | 未实现（单次 PUT，上限 `max_upload_bytes` 512 MiB） | — |
| 15 | 文件删除安全门 | 仿真覆盖（v2.8 状态机 + 二次确认 + 读回校验） | — |
| 16 | 迁移状态与位置一致性 | 仿真覆盖（`storage-migrate-backends.php`） | — |

## 4. 故障注入状态

| 注入 | 预期错误 | 实际 |
|---|---|---|
| 网络中断 / 认证失败 / Bucket 不存在 / 对象不存在 / SHA-256 不匹配 / 5xx / 超时 | 对应错误码 | 仅通过 `fake-s3-router.php` 的 Key 片段（`__fake_fail_put__` 等、`__corrupt__`）在本地仿真覆盖；**真实服务未测** |

## 5. 解除阻断所需输入

- 任选一个真实提供商的最小权限**测试**凭据（独立测试桶/前缀，非生产桶删除性测试）：`endpoint`、`bucket`、`region`、`access_key`、`secret_key`、`addressing_style`、可选 `public_cdn_base`、预签名 TTL。
- 仅通过 Secret/受控环境变量注入，禁止写入 `.env.example`、报告或 Git。
- 验收：上传 → HEAD → 下载 → SHA-256 一致 → 私有对象未授权访问拒绝 → 预签名 URL 过期；覆盖/重名；删除安全门；故障注入（断网/超时/5xx/对象不存在/SHA 篡改）；DB 记录与对象一致性；凭据撤销后拒绝。

## 6. 是否影响发布

**是**（门禁 G4 BLOCKED）。在真实云对象存储未验证前，`StorageBackendService::isProductionApproved()` 对所有厂商为 false，生产只能使用本地存储或自行承担未验证 Provider 风险（会写审计 `storage.backend.unverified_provider`）。
