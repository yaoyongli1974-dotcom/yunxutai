# 56 · Phase 2.1 基线核验与代码缺口盘点（T00）

- 执行时间：2026-12-20（+08:00）
- 执行分支：`audit/v3.2.0-release-readiness`
- 文档基线：`e8943e5b97461612844641efba9abcabf399d72b`
- 已验证代码基线（Phase 2 CI）：`503e5e2c5c9bf675cc41c103e2aeb8bce48c9bd3`
- 执行工具：OpenCode（只读核对 + 本地 Fake S3 测试）

## 1. 基线核验

```
$ git status --short          → 空（工作区 clean）
$ git branch --show-current   → audit/v3.2.0-release-readiness
$ git rev-parse HEAD          → e8943e5b97461612844641efba9abcabf399d72b
$ git rev-parse origin/main   → 64df267ef13a9b5cf26ca84f98d7c2f8ef22f019
$ git ls-remote origin audit/v3.2.0-release-readiness → e8943e5b97461612844641efba9abcabf399d72b
$ git log --oneline -3
e8943e5 docs(release): 归档 Phase 2 COS 最终 SHA 503e5e2 的 CI 证据（run 50500217021）
503e5e2 fix(storage): COS_ENABLED 显式优先级并修正 CI 环境下的配置测试
a413623 feat(storage): Phase 2 腾讯云 COS 生产化配置收敛、fail-closed 与真实 COS 探针/报告
```

确认：当前 HEAD 包含 Phase 2 已验收代码（`503e5e2` 为代码验证 SHA，`e8943e5` 为其纯文档后继）；无未提交修改；无 Phase 2 之后额外代码提交。

## 2. 真实代码结构与调用关系

| 层 | 文件 / 类 | 关键函数 |
|---|---|---|
| 配置 | `config/config.php`（`storage.driver`/`storage.s3`/`storage.multipart`/`storage.operation_log_path`） | `COS_*` 优先，旧 `S3_*` 兜底；`COS_ENABLED` 显式优先级；`retry_limit`/`retry_budget_ms`/超时 |
| 协议驱动 | `app/Core/ObjectStorage.php` | `putObject`（含 If-None-Match 选项与 PUT 重试）、`headObject`、`getObjectResult`、`deleteObjectResult`、`verifyObject`、`listObjects`、`presignedGetUrl`、`initiateMultipartUpload`、`uploadMultipartPart`、`listMultipartParts`、`completeMultipartUpload`、`abortMultipartUpload`；私有 `multipartHttp`/`backoffMicroseconds`/`retryBudgetAvailable`/`logOperation` |
| 签名 | `app/Services/Backup/S3SyncClient.php::buildSignedHeaders()` | AWS SigV4（支持 canonicalQuery，供 Multipart 查询参数签名） |
| 上传入口 | `app/Core/Storage.php`、`app/Services/ArchiveStorageService.php` | 服务端上传/转存 → `syncMediaResult` → `ObjectStorage::putObject`（当前业务仍走服务端上传） |
| 存储池/凭据 | `app/Services/StorageBackendService.php` | `providers()`/`verifiedProviders()`/`isProductionApproved()`/`save()`/`test()`（未修改） |
| 迁移状态机 | `app/Services/StorageMigrationService.php` | 未修改，继续复用 |
| 监控 | `app/Services/StorageOperationLog.php`（新增）、`app/Services/Alert/AlertDispatcher.php`、`app/Services/Monitoring/MetricsCollector.php` | 结构化 JSONL 事件 → 聚合指标 → 告警规则；`bin/cos-diagnose.php` 只读诊断 |
| Multipart 服务 | `app/Services/CosMultipartService.php`（新增）、`bin/storage-multipart-cleanup.php`（新增） | 生命周期持久化、分片清单、完成校验、取消、过期清理 |
| 数据库 | `database/migrations/20261219_001_cos_multipart_uploads.php`（新增） | `storage_multipart_uploads` 表 |
| 测试 | `tests/integration/v320_cos_provider_test.php`、`tests/integration/v320_cos_phase21_test.php`（新增）、`tests/Support/fake-s3-router.php`（扩展） | Fake S3 支持 Multipart、If-None-Match、瞬态故障、403 |

## 3. 已实现能力（Phase 2 基线）

- COS 配置映射、生产 fail-closed、SSRF 防护、凭据加密、存储池、迁移状态机、SHA-256 回读与源删除安全门；
- PUT 重试（网络/408/429/5xx）、连接/读取超时、预签名 GET、virtual-hosted 寻址、cURL PUT 兼容（历史 PR #9/#10）；
- Phase 2 报告 50–55 与真实 COS 探针脚本（无凭据输出 NOT_RUN）。

## 4. 已通过测试（Phase 2 + Phase 2.1 本轮）

- Phase 2 基线：本地 596 通过 / 0 失败；CI run `50500217021` @ `503e5e2` 4 tests + 2 load-matrix success，release_gate `CONDITIONAL_GO`（缺授权证据）。
- Phase 2.1 本轮：本地全量 `TEST_DB=jidian_test_v320_phase21 TEST_PORT=8170 FAKE_S3_PORT=8171 bash bin/test.sh` → **通过 603，失败 0**（新增 7 个用例）；PHPStan `[OK] No errors`；`bash bin/secret-scan.sh` 通过。

## 5. 尚未实现能力（Phase 2.1 前）

| 编号 | 缺口 | 证据 |
|---|---|---|
| COS-P2-1 | Multipart 未实现 | `ObjectStorage` 无 Multipart 函数；`grep -i multipart app/` 无结果 |
| COS-P2-2 | 条件写入 If-None-Match 未实现 | `putObject` 无 options/条件头 |
| COS-P2-3 | 预签名上传 URL 未实现 | 仅 `presignedGetUrl` |
| COS-P2-4 | HEAD/GET/DELETE 无驱动级重试 | 仅 PUT 有重试循环 |
| COS-P2-5 | COS 专属监控告警未建设 | `AlertDispatcher` 无 storage 规则；`StorageOperationLog` 不存在 |

## 6. 本阶段修改计划

1. T01：在 `ObjectStorage` 增加 Multipart 低层方法；新增 `storage_multipart_uploads` 迁移表与 `CosMultipartService` 生命周期服务；新增过期清理 CLI；扩展 Fake S3 支持 Multipart；新增测试。
2. T02：`putObject` 增加 `if_none_match` 选项（`If-None-Match: *`），412 → `E_OBJECT_ALREADY_EXISTS`；Multipart Complete 同样支持；Fake S3 原子拒绝已存在对象；测试覆盖竞争/幂等/错误分类。
3. T03：HEAD/GET/DELETE（含 PUT 已有）统一重试：错误分类（408/429/5xx/网络可重试；401/403/404/412 不重试）、指数退避+抖动、最大次数、总预算；返回 `retries` 计数供测试验证。
4. T04：预签名上传 URL 业务必要性评估；本轮评估后 **DEFERRED**（理由见 58），不新增不必要的客户端直传面。
5. T05：新增 `StorageOperationLog` 结构化日志（脱敏、哈希对象键）与聚合指标；扩展 `AlertDispatcher` 规则（鉴权失败、校验不一致 P0、失败率/次数、超时/重试耗尽、Multipart 滞留、迁移卡住、孤儿对象）；`bin/cos-diagnose.php` 只读诊断；测试告警规则与恢复。
6. T06：保持迁移状态机不变，全量回归验证。

## 7. 可能影响的业务模块与兼容性/数据风险

- 影响：`ObjectStorage`（所有对象存储调用方，含存储池/迁移/探针）、`AlertDispatcher`（新增规则）、`MetricsCollector`（仅现场采集合并）、新增表与 CLI。
- 兼容性：现有 `putObject` 调用签名追加可选 `$options = []`，旧调用不变；HEAD/GET/DELETE 返回数组新增 `retries` 键（旧调用方忽略额外键）；重试默认 `retry_limit=0` 保持原行为，生产配置显式开启。
- 数据风险：新增表仅追加，不改历史表；Multipart 未完成对象不进入 `archive_files` 等业务表；清理只处理已过期未完成任务，不触碰 `COMPLETED` 或业务对象。
- 真实 COS 风险：Multipart API 与 If-None-Match 语义在真实腾讯云 COS 上的行为尚未实测（无凭据），保持 NOT_RUN；Provider 状态不得改为已验证。
