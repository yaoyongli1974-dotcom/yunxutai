# 69 · Phase 2.2 真实 COS 凭据与权限测试（G1）

- 执行时间：2026-12-22T14:49+08:00
- 环境类型：LOCAL（无真实 COS 资源）
- 代码 SHA：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`
- 测试运行 ID：无（真实 COS 测试 `NOT_RUN`）
- 测试标记：`NOT_RUN`（未使用 FAKE/MOCK 结果冒充真实 COS）
- 执行工具：OpenCode

## 1. 结论

```text
G1 = BLOCKED
cos_environment_status = BLOCKED
```

独立测试 Bucket、最小权限凭据、测试前缀均未提供；没有执行真实 COS 认证/权限/错误凭据测试。本轮仅完成静态核查与准备（见 `68_COS_PHASE22_BASELINE_AND_ENVIRONMENT.md`）。

## 2. 测试输入/预期/实际

| 项 | 预期 | 实际 |
|---|---|---|
| 独立测试 Bucket | 非生产、独立前缀、可追溯 | 未提供（`COS_BUCKET` 为空） |
| 最小权限 AK/SK | 仅测试前缀对象读写删 + Multipart + ListBucket 限制 | 未提供（环境变量/`.env` 均无） |
| 错误 SecretId / SecretKey | 识别 401/403，不无限重试，不泄露密钥，不写正式档案 | **NOT_RUN**（无有效凭据可对照；本地 fake S3 不做签名校验，不能证明真实 COS 行为） |
| 无效 Region / 不存在 Bucket | 明确错误分类 | **NOT_RUN** |
| 无权限对象 Key | 403 且不误判为不存在 | **NOT_RUN** |
| 测试前缀隔离 | 所有对象位于 `phase22/run-<run-id>/` | **NOT_RUN** |
| 生产资源防误操作门禁 | `COS_TEST_ENABLED=true`、`COS_ENVIRONMENT=test`、`COS_ALLOW_DESTRUCTIVE_TESTS=true` | 代码已具备：`tools/cos_real_provider_test.php` 要求 HTTPS + `*.myqcloud.com` + 显式 `COS_CONFIRM=YES`，只清理自身探针对象；尚未对真实环境执行 |

## 3. 与凭证相关的现有代码核查

- `config/config.php`：`COS_ENDPOINT/COS_BUCKET/COS_REGION/COS_ACCESS_KEY/COS_SECRET_KEY/COS_CONNECT_TIMEOUT/COS_READ_TIMEOUT/COS_RETRY_LIMIT` 优先，旧 `S3_*` 兜底；生产启用存储但缺必填项抛 `E_STORAGE_CONFIG_INCOMPLETE`（fail-closed）。
- `app/Core/ObjectStorage.php`：401/403/404/412 不重试，408/429/5xx/网络错误可重试；错误响应不打印密钥；错误码通过 `<Code>` 提取。
- `app/Services/StorageBackendService.php`：存储池凭据 AES 加密落库，列表不回显密钥；拒绝私网/回环 endpoint（本地测试例外）。
- `app/Services/StorageOperationLog.php`：结构化日志脱敏。
- `tools/cos_real_provider_test.php`：含错误密钥访问验证步骤（预期 failed 401/403），当前因无凭据整体 `NOT_RUN`。
- `bin/cos-diagnose.php`：只读诊断输出配置是否完整、不输出密钥（本轮实测 `配置缺失（endpoint,bucket,access_key,secret_key）`）。

## 4. 原始证据与日志

- 本地 `php docs/releases/v3.2.0/tools/cos_real_provider_test.php` 输出：`status=NOT_RUN`（见 `68` 报告）。
- 本地测试：`TEST_DB=jidian_test_v320_phase22 ... bash bin/test.sh` → 605 通过 / 0 失败（FAKE，不计入真实 COS）。
- 密钥扫描：`bash bin/secret-scan.sh` → 通过。

## 5. 缺陷与下一步

- P0/P1：无（未执行真实操作，无新缺陷）。
- 阻塞项：缺少独立测试 Bucket + 最小权限凭据 + 测试前缀 + 授权。
- 下一步（需负责人提供资源）：按 `68` 报告配置环境变量后，先执行 `tools/cos_real_provider_test.php`（含错误密钥测试）并归档原始 JSON 到 `docs/releases/v3.2.0/evidence/phase22/`。

## 6. 验收结论

**G1 BLOCKED / NOT_RUN**；不得进入真实 COS 写操作或改变 Provider 状态。
