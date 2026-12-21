# 66 · COS Multipart 业务链路测试报告（Phase 2.1.2 / T08/T09）

- 实现提交：`1415d6e1b3f49c996a6fbc344ed8d9150c4450a1`
- 测试文件：`tests/integration/v320_cos_multipart_business_test.php`（注册于 `tests/run.php`）
- 本地命令：`TEST_DB=jidian_test_v320_phase212n TEST_PORT=8226 FAKE_S3_PORT=8227 bash bin/test.sh`
- 结果：**EXIT=0，通过 605，失败 0**（原 603 + 新增 2）

## 1. 新增测试

### A. `v3.2 Phase 2.1.2 API：创建、分片、进度、完成、SHA-256、登记与幂等重放`

使用真实 API HTTP 调用（Bearer Token + `v3212Raw` curl `--data-binary` 原始分片），覆盖：

- create：64-hex upload_key、状态 UPLOADING；
- GET 任务状态（裸 key 路由）与 parts 空清单；
- 1-based 分片上传（POST `/part/{n}`，原始二进制）；
- 进度 `uploaded_bytes` 等于已成功分片字节数；服务端 parts 清单 1 项；
- complete：COS Multipart Complete + HEAD + SHA-256 回读 + `ArchiveStorageService::storeFromPath` 登记；
- `archive_files.sha256` 等于客户端 expected SHA；
- 重复 complete 幂等返回同一 file_id，不新增文件记录；
- 完成后 abort 被拒绝。

### B. `v3.2 Phase 2.1.2 权限：未登录、跨租户、上传_key 猜测与无权限业务均被拒绝`

覆盖：匿名 create 401；outsider/cross-tenant GET status、PUT/POST part、complete、abort 均 >=400；猜测 upload_key 被拒；不存在的 business_id 被拒；owner 可创建与 abort 清理。

## 2. 测试边界

- 使用 `v321Backend()`（provider=cos、fake S3 endpoint、dummy AK/SK）与独立测试库，属 **Fake S3 集成测试**，不连接真实腾讯云 COS。
- `real_cos_test_status = NOT_RUN`；`cos.real_provider_verified=false`、`production_approved=false` 保持不变。
- 普通上传回归、v280/v271/Phase 2.1 既有测试、权限/迁移状态机测试全部在 605 项内通过。

## 3. 未覆盖（诚实记录）

- 真实 COS 服务端上传/下载/权限/网络故障：NOT_RUN；
- 多 Worker 并发 recover、自动定时清理调度：未接入独立 Worker，标记 P2；
- >20MiB 非视频大文件：按现有上限拒绝（DEFERRED，非缺陷）；
- 生产等价 Web UI 浏览器实测：仅 JS 语法检查与静态集成，未在生产等价环境验证。
