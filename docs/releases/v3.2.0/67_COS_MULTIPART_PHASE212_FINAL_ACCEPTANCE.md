# 67 · Phase 2.1.2 COS Multipart 业务闭环最终验收

- 执行时间：2026-12-21（+08:00）
- 分支：`audit/v3.2.0-release-readiness`
- 原始基线：`4839d04ae405dbab7f75cbdaa4626cba70a52877`
- 最终代码 SHA：`1415d6e1b3f49c996a6fbc344ed8d9150c4450a1`
- 最终 CI：`50848352094`（workflow_dispatch，profile=full，SHA=1415d6e）
- Provider 状态：`cos.real_provider_verified=false`，`production_approved=false`
- 真实 COS：`real_cos_test_status=NOT_RUN`

---

## 1. 最终结论

| 项 | 结论 |
|---|---|
| Phase 2.1.2 业务能力（COS Multipart 接入 Web/API 档案上传闭环） | **PASS（本地/Fake S3 + CI）** |
| 生产准入 / 真实 COS Provider | **BLOCKED**（无真实测试桶/凭据，真实验收未执行） |
| P0 / P1 | **0 / 0** |
| 合并 main / Tag / Release / 生产部署 | **未执行** |

本阶段不是“重新做 COS 适配器”，而是将 Phase 2.1 已实现的底层 `ObjectStorage`/`CosMultipartService` 能力接入真实档案上传业务链路。代码改动只涉及 Phase 2.1.2 交付范围，未改 `app/Core/ObjectStorage.php`、未重写迁移状态机/SHA-256、未实现新 Provider、未开放预签名直传、未放宽安全/配额。

## 2. 代码与交付 SHA

| 提交 | 说明 |
|---|---|
| `1415d6e1b3f49c996a6fbc344ed8d9150c4450a1` | Phase 2.1.2 代码与测试（10 文件，+1060）：`CosMultipartUploadService`、Web/API `CosMultipartUploadController`、`storage_multipart_uploads` 业务字段迁移 `20261219_002`、API/Web 路由、Web 上传 UI、业务链路测试 |
| `d5ee035` | 文档 62–66 + CI 证据文件归档（纯文档） |
| 本报告提交 | 追加 67 最终验收（纯文档） |

远程验收分支已在代码提交后推送至 `1415d6e`；文档提交也随后推送。`origin/main` 始终为 `64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`。

## 3. 实现范围与真实路径

### 3.1 服务层

- `app/Services/CosMultipartUploadService.php`：业务编排层，public `create/status/parts/uploadPart/complete/abort/recover`；private `ownedRow/statusPayload/selectBackend/backendArray/publicBackend/choosePartSize/maxParts/decode/safeError/safeErrorSummary`。
- `create()`：登录检查 → 文件名 basename → MIME 白名单（`config uploads.allowed`）→ 大小校验（非视频 20MiB、视频 50MiB，本阶段不放宽）→ `expected_sha256` 格式 → `ResourceOwnershipService::forArchive` + `ArchiveService::getVisible` → `ArchiveStorageService::prepareUpload` 配额预留 → 选择 active 的 `provider=cos` 后端 → 服务端生成 64-hex `upload_key` 与 object key → 调用底层 `CosMultipartService::create(..., if_none_match=true)` → 写业务字段 → `Audit upload.create` → 异常补偿 abort + release。
- `status()/parts()`：仅返回状态、字节数、分片序号/大小/SHA、可执行动作；不返回 COS `upload_id`、密钥或签名 URL。
- `uploadPart()`：服务端接收原始分片字节 → 临时文件 → `CosMultipartService::uploadPart` → `Audit upload.part.success/reused/failed`。
- `complete()`：幂等重放 → 底层 complete + expected SHA → `SCANNING→REGISTERING` → `StorageBackendService::find(backend_id)` 得到后端凭据（显式检查 endpoint/bucket/ak/sk，不依赖全局 `storage.driver`）→ `ObjectStorage::getObjectResult` 回读并校验 SHA-256 → 复用 `ArchiveStorageService::storeFromPath` 完成安全检查、对象同步、DB 事务登记与审计 → 任务 `COMPLETED` + `registered_file_id`；失败 `RECOVERY_REQUIRED`。
- `abort()`：已登记文件禁止 Abort；调用底层 Abort + 释放配额；失败保留 `ABORTING`。
- `recover()`：条件认领 busy 状态，最多 5 次恢复尝试，审计 `upload.recovery.executed`。
- `ownedRow()`：校验 upload_key 64-hex、租户 family、业务可见性、Policy `archive.upload`、owner/initiator 身份与过期时间。

### 3.2 API / Web 入口

- API：`/api/v1/uploads/multipart` POST，`/api/v1/uploads/multipart/{key}` GET（含 `/status` 别名）、`/parts` GET、`/part/{n}` POST、`/complete` POST、`/abort` POST，均 `api-auth`；Bearer Token 由 `ApiAuth` 解析。
- Web：`/uploads/multipart*` 同上，`auth` + mutating CSRF；`X-CSRF-Token` 头允许 JS 发送 raw binary body。
- 控制器：`app/Api/Controllers/CosMultipartUploadController.php`、`app/Controllers/CosMultipartUploadController.php`。
- UI：`public/assets/js/cos-multipart-upload.js` + `app/Views/archive/show.php`（隐藏 COS multipart 卡片），使用 1-based 分片、part_size、server uploaded_bytes 进度、低并发 2、浏览器 SHA-256、Abort，不保存任何 COS 凭据。

### 3.3 数据模型

`database/migrations/20261219_002_cos_multipart_uploads.php`：

- 业务字段：`tenant_type/tenant_id`、`owner_user_id/initiated_by`、`business_type/business_id`、`original_name/mime`、`registered_file_id`（UNIQUE）、`reservation_key`、`cleanup_status`、`last_checked_at`、`recovery_attempts/max_recovery_attempts`、`business_meta_json`。
- 状态扩展：`SCANNING`、`REGISTERING`、`RECOVERY_REQUIRED`。
- 索引：租户、业务、registered_file、cleanup 与 `uq_smu_registered_file` 唯一约束。
- 未创建第二套业务上传任务表，未删除或改写 Phase 2.1 的 `20261219_001`。

## 4. 安全 / 完整性

- 未完成上传没有正式 `archive_files` 记录；`registered_file_id` 在 `storeFromPath` 成功才写入。
- 未通过 SHA-256/HEAD 校验不得进入正式登记；`getObjectResult` 返回 `verified` 才允许继续。
- 文件安全检查复用 `ArchiveStorageService::storeFromPath` → `Storage::storeArchiveFile`（finfo MIME 白名单、大小上限、JPEG 原始副本/转码）与 `persist`（DB 事务、`archive_file_processing`、`audit`、quota commit）。
- 复用 `ArchiveStorageService::completedResult` 与 `registered_file_id` 保证重复 Complete 不重复登记。
- 租户隔离由 `ownedRow` 在 status/parts/part/complete/abort 每次调用强制校验；`upload_key` 不是认证凭据。
- 审计事件：`upload.create`、`upload.part.success/reused/failed`、`upload.complete.started/success`、`upload.verify.failed`、`upload.register.success`、`upload.abort.started/success`、`upload.cleanup.failed`、`upload.recovery.executed`（以实际代码日志键为准，见文档 64）。
- 日志不输出 AK/SK、完整签名 URL、私有文件内容或 COS upload_id。

## 5. 测试验收

### 5.1 本地

| 项 | 结果 |
|---|---|
| `TEST_DB=jidian_test_v320_phase212n TEST_PORT=8226 FAKE_S3_PORT=8227 bash bin/test.sh` | **EXIT=0，通过 605 / 失败 0**（原 603 + 新增 2） |
| `vendor/bin/phpstan analyse` | `[OK] No errors` |
| `bash bin/secret-scan.sh` | 通过 |
| `node --check public/assets/js/cos-multipart-upload.js` | 通过 |
| `php -l` 变更 PHP 文件 | 通过 |

新增测试 `tests/integration/v320_cos_multipart_business_test.php`：

1. API 正常链路：create → status → parts → raw POST part → 进度 → 分片清单 → complete → HEAD/SHA-256/正式档案文件 → 幂等重放 → 已完成后 abort 拒绝。
2. 权限/隔离：匿名 401；outsider/cross-tenant 的 status/part/complete/abort 均 ≥400；猜测 upload_key、不存在业务 ID 均拒绝；owner abort 清理。

### 5.2 远程 CI

Run：`https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/50848352094`

| Job | 结果 |
|---|---|
| tests (8.4, mysql:8.4) | success |
| tests (8.5, mysql:8.4) | success |
| tests (8.4, mariadb:11) | success |
| tests (8.5, mariadb:11) | success |
| load-matrix (8.4, mysql:8.4) | success |
| load-matrix (8.5, mariadb:11) | success |
| release_gate | failure（exit 2 = CONDITIONAL_GO，仅发布授权证据缺失） |

CI 对代码 SHA `1415d6e` 执行；文档提交 `d5ee035` 为纯文档，按非循环规则不另追 CI。`release_gate` 的 `code=PASS, capacity=PASS, ci=PASS, restore=PASS, production_ready=false, release_authorized=false`，未修改门禁规则。

## 6. 门禁与缺陷

| 门禁 | 结果 |
|---|---|
| G212-01 基线 | PASS |
| G212-02 服务生命周期 | PASS（本地/Fake S3） |
| G212-03 API | PASS |
| G212-04 Web | PASS |
| G212-05 文件完整性（HEAD/SHA-256/大小） | PASS（Fake S3） |
| G212-06 文件安全 | PASS（复用现有链路） |
| G212-07 登记幂等 | PASS |
| G212-08 恢复/清理 | PARTIAL（代码路径具备；真实 COS 未验证） |
| G212-09 权限隔离 | PASS |
| G212-10 普通上传兼容 | PASS（605 全绿含原有测试） |
| G212-11 CI | PASS（技术矩阵） |
| G212-12 证据一致 | PASS |

- P0：0；P1：0。
- P2：COS-P2-3 预签名上传仍 DEFERRED（会绕过服务端安全检查）；大文件业务上限仍受非视频 20MiB/视频 50MiB 约束（本阶段不放宽）；COS 专属监控告警 PARTIAL（Phase 2.1 已有部分规则/日志）；`recover()` 未暴露自动 Worker 调度入口（可通过 CLI/运维显式调用）。
- 无真实 COS 证据，因此不得进入 Phase 2.2 的真实验收判定。

## 7. 最终状态

```text
multipart_service_status = IMPLEMENTED
multipart_business_status = IMPLEMENTED
web_upload_status = IMPLEMENTED
api_upload_status = IMPLEMENTED
real_cos_test_status = NOT_RUN
real_provider_verified = false
production_approved = false
Phase 2.1.2 = PASS（本地/Fake S3 业务能力）
生产准入 = BLOCKED（真实 COS 未提供）
```

未合并 main、未创建 Tag/Release、未部署生产、未连接真实生产 COS、未删除历史存储对象。
