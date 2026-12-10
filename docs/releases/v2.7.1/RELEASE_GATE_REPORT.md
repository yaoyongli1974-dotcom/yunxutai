# 云叙台 v2.7.1 Release Gate 报告

## 1. 基线 Gate（v2.7.0）

| 项 | 值 |
| --- | --- |
| Tag | `v2.7.0` |
| Commit | `bf99d0820e81f5be8bc911515b096387011ab9a4` |
| Workflow Run ID | `48612829872` |
| Run 触发 | push tag |
| Conclusion | `failure` |
| Gate 状态 | `FAIL` |
| verdict | `NO_GO` |
| production_ready | `false` |
| release_authorized | `false` |
| failure_reasons | `capacity_long_running=FAIL`、`worker_crash_recovery=FAIL` |
| unverified_items | `change_request`、`production_window`、`drill_evidence`、`production_preflight` |
| CI（tests ×4） | PASS |
| Restore | PASS |
| Code | PASS |
| Migration / Config / Gitleaks | PASS |

同一版本 GitHub Release「云叙台 YunXuTai v2.7.0」已存在。仓库内**不存在**创建 Tag/Release 的工作流，Gate 脚本本身也不创建 Tag/Release（报告含 `no_tag_no_release` 语义）。因此该 Release 系人工在 Gate 失败后创建，属**授权链违规状态**，本轮未删除历史发布。

## 2. Capacity Gate 失败根因

### 2.1 证据

- Gate artifact 中 `load_report_path` 指向 `storage/logs/v218/ci-load-evidence/long-running-v218-long/long-running-report.json`，且 `load_report_exists=true`。
- 下载的两份 load-matrix artifact 报告均为合法 JSON（752,849 / 876,672 字节），字段含 `status=PASS`、`all_invariants_ok=true`、`git_commit=bf99d08…`、`run_id=48612829872`、`target_version=v2.7.0`、`tasks_per_round=1000`、`workers_per_round=8`、`rounds=48/56`、`worker_crash_injection`。
- Gate 仍输出 `capacity_long_running.detail=缺少长时间容量报告`、`worker_crash_recovery.detail=故障注入证据不足：报告不存在或 JSON 非法`。

### 2.2 根因

1. 两条 load-matrix job 上传的 artifact 内部相对路径完全相同（`ci-load-evidence/long-running-v218-long/long-running-report.json`）。
2. `release_gate` 使用 `download-artifact` 的 `merge-multiple` 解压到同一根目录，同名文件互相覆盖，只剩一份且归属不确定。
3. Gate 通过 `find … -print -quit` 选取报告，结果非确定性；`readJson()` 把 `file_get_contents` 失败与 `json_decode` 返回 null 都折叠成“缺少报告”，丢失真实错误原因。
4. 报告校验未绑定 `run_id`、分支/标签与 `generated_at` 时效，无法阻止跨 Run、跨 SHA 或历史报告复用。

结论：不是容量测试失败，而是**证据收集与绑定缺陷**导致 Gate 误判。基线容量长跑实际产出 PASS 证据。

## 3. 本轮门禁修复

### 3.1 证据管线（`.github/workflows/ci.yml`）

- load artifact 下载到 `storage/logs/v218/ci-load-raw`，**不使用** `merge-multiple`。
- `Normalize load evidence layout` 为每个 artifact 目录建立独立子目录，复制其 `long-running-report.json` 到 `ci-load-evidence/<artifact>/`；份数 `<2` 直接失败。
- 导出 `LOAD_REPORT_DIR`；`LOAD_REPORT` 仅作为兼容单路径；`release-gate.php` 增加 `--load-report-dir`。

### 3.2 Gate 校验（`bin/release-gate.php`、`app/Release/ReleaseIdentity.php`）

- 目录模式必须至少 2 份矩阵报告，逐份校验，任一失败即 `capacity_long_running=FAIL`，detail 列出前若干原因。
- 解析错误区分 `E_LOAD_REPORT_MISSING` / `E_LOAD_REPORT_UNREADABLE` / `E_LOAD_REPORT_INVALID_JSON`。
- 报告必须绑定：
  - `git_commit` 完整 40 位 hex 且等于目标 SHA；
  - `run_id` 等于当前 Gate Run；
  - `generated_at` 可解析且在有效期内（默认 6 小时，允许 5 分钟时钟偏移）。
- `worker_crash_recovery` 必须建立在 `capacity_long_running=PASS` 且主报告故障注入证据为 PASS 之上。
- `verdict=NO_GO` 时进程退出码非 0；`--require-go` 未授权时退出码 2。

### 3.3 发布授权（新增 `.github/workflows/release-authorization.yml`）

- `release[published]`：审计已发布 Release，下载同 SHA 的 Gate artifact，校验 `verdict=GO`、`production_ready=true`、`release_authorized=true`、SHA/Tag/Run 一致，否则 `::error::` 失败。
- `workflow_dispatch`：正式 Release 唯一受保护创建路径，必须提供 `tag` 与 `gate_run_id`，校验通过后 `gh release create --verify-tag`。
- 未添加任何 `continue-on-error`、软失败或人工旁路；紧急发布旁路未实现（默认关闭）。

## 4. 负向测试证据（本地）

`tests/integration/v271-storage-lifecycle.php` 中“容量报告负向”用例：

| 场景 | 期望 | 结果 |
| --- | --- | --- |
| 合法报告（status PASS、SHA/run_id 匹配、时间有效） | PASS | 通过 |
| status=FAIL | FAIL | 通过 |
| run_id 为空 | FAIL | 通过 |
| run_id 不匹配 | FAIL | 通过 |
| generated_at 过期 | FAIL | 通过 |
| SHA 不匹配 | FAIL | 通过 |
| SHA 非 40 位 | FAIL | 通过 |
| 故障注入证据缺失 | FAIL | 通过 |

既有 `tests/integration/v217-release-evidence.php` 同步补齐 `generated_at`，保持通过。

## 5. 本轮 Gate 判定

| 项 | 值 |
| --- | --- |
| 本轮最终 commit | 本地提交（未推送） |
| 真实 Workflow Run ID | **未产生**（无推送授权） |
| CI 状态 | 未运行 |
| Capacity | 未运行（代码与负向测试完成） |
| Restore | 未运行 |
| Code | 本地 phpstan / php -l 通过；CI 未运行 |
| 安全测试 | 本地覆盖（路径穿越、越权、Secret 泄漏、幂等） |
| OSS 验证 | **未验证**（无 MinIO/凭据） |
| production_ready | `false` |
| release_authorized | `false` |
| 最终 Gate 判定 | **NO_GO** |

## 6. 达成 PASS 所需外部条件

1. 授权推送分支并创建 PR，触发真实 CI（tests 矩阵 + load-matrix 长跑）。
2. 提供 S3 兼容测试环境（MinIO）与只读/上传/删除分权凭据，执行真实 PUT/GET/DELETE/HEAD、超时与权限拒绝测试。
3. 在目标 commit 上运行 Gate，确认 `verdict=GO`、`production_ready=true`、`release_authorized=true` 且全部证据绑定同一 SHA/Run。
4. 修复或明确处置 v2.7.0 违规 Release（删除/标记为 pre-release/保留并记录），并由仓库管理员配置分支保护与 Release 权限。

在上述条件满足前，**不得**将本版本标记为生产就绪或创建正式 Release。
