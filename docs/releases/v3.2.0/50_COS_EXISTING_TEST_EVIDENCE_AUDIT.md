# 50 · 腾讯云 COS 既有实现与测试证据追溯（T00）

- 执行时间：2026-12-19（+08:00）
- 基线 HEAD：`ef1815a073df5b85b5005014a130ad5dbb6d95c8`（Phase 1 结束）
- 分支：`audit/v3.2.0-release-readiness`
- 执行工具：OpenCode（只读 Git/GitHub 历史检索 + 代码审查；**未连接真实 COS**）

---

## 1. 结论摘要

- 仓库中**找到**腾讯云 COS 相关实现与两次针对真实 COS 行为的 hotfix 提交（PR #9、#10），提交说明/PR 描述记录了真实 COS 返回的错误现象（`PathStyleDomainForbidden`、stream PUT 超时、字符串请求体 200）。
- 但仓库中**没有**可复核的原始 COS 测试输出、测试 Bucket 信息、测试时间、通过/失败数、CI Run 或日志；当时的临时测试记录未入库。
- 现有 tests 中涉及 COS 的用例仅覆盖**本地离线寻址/预签名计算**或 **fake S3 仿真**；`v280-storage-pool.php` 曾使用 COS endpoint + 测试假凭证发起外网调用（非经认证成功的真实 COS 验证），后于 `ae92611` 改为本地 S3 仿真以避免外网抖动。
- 当前环境无 `COS_*` 环境变量或 `.env` 凭据，无法执行真实 COS 回归。因此 **G-COS-01 历史证据：部分成立（历史真实交互痕迹存在，原始证据不完整）；当前真实 COS 回归：NOT_RUN/BLOCKED；不得将历史线索写成当前复验通过。**

## 2. 核查结果表

| 核查内容 | 记录 |
|---|---|
| COS 实现 | `app/Core/ObjectStorage.php`（`target()` virtual-hosted 识别 `myqcloud.com`、`putObject/headObject/getObjectResult/deleteObjectResult/listObjects/presignedGetUrl`，AWS SigV4）；`app/Services/Backup/S3SyncClient.php::buildSignedHeaders()`；`app/Services/StorageBackendService.php`（`PROVIDERS` 含 `cos`，`providers()` 能力矩阵）；`app/Core/Storage.php`（local/mirror 与对象存储同步）；`config/config.php`（storage.s3 配置） |
| 历史提交 | `306daaf3e21033ea5c6e98674dbf0bb09937cac9`（2026-12-11 19:04 +08）`fix(storage): 支持 COS/OSS virtual-hosted 寻址`；`00c531234aae94b424adba1f7c9df25eed6d9c73`（2026-12-11 19:31 +08）`fix(storage): 使用 cURL 流式 PUT 兼容腾讯云 COS`；合并提交 `43810d1`（PR #9）、`2595896`（PR #10）；后续 `cc89c76`（存储池）、`ae92611`（存储池测试改用本地 S3 仿真） |
| 历史 PR 证据 | PR #9 描述：“腾讯云 COS 拒绝 path-style（PathStyleDomainForbidden）… 新增 1 个回归用例（8/8 通过），phpstan 无错误”；PR #10 描述：“腾讯云 COS 不接受 PHP stream wrapper 的 chunked PUT（字符串请求体 200，流请求体超时）。改为 ext-curl CURLOPT_UPLOAD…” |
| 测试代码 | `tests/integration/v271-storage-lifecycle.php::test('COS/OSS 使用 virtual-hosted 寻址')`（新增于 `306daaf`，离线断言 URL/寻址，无网络）；`tests/integration/v240_eleven_features_test.php:399`（SigV4 预签名离线生成）；`tests/integration/v280-storage-pool.php`（历史版本曾用 `provider=cos` + COS endpoint + 假 AK/SK，后被 `ae92611` 改为 `minio` + fake S3）；`tests/integration/v280_storage_reliability_test.php:457`（断言 COS `real_provider_verified === false`） |
| 测试环境 | 上述 test 用例均为 **离线/本地 fake S3**；PR #9/#10 开发过程为人工/临时对真实 COS 的操作（按描述推断），**非仓库内可重跑的自动化真实 COS 测试** |
| 测试结果 | PR #9: v271 用例 8/8 通过、phpstan 无错误（PR 描述）；PR #10 无独立测试数量记录。无原始 COS 响应/日志/JSON 结果归档；无法确认上传/下载/删除/权限/重试等通过数量与失败数量 |
| 测试时间 | 提交时间 2026-12-11 19:04 / 19:31（+08）；实际 COS 交互测试时间未记录 |
| 测试功能 | 据 PR 描述与 diff：virtual-hosted 寻址（PUT/DELETE/HEAD/预签名）、cURL 流式 PUT（含 Content-Type/Expect 处理）；未发现对下载、DELETE、预签名实际访问、权限隔离、大文件、Multipart、超时/重试、数据库一致性的真实 COS 测试记录 |
| 证据来源 | Git 历史（commit diff/PR body via `gh pr view 9/10`）；代码审查；无可归档的 CI Run 或测试日志（`gh run list` 未发现 2026-12-11 的 Actions 运行记录） |
| 尚未覆盖 | 真实 COS 当前回归：桶/凭据未提供；上传/下载/删除/覆盖保护/大文件/Multipart/临时 URL 实际访问/租户隔离/错误码/网络超时/重试/SHA-256 回读/数据库元数据一致性/迁移状态机真实 COS 回归，全部 **NOT_RUN（无凭证）**；生产环境监控告警未接入 |

## 3. 对历史证据的判定

| 能力 | 历史证据等级 | 说明 |
|---|---|---|
| virtual-hosted 寻址（COS 必需） | 历史交互痕迹 + 离线回归（PR #9） | PR 描述记录真实错误并修复；v271 用例离线断言通过；无原始输出 |
| cURL 流式 PUT | 历史交互痕迹（PR #10） | 描述中真实 COS 对字符串 200 / 流超时，改 cURL 后用于生产；无原始输出 |
| 其他（下载/删除/大文件/权限/重试/一致性） | 无真实 COS 证据 | 仅 fake S3 仿真或未覆盖 |

**不得将上述历史记录改写为“当前已复验 PASS”，也不得把 fake S3 结果计入真实 COS 结果。** 按任务原则，不重复建设已找到的修复代码与离线用例；真实 COS 回归待负责人提供独立测试桶/最小权限凭据后执行 `tools/cos_real_provider_test.php`。

## 4. 复用清单与待补清单

**复用（不重复建设）**：

- `ObjectStorage` AWS SigV4 实现与 virtual-hosted 寻址；
- `S3SyncClient::buildSignedHeaders` 签名；
- `StorageBackendService` 存储池、加密凭据、SSRF 防护、探针链；
- `StorageMigrationService` 迁移状态机（SHA-256 回读、源删除安全门）；
- `tests/integration/v271-storage-lifecycle.php`、`v280-storage-pool.php`、`v280_storage_reliability_test.php` 的离线/仿真用例。

**待补（本轮/后续）**：

- 本轮已补：`COS_*` 配置映射与生产 fail-closed、连接/读取超时与 PUT 重试、Provider 状态保护测试（见 `51`）。
- 仍待真实资源：真实 COS 上传/下载/删除/预签名访问/错误凭证/大文件/网络异常与重试、Multipart、覆盖保护、真实 COS + DB 一致性、真实 COS 迁移回归。
- 代码边界：Multipart、If-None-Match 覆盖保护、预签名上传 URL、其他 Provider 级 retry、COS 专属告警规则尚未实现（见 `55` 风险）。
