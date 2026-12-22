# 68 · Phase 2.2 基线、代码盘点与环境核验（T00）

- 执行时间：2026-12-22T14:49:53+08:00
- 环境类型：LOCAL（本地开发/测试环境，**无真实 COS 资源**）
- 代码 SHA：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`（= Phase 2.1.2 最终文档提交）
- 代码验证 SHA（Phase 2.1.2）：`1415d6e1b3f49c996a6fbc344ed8d9150c4450a1`
- 基线提交：`4839d04ae405dbab7f75cbdaa4626cba70a52877`
- 分支：`audit/v3.2.0-release-readiness`
- 远程验收分支：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`（本地=远程）
- `origin/main`：`64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`（未变更）
- 工作区：clean（`git diff --check` 通过）
- 执行工具：OpenCode

## 1. Git 基线核验

```
$ git status --short --branch
## audit/v3.2.0-release-readiness
$ git rev-parse HEAD
fdea499f4f7ffb353b11241cd7ea1c4813d18b43
$ git ls-remote origin refs/heads/audit/v3.2.0-release-readiness refs/heads/main
fdea499f4f7ffb353b11241cd7ea1c4813d18b43	refs/heads/audit/v3.2.0-release-readiness
64df267ef13a9b5cf26ca84f98d7c2f8ef22f019	refs/heads/main
```

最近提交：

```
fdea499 docs(storage): Phase 2.1.2 最终验收报告与 CI 证据归档
d5ee035 docs(storage): Phase 2.1.2 COS Multipart 业务闭环验收文档与 CI 证据
1415d6e feat(storage): Phase 2.1.2 COS Multipart 接入 Web/API 档案上传业务闭环
4839d04 docs(release): 回填 Phase 2.1 最终 SHA fbc4c96 的 CI 证据（run 50508982108）
fbc4c96 feat(storage): Phase 2.1 COS Multipart、条件写入、统一重试与存储监控
```

与预期基线一致；无 Phase 2.1.2 之后的额外代码提交（本轮 Phase 2.2 开始前仅文档提交 `fdea499` 在 `1415d6e` 之后）。

## 2. 代码基线核查（实际文件）

| 文件 | 状态/职责 |
|---|---|
| `app/Core/ObjectStorage.php` | AWS SigV4、virtual-hosted、PUT 重试、Multipart API（initiate/uploadPart/listParts/complete/abort）、`If-None-Match` 条件写入、HEAD/GET/DELETE retry、超时配置 |
| `app/Services/CosMultipartService.php` | 底层 COS Multipart 生命周期（INIT/UPLOADING/PARTS_UPLOADED/COMPLETING/VERIFYING/COMPLETED/FAILED/ABORTING/ABORTED/EXPIRED）、`cleanupExpired`、`listIncomplete` |
| `app/Services/CosMultipartUploadService.php` | 业务上传任务：认证/租户/授权/配额/登记/幂等/恢复（RECOVERY_REQUIRED）/审计；`create/status/parts/uploadPart/complete/abort/recover` |
| `app/Controllers/CosMultipartUploadController.php` | Web 入口（`/uploads/multipart*`，Auth+CSRF，raw php://input） |
| `app/Api/Controllers/CosMultipartUploadController.php` | API 入口（`/api/v1/uploads/multipart*`，api-auth，JSON 输入与 raw 分片） |
| `public/assets/js/cos-multipart-upload.js` | Web 增量大文件上传组件（分片/进度/取消/SHA-256，无 COS 凭据） |
| `app/Services/ArchiveStorageService.php` | 实现正式档案安全检查、元数据登记、SHA-256/大小校验、配额提交 |
| `app/Services/StorageBackendService.php` | 存储池、凭据加密、provider 能力矩阵（当前 cos 未验证） |
| `app/Services/StorageMigrationService.php` | v2.8 迁移状态机（未重写） |
| `database/migrations/20261219_001_cos_multipart_uploads.php` | `storage_multipart_uploads` 基础表 |
| `database/migrations/20261219_002_cos_multipart_business_fields.php` | 业务字段、`SCANNING/REGISTERING/RECOVERY_REQUIRED` 状态、唯一 `registered_file_id` |
| `bin/storage-multipart-cleanup.php` | 过期/失败 Multipart 清理命令 |
| `bin/cos-diagnose.php` | 只读 COS 诊断命令 |
| `app/Services/StorageOperationLog.php` | 结构化操作日志（脱敏）与聚合 |
| `app/Services/Alert/AlertDispatcher.php` | 已含 7 条 COS 告警规则（operation_failure/auth_failure/checksum_mismatch/retry_exhausted/multipart_stale/migration_stalled/orphan_objects） |
| `tests/integration/v320_cos_phase21_test.php` | Phase 2.1 Fake S3 Multipart/条件写入/重试/监控回归 |
| `tests/integration/v320_cos_multipart_business_test.php` | Phase 2.1.2 API 业务闭环与权限回归（2 个用例） |
| `docs/releases/v3.2.0/50..67_*.md` | 此前批准/交付文档 |

## 3. 环境清单与实际核验

| 项 | 要求 | 实际（2026-12-22） | 结论 |
|---|---|---|---|
| COS Provider | 腾讯云 COS 唯一 | 仅代码实现；无真实资源 | **BLOCKED** |
| COS Bucket | 独立测试 Bucket | 无 `COS_BUCKET` | **BLOCKED** |
| Region | 实际 Bucket 地域 | 无 `COS_REGION` | **BLOCKED** |
| Endpoint | 腾讯云官方 COS Endpoint | 无 `COS_ENDPOINT` | **BLOCKED** |
| AK/SK | 独立最小权限测试凭据 | 无 `COS_ACCESS_KEY/COS_SECRET_KEY`（`env`/`.env` 均无） | **BLOCKED** |
| 测试前缀 | 专用隔离前缀 | 未提供 | **BLOCKED** |
| 测试数据库 | 独立测试库 | `jidian_test_v320_phase22`（本地 MariaDB 11.8.9） | 可用（仅 FAKE 测试） |
| 网络 | 测试环境可访问 COS | 未验证真实 COS 连通 | **NOT_RUN** |
| 告警接收端 | 独立测试接收端 | 无真实告警接收端（仅本地 webhook sink 演练历史） | **NOT_RUN** |
| 生产等价环境 | 独立 vhost/HTTPS/生产配置 | 无（本地 `APP_ENV=local`、PHP 内置服务器/CLI） | **BLOCKED** |

`php docs/releases/v3.2.0/tools/cos_real_provider_test.php` 实际输出：

```json
{
  "provider": "cos",
  "status": "NOT_RUN",
  "steps": [{"step":"precheck","status":"NOT_RUN","detail":"未配置 COS_BUCKET/COS_REGION/COS_ENDPOINT/COS_ACCESS_KEY/COS_SECRET_KEY；不得记为 PASS"}],
  "ok": false
}
```

`DB_DATABASE=jidian_test_v320_phase22 php bin/cos-diagnose.php` 输出（只读诊断）：

```
COS 诊断：配置缺失（endpoint,bucket,access_key,secret_key） driver=local enabled=no incomplete_multipart=0 stale_multipart=0 migration_stalled=0 recent_failures=1
```

（`recent_failures=1` 来自此前本地测试写入的脱敏操作日志，不代表真实 COS 故障。）

## 4. 本轮本地质量基线（无代码修改）

| 命令 | 结果 |
|---|---|
| `TEST_DB=jidian_test_v320_phase22 TEST_PORT=8230 FAKE_S3_PORT=8231 bash bin/test.sh` | exit 0，**通过 605 / 失败 0**（全部 FAKE/本地） |
| `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | `[OK] No errors` |
| `bash bin/secret-scan.sh` | 通过 |
| `git diff --check` | 通过 |
| `tools/cos_real_provider_test.php` | `NOT_RUN`（无凭据） |

## 5. 结论

Phase 2.2 执行基线清晰（`fdea499`），代码与本地测试状态正常；**真实腾讯云 COS 测试所需独立测试 Bucket、最小权限凭据、测试前缀、真实告警接收端与生产等价环境均未提供**。因此 G1–G7 中所有需要真实 COS/真实告警/生产等价环境的验收项均标记 `BLOCKED` 或 `NOT_RUN`，不得伪造 PASS。

需要的环境变量（仅经安全环境变量或 CI Secrets 注入，禁止写入仓库）：

```
COS_TEST_ENABLED=true
COS_ENVIRONMENT=test
COS_BUCKET=<独立测试桶>
COS_REGION=<bucket 地域>
COS_ENDPOINT=https://cos.<region>.myqcloud.com
COS_ACCESS_KEY / COS_SECRET_KEY
COS_TEST_PREFIX=phase22/
COS_ALLOW_DESTRUCTIVE_TESTS=true
```

（任务书所写 `COS_SECRET_ID/COS_SECRET_KEY` 为建议名；项目现有配置读取 `COS_ACCESS_KEY/COS_SECRET_KEY`（兼容旧 S3_*），若需同时兼容 `COS_SECRET_ID` 可在后续阶段显式映射，本轮未改配置。）
