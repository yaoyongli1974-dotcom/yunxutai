# 71 · Phase 2.2 真实 COS Multipart 全链路测试报告（G3）

- 执行时间：2026-12-22T14:49+08:00
- 环境类型：LOCAL（无真实 COS 资源；仅有本地 Fake S3 回归）
- 代码 SHA：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`（业务代码与 `1415d6e` 相同）
- 测试运行 ID：本地 `jidian_test_v320_phase22`（FAKE）；真实 COS 无运行 ID（`NOT_RUN`）
- 执行工具：OpenCode

## 1. 结论

```text
G3 = NOT_RUN（BLOCKED，缺真实 COS 测试资源）
cos_multipart_real_test = NOT_RUN
```

Phase 2.1.2 的 Fake S3 业务闭环（605 全套通过）不能替代真实腾讯云 COS 的 Multipart 验收。

## 2. 真实 COS 必测场景与状态

| 场景 | 预期（真实 COS） | 实际 |
|---|---|---|
| Init（真实 Bucket/Region/服务端 Object Key/Upload ID/任务归属/过期/不返回密钥） | 创建成功且任务字段正确 | **NOT_RUN** |
| Part 上传（边界文件、32MiB、64MiB、256MiB 资源允许时；1-based 编号；分片大小规则；重传；并发；失败重试） | COS 返回真实 ETag，数据库分片清单一致 | **NOT_RUN** |
| ListParts（分页/Marker/数量/大小/ETag；与数据库核对） | 服务端清单与记录一致 | **NOT_RUN** |
| Complete（正常/缺失分片/重复/并发/响应丢失/HEAD/GET/SHA-256/大小/条件写入/任务状态） | 完成后文件安全检查通过、档案登记成功、可正式访问 | **NOT_RUN** |
| Abort（正常/重复/不存在 Upload ID/Complete 竞争/响应丢失/失败重试/已登记文件拒绝） | 资源清理可确认，不删除正式档案 | **NOT_RUN** |
| 响应丢失（分片已成功但响应丢失/Complete 成功但进程退出/Abort 成功但 DB 未更新/超时结果未知） | 先查询 COS 真实状态再重试或补偿 | **NOT_RUN** |

## 3. 本地 Fake S3 回归（不计入真实 COS）

| 命令/用例 | 结果 |
|---|---|
| `TEST_DB=jidian_test_v320_phase22 TEST_PORT=8230 FAKE_S3_PORT=8231 bash bin/test.sh` | exit 0，605 通过 / 0 失败（FAKE_S3） |
| `tests/integration/v320_cos_multipart_business_test.php`（2 用例：API happy path + 权限/跨租户） | PASS（FAKE_S3） |
| `tests/integration/v320_cos_phase21_test.php`（Multipart 底层/条件写/重试/监控） | PASS（FAKE_S3） |
| PHPStan level 5 | `[OK] No errors` |

本地覆盖：服务端生成 64-hex upload_key、Init/Part/Progress/Parts/Complete/Abort、权限隔离、幂等重放、SHA-256 一致性、归档登记；**标记为 FAKE，不纳入 REAL_COS 计数**。

## 4. 既有代码路径核查

- `app/Services/CosMultipartService.php`：底层 Multipart 状态机与 COS Upload ID 关联；不使用 Upload ID 作为业务 ID。
- `app/Services/CosMultipartUploadService.php`：业务任务（tenant/owner/business/registered_file_id）、配额、权限、`RECOVERY_REQUIRED`、`recover()`（条件认领、最大 5 次）。
- Web/API 入口：`/uploads/multipart*`（Auth+CSRF）与 `/api/v1/uploads/multipart*`（api-auth），均服务端接收分片并转发（未开放客户端直传）。
- 已知业务限制：非视频 ≤20MiB、视频 ≤50MiB（未放宽），`Storage::storeArchiveFile` MIME 白名单不变。

## 5. 原始证据位置

- `/tmp/opencode/phase22-tests.log`（本轮 605/0，FAKE）
- `docs/releases/v3.2.0/66_COS_MULTIPART_BUSINESS_TEST_REPORT.md`、`60_COS_PHASE21_TEST_REPORT.md`（历史本地报告）
- `docs/releases/v3.2.0/67_COS_MULTIPART_PHASE212_FINAL_ACCEPTANCE.md`

## 6. 缺陷与验收结论

- 本轮无真实 COS 操作，未发现新 P0/P1；历史 P2 记录保持不变（预签名上传 DEFERRED、大文件上限未放宽、监控 PARTIAL、自动恢复 Worker 未接入）。
- **G3 NOT_RUN / BLOCKED**；需 G1 提供测试 Bucket/凭据后执行真实 Init/Part/List/Complete/Abort 与响应丢失场景。
