# 52 · 腾讯云 COS 真实 Provider 测试报告（T03）

- 执行时间：2026-12-19（+08:00）
- 基线 HEAD：本轮工作分支（Phase 1 基线 `ef1815a`，代码变更见 `51`）
- 分支：`audit/v3.2.0-release-readiness`
- 执行工具：OpenCode

---

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_REAL_COS_CREDENTIALS
COS_REAL_TESTS=NOT_RUN
```

当前环境与仓库中**没有** `COS_BUCKET` / `COS_REGION` / `COS_ENDPOINT` / `COS_ACCESS_KEY` / `COS_SECRET_KEY` 配置（`env | grep -iE 'COS_|TENCENT'` 无输出；`.env` 无 COS 配置）。按任务要求，不得使用 Fake S3/Mock 冒充真实 COS，**未执行任何真实 COS 读写/删除测试**。

## 2. 历史证据（非本轮复验）

见 `50_COS_EXISTING_TEST_EVIDENCE_AUDIT.md`：

- PR #9（`306daaf`）描述记录腾讯云 COS 拒绝 path-style（`PathStyleDomainForbidden`），修复 virtual-hosted 寻址；离线回归 `tests/integration/v271-storage-lifecycle.php` 8/8 通过（PR 描述）。
- PR #10（`00c5312`）描述记录腾讯云 COS 对 PHP stream chunked PUT 超时、字符串 PUT 200，改用 cURL 流式 PUT。
- 无原始 COS 测试输出/日志/计数/测试 Bucket 信息入库存档；不得视为当前复验 PASS。

## 3. 本轮已准备的测试能力

新增 `docs/releases/v3.2.0/tools/cos_real_provider_test.php`（已 `php -l`）：

- 未配置凭据 → 输出 JSON `status=NOT_RUN`、退出码 0，不伪装 PASS；本轮实测输出：

```json
{
  "tool": "docs/releases/v3.2.0/tools/cos_real_provider_test.php",
  "provider": "cos",
  "status": "NOT_RUN",
  "steps": [{"step":"precheck","status":"NOT_RUN","detail":"未配置 COS_BUCKET/COS_REGION/COS_ENDPOINT/COS_ACCESS_KEY/COS_SECRET_KEY；不得记为 PASS"}],
  "ok": false
}
```

（完整输出时间 2026-12-19T21:56:11+08:00；重定向保存见最终报告/终端日志）

- 配置凭据后需 `COS_CONFIRM=YES` 才执行；只操作独立测试前缀（默认 `__cos_drill__/`）；拒绝非 `myqcloud.com` endpoint / 非 HTTPS，防止把 fake S3 当真实 COS。
- 覆盖步骤：小文件 PUT → HEAD → GET + SHA-256；重复上传同内容幂等；较大文件（默认 1 MiB，可调）PUT + verifyObject；对象不存在 HEAD/GET = missing；预签名 GET 生成、真实访问 200 与过期 403；错误密钥访问应 401/403；DELETE + HEAD 确认 missing；仅清理本脚本创建的探针对象。
- 明确记录未覆盖：`overwrite_protection`（当前确定性对象键覆盖写，无 If-None-Match）、`multipart_upload`（单次 PUT，未实现分片）、`network_timeout_retry`（真实网络故障未注入；代码已有超时/重试配置）。

## 4. 测试矩阵对照（T03 要求）

| 能力 | 当前真实 COS 结果 | 现有证据 |
|---|---|---|
| 真实 COS 上传 | **NOT_RUN** | 无凭据；历史 PR #10 修复记录（非本轮） |
| 真实 COS 下载 | **NOT_RUN** | 仅 fake S3 本地测试 |
| 真实 COS 删除 | **NOT_RUN** | 仅 fake S3 本地测试 |
| 重复上传/覆盖保护 | **NOT_RUN** | 代码无条件写保护（P2 缺口） |
| Multipart | **NOT_RUN** | 未实现 |
| 临时签名 URL（实际访问/过期） | **NOT_RUN** | 仅离线生成测试（v271/v240/v280） |
| 权限隔离（不同用户/租户） | **NOT_RUN** | 应用层 Policy 测试通过；真实 COS 权限未测 |
| SHA-256 前后一致 | **NOT_RUN** | 本地/仿真通过（v280_storage_reliability） |
| 故障处理（网络/超时/错误码） | **NOT_RUN** | 本地 fake S3 故障注入覆盖；真实网络未测 |
| 重试（不产生重复/损坏） | **NOT_RUN** | 本轮新增 PUT 重试代码 + 配置测试；真实重试未测 |
| 元数据与对象一致性 | **NOT_RUN** | 本地仿真一致性测试通过（见 `54`）；真实 COS 未测 |

## 5. 解除条件

负责人提供**独立测试 Bucket / 最小权限 AK/SK / Endpoint / Region / 测试前缀**（仅经受控环境变量或 CI Secrets 注入），并授权在测试桶执行探针；然后运行：

```bash
COS_BUCKET=... COS_REGION=... COS_ENDPOINT=... COS_ACCESS_KEY=*** COS_SECRET_KEY=*** COS_CONFIRM=YES \
php docs/releases/v3.2.0/tools/cos_real_provider_test.php | tee docs/releases/v3.2.0/evidence/cos-real-provider-<timestamp>.json
```

仅当该脚本与迁移/一致性真实回归全部通过后，才允许评估更新 `real_provider_verified` / `production_approved`。

## 6. CI 中的真实 COS 步骤

Run `50500217021` @ `503e5e2`：CI 步骤 `Real COS provider test (NOT_RUN unless COS secrets are configured)` 执行成功，因未配置 `COS_*` Secrets，脚本输出 `status=NOT_RUN`（exit 0）；未记为 PASS。配置 `COS_BUCKET/COS_REGION/COS_ENDPOINT/COS_ACCESS_KEY/COS_SECRET_KEY/COS_CONFIRM` Secrets 后才会真实执行探针。
