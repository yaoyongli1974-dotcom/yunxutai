# 58 · COS 条件写入、统一重试与预签名上传评估（T02/T03/T04）

- 执行时间：2026-12-20（+08:00）
- 代码文件：`app/Core/ObjectStorage.php`、`app/Services/CosMultipartService.php`、`config/config.php`
- 测试：`tests/integration/v320_cos_phase21_test.php`、`tests/Support/fake-s3-router.php`

## 1. 条件写入（T02）

### 1.1 协议依据

- 采用 S3 兼容条件写入头 `If-None-Match: *`（PutObject 与 CompleteMultipartUpload 均支持），412 `PreconditionFailed` 表示目标已存在。
- 语义策略：默认 `replace-allowed` 保持既有行为（确定性对象键覆盖写）；需要防覆盖时显式传入 `['if_none_match' => true]` 或 Multipart `create(..., ['if_none_match' => true])`；`versioned-replace` 未实现（无对象版本表，暂不需要）。
- 原子性：条件判断由服务端完成（非“先 HEAD 再 PUT”）；Fake S3 在写文件前检查条件头，命中返回 412。
- **真实腾讯云 COS 对 PutObject/CompleteMultipartUpload 的 `If-None-Match` 支持尚未实测**（无测试桶），需在 Phase 2.2 真实验证；若 COS 行为不同，应以唯一对象键或数据库约束等替代设计并调整，不得用非原子先查后写。

### 1.2 实现

- `ObjectStorage::putObject($diskPath, $localFile, $mime, $backend, $options = [])`：`if_none_match` 为真时发送 `If-None-Match: *`；412/`PreconditionFailed` 抛 `RuntimeException('E_OBJECT_ALREADY_EXISTS：对象已存在，条件写入被拒绝')`，不重试。
- `ObjectStorage::completeMultipartUpload(..., $options = [])`：支持 `if_none_match`，412 抛同一错误。
- `CosMultipartService::create(..., ['if_none_match' => true])` 持久化 `conditional_create=1`，Complete 时传入服务端条件头；条件失败置 `FAILED`，不覆盖已有对象。

### 1.3 测试

- `PUT create-only`：不存在时成功；已存在时拒绝且内容不变；默认 replace 允许覆盖（`✓`）。
- 两个 Multipart 条件上传竞争同一对象：第一个 COMPLETED，第二个 412 → `E_OBJECT_ALREADY_EXISTS`，对象仍为第一份内容（`✓`）。
- 重复上传相同分片复用、Complete 重复提交幂等（`✓`，见 57）。

## 2. HEAD / GET / DELETE 统一重试（T03）

### 2.1 分类

- **可重试**：网络不可达/超时（HTTP 0）、408、429、5xx（含 COS 限流/临时过载）；Fake S3 故障注入验证。
- **不可直接重试**：401/403（鉴权/权限）、400/404（对象不存在/参数）、412（条件冲突）、业务校验失败（如 SHA 不一致）。
- 每次重试重新签名（避免时钟/日期窗口失效），流式 GET 重试前重置哈希状态并删除半成品本地文件。

### 2.2 策略

- 次数上限：`retry_limit`（`COS_RETRY_LIMIT`，0–10，默认 0 保持原行为；Phase 2 配置示例为 2）。
- 退避：指数退避 50ms×2^attempt（attempt 0..5），加 0–25ms 随机抖动；上限 2s。
- 总预算：`retry_budget_ms`（`COS_RETRY_BUDGET_MS`，100–60000ms，默认 5000）；预算耗尽停止重试。
- 返回 `retries` 次数（PUT 抛异常/成功记录到结构化日志）；每次操作写 `StorageOperationLog`（含 retry_count、http_status、provider_error_code、duration_ms）。
- 幂等语义：
  - HEAD/GET 可安全重试（相同资源读取）。
  - DELETE：首次请求服务端已删但响应丢失 → 重试得到 404（`not_found`），由业务层结合数据库元数据与迁移归属判断幂等完成；**不把 404 当作所有删除流程的成功条件**（既有 `StorageMigrationService`/`ArchiveDeletionService` 的归属与安全门逻辑保持不变）。
  - PUT：同 key 同内容重试不产生损坏/重复对象（每次重签名 + rewind 文件）。

### 2.3 测试

- `__fake_transient_head_1__`：HEAD 首次 500 → 成功，`retries=1`；
- `__fake_transient_get_1__`：GET 首次 500 → 成功 verified，`retries=1`；
- `__fake_delete_lost_once__`：DELETE 首次删除后返回 500 → 重试 404（`not_found`），`retries=1`，对象确已删除；
- `__fake_403__`：403 不重试，`retries=0`；
- `__fake_transient_head_99__`：持续 500 达到最大次数 2 后失败，`retries=2`；
- PUT `__fake_transient_put_1__` 重试成功；`__fake_transient_put_99__` 达上限失败（`✓`）。

## 3. 预签名上传 URL 评估（T04）— DEFERRED

**评估结论：本轮不实施预签名上传 URL（DEFERRED）。**

业务/技术理由：
1. 当前 Web、API、小程序、服务端转存均走服务端上传：`Storage::storeUpload/storeArchiveUpload` 在服务端完成 MIME 白名单、图片真实解码/签名校验、EXIF 处理、大小限制、SHA-256 与随机对象键，直接客户端直传会绕过这些安全检查。
2. 上传后必须经过服务端 HEAD 校验、文件记录登记、配额预留与完整性验证；现有 `archive_files/media` 表没有“待登记上传对象”状态机，直接开放需新增上传会话表、孤儿对象清理、配额预留与撤销策略，超出 Phase 2.1 必要范围。
3. 未发现当前业务有明确收益（应用上传上限 20MB，服务端上传链路可满足）；按任务书“如果现有业务均采用服务端上传且无明确收益，不得增加不必要复杂度”暂缓。

后续启用条件（需另行任务）：新增上传会话/孤儿清理状态机；服务端生成对象 Key 与限定前缀；严格 TTL 的最小权限 PUT 预签名；服务端 HEAD+SHA-256 核验后才登记业务记录；未登记对象不可被业务访问；完成上述安全测试后再开放。本轮仅保留 `presignedGetUrl`（既有下载签名，不授予写/删/列举权限）。
