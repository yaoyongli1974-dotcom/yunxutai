# 51 · 腾讯云 COS Provider 实现核查与生产化收敛（T01/T02/T06）

- 执行时间：2026-12-19（+08:00）
- 基线 HEAD：`46c72db...` → 本轮变更后（见最终报告）
- 分支：`audit/v3.2.0-release-readiness`
- 范围：仅腾讯云 COS；未实现 AWS S3 / OSS / R2 / MinIO 专属工作；未重写迁移状态机

---

## 1. 现有实现核查（T01）

| 能力 | 现状 | 本轮处理 |
|---|---|---|
| Endpoint 配置 | `ObjectStorage::cfg/target`、后台存储池 `storage_backends.endpoint`；`COS_ENDPOINT` 支持 | 新增 `COS_*` 环境变量映射（优先于旧 `S3_*`） |
| Region 配置 | `region` 参与 SigV4 scope；`COS_REGION`（默认 `ap-guangzhou` 示例） | 新增映射 |
| Bucket 配置 | `bucket` 参与 virtual-hosted host；`COS_BUCKET` | 新增映射 |
| AccessKey / SecretKey 安全读取 | 旧路径读环境变量；存储池使用 `SecretBox` 加密落库、列表不回显 | 新增 `COS_ACCESS_KEY` / `COS_SECRET_KEY` 映射；日志/报告不输出；CI Secrets 注入 |
| 签名认证 | AWS SigV4（`S3SyncClient::buildSignedHeaders`） | 复用，未改签名算法（COS 兼容接口；历史 PR #9/#10 已修复 virtual-host 与 cURL PUT） |
| 上传 | `putObject`：cURL `CURLOPT_UPLOAD` 流式 PUT，Content-Length 由传输层生成，禁用 Expect | 复用；新增 PUT 可重试状态重试（网络/408/429/5xx）与连接超时配置 |
| 下载 | `getObjectResult`：cURL 流式读取并计算 SHA-256，可落盘 | 复用；连接超时配置化 |
| 删除 | `deleteObjectResult`：返回 deleted/not_found/failed/unknown/disabled | 复用；超时配置化 |
| 对象覆盖保护 | **未实现**：确定性对象键覆盖写；无 If-None-Match/条件头 | 未添加未验证特性；在 `52`/`55` 登记 NOT_VERIFIED |
| Multipart 上传 | **未实现**：单次 PUT，`max_upload_bytes` 默认 512 MiB | 未添加未验证特性；登记 NOT_VERIFIED |
| 临时签名 URL | `presignedGetUrl` 离线 SigV4 Query GET（TTL 30–3600s）；预签名上传 URL 未实现 | 复用；真实 COS 访问验证待凭据 |
| SHA-256 校验 | `hash_file`/流式 GET/`verifyObject`；不把 ETag 当摘要 | 复用 |
| 错误码映射 | PUT 从 XML `<Code>` 提取错误码；其他方法返回 HTTP code/正文片段 | 新增 `extractErrorCode()`（PUT 重试信息使用）；其他方法保留既有返回结构（兼容） |
| 失败重试 | 原无驱动级重试；迁移状态机有 `retryable_failed`/`resume/resetRetryable` | **新增** PUT 驱动级重试（`COS_RETRY_LIMIT`，默认 0，最大 10；仅网络不可达/408/429/5xx；每次重试重签名并 rewind 文件）；GET/HEAD/DELETE 仍依赖迁移/探针任务层重试 |
| 超时控制 | 原 cURL connect 硬编码 10s；upload/download/head/delete/list 从旧 config 默认读取（未在 config 定义） | 新增 `COS_CONNECT_TIMEOUT`/`COS_READ_TIMEOUT` 与 `upload/download/head/delete/list_timeout` 配置定义和映射；PUT/GET 使用配置 connect timeout；其余使用配置操作超时 |

## 2. 配置、安全与密钥管理（T02）

修改文件：

- `config/config.php`：`storage` 块改为闭包构造：
  - `COS_ENABLED=true` 且未显式设 `STORAGE_DRIVER` 时启用 `s3`；`STORAGE_DRIVER=cos` 归一为 `s3`；显式 `STORAGE_DRIVER` 优先。
  - `COS_ENDPOINT/COS_BUCKET/COS_REGION/COS_ACCESS_KEY/COS_SECRET_KEY/COS_PREFIX/COS_PUBLIC_CDN_BASE/COS_PRESIGN_TTL/COS_CONNECT_TIMEOUT/COS_READ_TIMEOUT/COS_RETRY_LIMIT` 优先，旧 `S3_*` 兜底。
  - 新增 `connect_timeout`、`read_timeout`、`retry_limit` 与各操作超时键，带上下限校验（connect 1–120s，read 5–3600s，retry 0–10）。
- `app/Core/ObjectStorage.php`：
  - `isEnabled()` 增补**生产 fail-closed**：`APP_ENV=production` 且声明 driver=s3/cos 但缺 `endpoint/bucket/access_key/secret_key` 时抛 `E_STORAGE_CONFIG_INCOMPLETE`，不再静默回退本地存储；`local/testing` 保持兼容（返回 false）。
  - `cfg()` 合并超时/重试键；PUT/GET 使用 `connect_timeout`；各操作使用对应超时配置。
  - PUT 重试循环（仅可重试错误，指数退避上限 2s，每次重签名，重试前 rewind）。
  - 新增私有 `extractErrorCode()`、`isRetryableStatus()`。
- `.env.example`：新增 `COS_*` 配置段（空值占位，无真实密钥），注明 COS 为 Phase 2 唯一 Provider、生产 fail-closed、OSS4 未实现。
- `.github/workflows/ci.yml`：新增步骤 `Real COS provider test (NOT_RUN unless COS secrets are configured)`，通过 `secrets.COS_*` 注入；未配置时脚本输出 `NOT_RUN` 退出 0（不伪装 PASS），配置后运行真实探针。
- `docs/releases/v3.2.0/tools/cos_real_provider_test.php`：新增真实 COS 探针脚本（见 `52`）。

安全核验：

- 仓库无真实 COS 密钥；`bash bin/secret-scan.sh` 通过；`.env.example` 仅空占位。
- 凭据只从环境变量/CI Secrets 或后台加密配置读取；异常/输出不含密钥（脚本只输出 bucket/region/prefix/步骤结果）。
- 生产必须 HTTPS；存储池保存仍拒绝私网/回环 endpoint（既有逻辑未改）。
- 私有对象下载仍走源站预签名，不走公共 CDN（既有逻辑未改）。
- 私有 Bucket 不得改公共读：本轮未创建/修改任何真实 Bucket；文档约束保留。

## 3. Provider 状态（T06）

`StorageBackendService::providers()` **未修改**：

- `cos`: `code_supported=true, unit_tested=true, integration_tested=false, real_provider_verified=false, production_approved=false`；
- `verifiedProviders()` 仍为空；`isProductionApproved('cos')=false`。

原因：本轮**未执行当前真实 COS 回归**（无凭据）；仅发现历史 PR 描述与提交痕迹（见 `50`）。按任务要求“只有在真实 COS 测试证据满足要求后，才允许更新 Provider 状态”，因此保持未验证，等待真实测试证据后单独评审更新。新增测试 `tests/integration/v320_cos_provider_test.php` 锁定该状态，防止误标。

## 4. 新增/修改代码清单（本轮）

| 文件 | 修改 |
|---|---|
| `config/config.php` | `storage` 配置 COS_* 映射、超时/重试、driver 归一 |
| `app/Core/ObjectStorage.php` | 生产 fail-closed；超时配置；PUT 重试；错误码辅助 |
| `.env.example` | COS_* 配置项与安全说明 |
| `.github/workflows/ci.yml` | 真实 COS 测试步骤（无 Secrets 时 NOT_RUN） |
| `docs/releases/v3.2.0/tools/cos_real_provider_test.php` | 真实 COS 探针脚本（新增） |
| `tests/integration/v320_cos_provider_test.php` | 4 个配置/安全/状态回归测试（新增） |
| `tests/run.php` | 注册新测试文件 |

未修改：`StorageMigrationService`、数据库迁移、`StorageBackendService`、`S3SyncClient`、其他 Provider 实现。

## 5. 验证

- `php -l`：`config/config.php`、`app/Core/ObjectStorage.php`、`tests/integration/v320_cos_provider_test.php`、`tests/run.php`、`tools/cos_real_provider_test.php` 全部无语法错误。
- `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` → `[OK] No errors`。
- `TEST_DB=jidian_test_v320_phase2 TEST_PORT=8160 FAKE_S3_PORT=8161 bash bin/test.sh` → exit 0，**通过 596 / 失败 0**（原 592 + 新增 4）。
- `bash bin/secret-scan.sh` → 通过；`python3 yaml.safe_load(.github/workflows/ci.yml)` → 通过。
- 真实 COS：`tools/cos_real_provider_test.php` 输出 `status=NOT_RUN`（无 COS 凭据），见 `52`。

## 6. 未解决/未实现（真实缺口）

1. Multipart 分片上传/断点续传未实现（T01/T03 项）。
2. 覆盖保护（If-None-Match）未实现。
3. 预签名上传 URL 未实现（仅 GET 预签名）。
4. HEAD/GET/DELETE 无驱动级自动重试（依赖迁移任务/探针层重试）。
5. 真实 COS 全链路未执行（无凭据/测试桶），Provider 状态保持未验证。
6. T07 监控告警：仅既有审计/日志/健康探针，COS 专属指标与告警规则未建设（与 G5 告警缺口一并登记）。
