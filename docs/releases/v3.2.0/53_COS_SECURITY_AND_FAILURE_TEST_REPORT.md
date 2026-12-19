# 53 · COS 安全与故障测试报告（T02/T03/T04/T07 相关）

- 执行时间：2026-12-19（+08:00）
- 分支：`audit/v3.2.0-release-readiness`
- 执行工具：OpenCode（本地自动化测试 + 代码核查）

---

## 1. 结论

- **本地/配置安全测试：PASS**（596 通过 / 0 失败，含新增 4 个 COS 配置与 fail-closed 测试）。
- **真实 COS 安全与故障测试：NOT_RUN / BLOCKED**（无真实 COS 凭据与测试桶；拒绝用 fake S3 冒充）。
- 本轮新增保护：生产环境对象存储配置缺失 **fail-closed**（`E_STORAGE_CONFIG_INCOMPLETE`），不会静默回退本地存储；`COS_*` 配置支持；PUT 可重试状态重试（每次重签名）；连接/读取超时可配置。

## 2. 安全测试结果（本地）

| 检查 | 结果 | 证据 |
|---|---|---|
| COS_* 环境变量读取/映射（不落库、不硬编码） | PASS | `tests/integration/v320_cos_provider_test.php` 用例 1/2 |
| 生产配置缺失 fail-closed（不回退本地） | PASS | 同文件用例 3：`APP_ENV=production` + driver=s3 + 缺 bucket/ak/sk → 抛 `E_STORAGE_CONFIG_INCOMPLETE` |
| Provider 状态保护（不得误标 real/approved） | PASS | 同文件用例 4；`v280_storage_reliability_test.php:457` |
| 密钥扫描（仓库/`.env.example` 无真实密钥） | PASS | `bash bin/secret-scan.sh` exit 0；真实 COS 密钥仅 CI Secrets/环境变量 |
| 凭据加密落库与列表不回显（存储池） | PASS | `tests/integration/v280-storage-pool.php`（现有） |
| Endpoint SSRF 防护（生产 HTTPS、拒绝私网/回环） | PASS | `tests/integration/provider-ssrf-policy.php`、`v280-storage-pool.php`（现有） |
| 私有下载走源站预签名、不走 CDN | PASS | `tests/integration/v280-storage-pool.php`（现有） |
| OSS 未被误当已验证 | PASS | 既有测试断言 OSS 被拒（`E_PROVIDER_SIGNER_UNSUPPORTED`） |
| 真实 COS：私有对象未授权访问 403、错误凭证拒绝、Bucket 策略、TLS、服务端加密 | **NOT_RUN** | 无真实测试桶；脚本已准备错误密钥与过期预签名检查，待执行 |

## 3. 故障处理测试结果

| 场景 | 本地/代码结果 | 真实 COS |
|---|---|---|
| 上传失败（5xx/网络） | fake S3 `__fail_put_all__` 测试通过（既有）；新增 PUT 重试逻辑（retry_limit 默认 0，配置后可重试网络/408/429/5xx，重签名 + rewind） | **NOT_RUN** |
| 上传内容损坏（SHA 不一致） | fake S3 `__corrupt_all__` 探针判定 unhealthy（既有） | **NOT_RUN** |
| 删除失败 | fake S3 `__fail_delete_all__` → `cleanup_pending` 残留台账（既有） | **NOT_RUN** |
| 下载/读回校验失败 | `getObjectResult` 流式计算 SHA-256；`verifyObject`；本地测试通过 | **NOT_RUN** |
| 网络超时/连接超时 | 新增 `COS_CONNECT_TIMEOUT`（1–120s）与 `COS_READ_TIMEOUT`（5–3600s）映射到上传/下载/HEAD/DELETE/LIST；配置测试通过 | **NOT_RUN** |
| 凭证失效/权限不足 | 代码返回 failed + HTTP code；真实 COS 错误码（401/403）未验证 | **NOT_RUN** |
| 对象不存在 | 本地仿真通过；脚本将验证真实 COS HEAD/GET missing | **NOT_RUN** |
| 重试导致重复对象/损坏 | 对象键确定性；PUT 重试同一 key + 同一内容（重签名/rewind）；迁移任务唯一 `task_key`；真实重试未验证 | **NOT_RUN** |

## 4. 数据库与 COS 一致性（T04）

本轮未修改既有事务/补偿/审计/删除编排代码；复用 `ArchiveStorageService`、`ArchiveDeletionService`、`StorageRouter`、`StorageMigrationService`。本地/仿真测试验证：

- 池满/全部后端失败 → 返回 413 且不留下 `archive_files` 记录（`v280_storage_p1_test.php`）；
- `remote_sync_status=pending` 重试跳过缺失后端且不改归属（`v280-storage-pool.php`）；
- 删除只有本地/远端/数据库一致才完成；后端缺失 fail-closed（`v280-storage-pool.php`）；
- 迁移任务失败保留 `retryable_failed` / `manual_review_required`，不提前完成（`v280_storage_reliability_test.php`）。

真实 COS 下的“上传成功但 DB 失败 / DB 成功但 COS 失败 / 删除两边不一致 / 多 Worker 并发 / Worker 中途退出”全部 **NOT_RUN**（无凭据）；既有逻辑设计上通过 `remote_sync_status`、删除任务、迁移状态机保证可恢复与可审计，但需真实环境复核。

## 5. 监控与告警（T07）

现有能力：

- `StorageBackendService::test()` 完整探针（PUT→HEAD→GET+SHA→DELETE）；`bin/storage-backend-health.php`、`bin/storage-reconcile.php`、`bin/file-integrity-check.php` 为 CLI 运维工具；
- `audit_logs` 记录 `storage.backend.*` 操作；`Storage::syncMediaResult` 失败写 `error_log` 并返回 `pending`；
- 全局告警系统（`AlertDispatcher` 14 条规则）**无 COS 专属规则**：上传/下载/删除失败、COS 超时、鉴权失败、Multipart 中断、SHA 不一致、元数据不一致、迁移卡住、容量异常增长均未接入告警通道（与 `45` 报告 G5 缺口一致）。

本轮未新建监控平台/未新增告警规则（属后续版本改进，登记 P2）；真实告警接收端不存在（BLOCKED）。**不得将日志输出当作告警闭环。**

## 6. 缺陷清单（本轮）

| 级别 | 项 | 说明 |
|---|---|---|
| P0 | 无 | — |
| P1 | 无代码缺陷（真实 COS 未验证属资源阻塞） | — |
| P2-1 | Multipart 未实现 | 单次 PUT，上限受 `max_upload_bytes` 约束；当前应用上传上限 20MB，不阻断现有业务 |
| P2-2 | 覆盖保护/条件写未实现 | 确定性对象键覆盖写；无 If-None-Match |
| P2-3 | 预签名上传 URL 未实现 | 仅预签名 GET |
| P2-4 | HEAD/GET/DELETE 无驱动级自动重试 | 依赖迁移/探针任务层重试（PUT 已加重试） |
| P2-5 | COS 专属监控告警规则未建设 | 与 G5 告警缺口合并跟踪 |
| P1 阻塞（非缺陷） | 真实 COS 测试未执行 | 缺测试桶/凭据（`BLOCKED - RESOURCE NOT AVAILABLE`） |

## 7. 结论

本地安全/故障回归通过，无新增 P0/P1 代码缺陷；真实 COS 安全与故障验收 **NOT_RUN**，COS 生产准入评估依据 `55` 保持 **BLOCKED**。
