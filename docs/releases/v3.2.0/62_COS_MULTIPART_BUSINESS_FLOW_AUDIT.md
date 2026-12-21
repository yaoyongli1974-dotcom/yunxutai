# 62 · COS Multipart 业务上传闭环基线审计（Phase 2.1.2 / T00）

- 时间：2026-12-22（+08:00）
- 基线 HEAD：`4839d04ae405dbab7f75cbdaa4626cba70a52877`
- 实现代码提交：`1415d6e1b3f49c996a6fbc344ed8d9150c4450a1`
- 分支：`audit/v3.2.0-release-readiness`

## 1. 结论

Phase 2.1 只具备底层 Multipart 能力（`ObjectStorage` Multipart API + `CosMultipartService` + `storage_multipart_uploads` 基础表），无业务上传入口。Phase 2.1.2 在**不重写驱动、不重写迁移状态机、不开放预签名客户端直传**的前提下，新增业务服务层、Web/API 接口、Web 上传 UI 与数据库向后兼容扩展，把 Multipart 接入现有档案上传链路。

## 2. 现有业务入口（复用，未重建）

| 能力 | 现有实现 | 复用方式 |
|---|---|---|
| Web 上传 | `app/Controllers/ChunkUploadController.php` + `/uploads/chunks/*`（`app/routes.php:485-489`）；`app/Views/archive/show.php` 原有 `data-chunk-uploader` | 保留原小文件/分片链不变；新增独立 Multipart Web 入口与 UI |
| API 上传 | `app/routes-api.php:96,97` `/api/v1/archives/{id}/upload-token`、`/files`；`FamilyV2Controller::archiveUploadToken/archiveUploadFile` | 新增 `/api/v1/uploads/multipart/*`，共用 `api-auth`/`Api::route`/Bearer |
| 文件安全与登记 | `app/Services/ArchiveStorageService.php::storeFromPath()/completedResult()/persist()`；`app/Core/Storage.php::storeArchiveFile()` 做 finfo MIME 白名单、大小上限、JPEG 原图保留 | `complete()` 复用 `storeFromPath()` 完成安全校验与 archive_files 登记，避免第二套安全逻辑 |
| 权限 / 租户 | `ResourceOwnershipService::forArchive()`、`ArchiveService::getVisible()`、`Policy::require('archive.upload')`、`FAMILY_CAPABILITIES archive.upload=['owner','admin','archive_editor']` | 业务服务 `ownedRow()` 与 `create()` 逐项校验，不依赖 upload_key 保密 |
| 配额 | `ArchiveStorageService::prepareUpload()` → `EntitlementService::assertCanWrite` + `StorageQuotaService::reserve()` | create 时预留、complete 复用同一 reservation_key 幂等提交 |
| 审计 | `app/Core/Audit.php::log()`（脱敏） | upload.create/part.success/part.reused/part.failed/complete.success/verify.failed/register.success/abort.*/recovery.executed |
| 底层 Multipart | `app/Services/CosMultipartService.php` + `app/Core/ObjectStorage.php`（Phase 2.1，未修改） | 业务服务仅调用其 create/uploadPart/complete/abort |
| 迁移状态机 | `StorageMigrationService`（v2.8，未修改） | 无变更；Multipart 完成后走普通档案登记/同步逻辑 |

## 3. 本阶段新增/修改文件（提交 1415d6e）

- `database/migrations/20261219_002_cos_multipart_business_fields.php`：向后兼容 ADD COLUMN/MODIFY state/ADD INDEX。
- `app/Services/CosMultipartUploadService.php`：业务编排（create/status/parts/uploadPart/complete/abort/recover）。
- `app/Api/Controllers/CosMultipartUploadController.php`、`app/Controllers/CosMultipartUploadController.php`：Web/API 入口。
- `app/routes.php`、`app/routes-api.php`：路由。
- `app/Views/archive/show.php`、`public/assets/js/cos-multipart-upload.js`：增量 UI。
- `tests/integration/v320_cos_multipart_business_test.php`、`tests/run.php`：真实业务调用链测试。

## 4. 现有上传限制（本阶段未放宽）

`config('uploads.max_bytes')=20MiB`（非视频）、`video_max_bytes=50MiB`、`chunk_max_bytes=200MiB`；MIME 白名单 jpeg/png/webp/gif/mp4/mpeg/mp4/m4a/pdf。业务服务在 create 阶段即按 MIME 应用同一上限；虽然 Multipart 底层支持更大文件，但合并后的文件仍需通过 `Storage::storeArchiveFile()` 的同一白名单/大小检查，因此 >20MiB 非视频文件被拒绝（DEFERRED：后续若业务要求放宽，需单独评审 Web/API/Nginx/PHP 限额与安全检查）。
