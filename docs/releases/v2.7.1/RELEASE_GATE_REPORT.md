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

## 5. 本轮 Gate 判定（正式）

| 项 | 值 |
| --- | --- |
| 发布 Commit | `3772c046a7fea07b94b240dd230f7dc36ab0f686` |
| Tag | `v2.7.1` |
| Gate Workflow Run ID | `48734419105` |
| 触发方式 | `workflow_dispatch`（`profile=full`、`release_tag=v2.7.1`） |
| Conclusion | `success` |
| Gate 状态 | `PASS` |
| verdict | `GO` |
| production_ready | `true` |
| release_authorized | `true` |
| failure_reasons | `[]` |
| CI（tests ×4） | PASS（php 8.4/8.5 × mysql 8.4/mariadb 11，各 `passed=439 failed=0 skipped=0`） |
| Capacity | PASS（2 份矩阵报告，run/SHA 绑定一致） |
| Restore | PASS（RPO 1s / 86400s，RTO 2s / 14400s） |
| Code | PASS |
| 生产预检 | PASS（15 项，`git_commit=3772c046...`） |
| 变更单 | `CR-OPS-2026-001`，审批 `2026-12-11T10:08:00+08:00` |
| 演练窗口 | `2026-12-11T15:10:49+08:00`–`15:10:54+08:00`，落在窗口 `14:15–15:20` 内 |
| OSS 验证 | **未验证**（无 MinIO/真实凭据），代码与负向测试通过 |
| 最终 Gate 判定 | **GO** |

### 5.1 首轮 Gate 失败与修复（run `48727772373`）

首轮 `workflow_dispatch` 的 6 个 job 全部成功，仅 `release_gate` 失败，`verdict=NO_GO`：

- `four_matrix_ci=FAIL`：`gitIdentity()` 在 Actions 下返回 `refs/heads/main`，证据写入 `GITHUB_REF_NAME=main`，字符串比较不一致。
- `drill_evidence=FAIL`：`production-evidence.php` 先校验后登记，Gate 二次校验时把本次运行自己的登记条目判为“重复提交”。

修复（commit `39887f0`，PR #7）：分支引用统一归一化为短名后比较；登记簿条目增加 `stage=signed`，仅允许当前证据恰好一条自引用，其他重复仍拒绝。修复后四矩阵全部通过，登记簿负向用例继续失败。

## 6. 正式发布

| 项 | 值 |
| --- | --- |
| 授权工作流 Run | `48739179379`（`release-authorization.yml`，`workflow_dispatch`） |
| 授权结果 | `success` |
| Release | https://github.com/yaoyongli1974-dotcom/yunxutai/releases/tag/v2.7.1 |
| Release 名称 | 云叙台 YunXuTai v2.7.1 |
| 创建时间 | `2026-12-11T07:46:49Z` |
| Draft / Prerelease | 否 / 否 |

Release 仅经 `release-authorization.yml` 在 Gate `GO` 且 Tag/SHA/Run 全部一致后创建；未使用 `gh release create` 旁路。

## 7. 剩余风险与未验证项

1. 真实 OSS/S3 未联调：流式 PUT/GET/DELETE/HEAD、超时、权限拒绝、内存峰值均无真实环境证据。
2. `object_primary` 明确不支持，代码层拒绝；未实现对象存储权威读取与缓存回收。
3. 生产 `ai_provider=demo`，预检仅验证 TCP 连通，未验证真实模型调用。
4. 基线 v2.7.0 的违规 Release 仍保留，未删除、未改写历史。
5. Tag 推送会触发一次 tag 上下文的 CI；该运行按设计不得授权生产（`tag_context` 拒绝生产放行），授权以 main 上的 dispatch Run `48734419105` 为准。
