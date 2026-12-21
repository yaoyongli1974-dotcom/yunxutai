# 63 · COS Multipart Web/API 接入（Phase 2.1.2 / T02/T03）

- 实现提交：`1415d6e1b3f49c996a6fbc344ed8d9150c4450a1`
- 分支：`audit/v3.2.0-release-readiness`

## 1. 路由

Web（`app/routes.php:492-498`，全部 `auth`）：

```
POST   /uploads/multipart
GET    /uploads/multipart/{uploadKey}          （/status 为别名）
GET    /uploads/multipart/{uploadKey}/parts
POST   /uploads/multipart/{uploadKey}/part/{partNumber}
POST   /uploads/multipart/{uploadKey}/complete
POST   /uploads/multipart/{uploadKey}/abort
```

API（`app/routes-api.php:99-105`，全部 `api-auth`）：同上，前缀 `/api/v1/uploads/multipart/...`。

## 2. 控制器

- `app/Api/Controllers/CosMultipartUploadController.php`：Bearer 身份来自 `ApiAuth::resolve()`（`Auth::user()`）；JSON 入参用 `App\Api\Input::string/int($request, ...)`，避免 `$request->input()` 仅读 $_POST 的问题；分片接口读取 `php://input` 原始二进制；异常转 `new ApiException('request_failed', message, status)`，由 `Api::guard` 输出 JSON。
- `app/Controllers/CosMultipartUploadController.php`：Web Session 身份；create/part/complete/abort 执行 `Csrf::verify($request)`；分片读取 `php://input` 原始二进制，CSRF 可经 `X-CSRF-Token` 头传入；错误为 `Response::json(['ok'=>false,'error'=>...], status)`。

## 3. 业务服务接口

`app/Services/CosMultipartUploadService.php`：

| 方法 | 说明 |
|---|---|
| `create(?array $user,int $archiveId,array $input)` | 身份/文件名 basename/MIME 白名单/大小/expected_sha 校验；`ResourceOwnershipService::forArchive` + `ArchiveService::getVisible`；`ArchiveStorageService::prepareUpload` 配额预留；选中 active provider=cos 后端；生成 64-hex upload_key 与服务端 diskPath；调用底层 `CosMultipartService::create(... if_none_match=true)`；写业务字段；audit；失败补偿 abort+释放预留 |
| `status/parts` | 基于 ownedRow 的安全进度/分片清单（无 AK/SK、Upload ID、签名 URL） |
| `uploadPart` | 校验归属/状态/1..maxParts/分片大小；临时文件→底层 `uploadPart`；audit |
| `complete` | COMPLETED+registered_file_id 时幂等重放 `ArchiveStorageService::completedResult`；否则底层 complete(expected SHA)→SCANNING→REGISTERING→`ObjectStorage::getObjectResult` 回读至临时文件（必须 verified）→`ArchiveStorageService::storeFromPath` 幂等登记→COMPLETED+registered_file_id；异常进入 RECOVERY_REQUIRED |
| `abort/recover` | 已完成且有正式文件禁止 abort；Abort 失败保留 ABORTING 由 recover 重试；recover 条件抢占、max 5 次、审计 |

## 4. Web 上传界面

- `app/Views/archive/show.php`：在档案页现有上传区域新增隐藏卡片 `data-cos-multipart-uploader`（target-id/csrf），含文件选择、开始、取消、状态文本、进度条；保留原 `data-chunk-uploader` 小文件组件。
- `public/assets/js/cos-multipart-upload.js`：从 create 响应读取 part_size，1-based 分片号，低并发默认 2，原始二进制 POST + `X-CSRF-Token`，进度取服务端 `uploaded_bytes`/已完成分片数，浏览器 `crypto.subtle` 计算 expected SHA-256，支持 Abort；不保存 COS 凭据，`node --check` 通过。

## 5. 普通上传兼容

原 `/uploads/chunks/*`、`/api/v1/archives/{id}/files`、Web/API 文件访问与权限逻辑未改；原有 603 项测试全部继续通过，新增 2 项业务测试通过（总 605/0）。
