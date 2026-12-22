# 70 · Phase 2.2 真实 COS 基础对象操作验收（G2）

- 执行时间：2026-12-22T14:49+08:00
- 环境类型：LOCAL（无真实 COS 资源）
- 代码 SHA：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`
- 测试运行 ID：无（真实 COS 测试 `NOT_RUN`）
- 执行工具：OpenCode

## 1. 结论

```text
G2 = NOT_RUN（BLOCKED，缺真实 COS 测试资源）
cos_basic_operations = NOT_RUN
```

未对真实腾讯云 COS 执行 Put/HEAD/GET/DELETE/条件写入/重试验证。不得用 Fake S3 结果计入真实 COS 通过数。

## 2. 操作矩阵与预期/实际

| 操作 | 预期（真实 COS） | 实际 | 标记 |
|---|---|---|---|
| PutObject（普通/二进制/中文名/特殊字符/边界大小/同 Key 覆盖/条件写入） | 成功且寻址正确、无 PathStyleDomainForbidden、无 chunked PUT 兼容问题、Content-Length 正确 | 未执行（无 `COS_*` 凭据/bucket） | **NOT_RUN** |
| HEAD Object（存在/不存在/无权限/大小/Content-Type/ETag/自定义元数据） | 正确返回；ETag 不当作 SHA-256 | 未执行 | **NOT_RUN** |
| GET Object（内容/流式/中文名/空文件/不存在/中断/超时重试） | 下载后 SHA-256 与上传前一致 | 未执行 | **NOT_RUN** |
| DELETE Object（正常/重复/不存在/无权限/删除后 HEAD） | 仅删除本次 run-id 对象；重复删除/不存在语义明确 | 未执行 | **NOT_RUN** |
| 条件写入 `If-None-Match: *`（Put 与 Multipart Complete） | 已存在返回 412→`E_OBJECT_ALREADY_EXISTS`；并发仅一个成功 | 未执行（仅本地 Fake S3 测试覆盖：`v320_cos_phase21_test.php`、`v280_storage_reliability_test.php`） | **NOT_RUN（FAKE 不计入）** |
| 重试/超时（幂等 PUT/HEAD/GET/DELETE、408/429/5xx/网络错误、401/403/404/412 不重试） | 指数退避、抖动、上限、retry_budget_ms、重签名、最终对象状态正确 | 未执行真实环境；本地 Fault S3 仿真已覆盖（`v320_cos_phase21_test.php`） | **NOT_RUN（FAKE 不计入）** |

## 3. 静态核查依据

- `app/Core/ObjectStorage.php`：SigV4 签名、virtual-hosted（`myqcloud.com` 自动识别）、cURL 流式 PUT（`CURLOPT_UPLOAD`、禁用 Expect/由传输层生成 Content-Length）、条件写入（Put/Complete `If-None-Match`，412→`E_OBJECT_ALREADY_EXISTS`）、统一重试分类（408/429/5xx/网络可重试；401/403/404/412 不重试）、操作级超时与 `retry_budget_ms`。
- `app/Services/StorageOperationLog.php`：结构化脱敏日志。
- 既有历史证据（非本轮）：PR #9/#10 修复 virtual-hosted 与 cURL PUT（无原始输出；见 `50` 报告）。
- 本轮准备工具：`docs/releases/v3.2.0/tools/cos_real_provider_test.php`（无凭据输出 `NOT_RUN`；配置后覆盖 Put/HEAD/GET/SHA/大文件/对象缺失/预签名/错误密钥/删除）。

## 4. 原始证据位置

- `tools/cos_real_provider_test.php` 本轮输出 `NOT_RUN`（见 `68`）。
- 本地回归：605 通过 / 0 失败（FAKE；`/tmp/opencode/phase22-tests.log`）。

## 5. 缺陷与验收结论

- 无新增 P0/P1（未执行真实操作）。
- **G2 NOT_RUN/BLOCKED**；需先满足 G1 的资源/凭据条件后执行真实 COS 基础对象测试。
