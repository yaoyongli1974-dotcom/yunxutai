# 21 · release_gate 阻断项矩阵

- 核验时间：2026-12-19（+08:00）
- 核验对象：`bin/release-gate.php`、`app/Release/ProductionDrillEvidence.php`、`app/Release/ProductionPreflight.php`、`app/Release/EvidenceReport.php`、`app/Release/ReleaseIdentity.php`、`.github/workflows/ci.yml`
- 核验工具：OpenCode（只读代码核查 + `gh run view 50230847660`）

## 1. 当前 release_gate 状态（来自 run `50230847660` @ `7d8e01a`）

```
发布门禁：CONDITIONAL_GO（code=PASS, capacity=PASS, ci=PASS, restore=PASS,
          production_ready=false, release_authorized=false）
failure_reasons: change_request=NOT_VERIFIED, production_window=NOT_VERIFIED,
                 drill_evidence=NOT_VERIFIED, production_preflight=NOT_VERIFIED
```

| 分类 | 检查项 | 状态 |
|---|---|---|
| 技术阻断项 | version_identity / source_identity / release_sha_binding / clean_worktree / migration_status / four_matrix_ci / capacity_long_running / worker_crash_recovery / backup_restore | **PASS**（在该 run） |
| 发布授权项 | change_request / production_window / drill_evidence / production_preflight | **NOT_VERIFIED** |
| 结论 | `CONDITIONAL_GO`；`production_ready=false`；`release_authorized=false` | — |

**技术失败 vs 授权缺失的边界**：当前 4 项阻断**全部属于授权/流程证据缺失，不是技术失败**。代码质量、四矩阵 CI、容量长跑+崩溃注入、备份恢复四项技术检查均为 PASS。但必须注意：这些 PASS 绑定的是 run `50230847660` 的 SHA `7d8e01a`；**当前 HEAD `71c5a9c` 尚无 CI run**，因此当前 HEAD 的技术阻断项判定为 NOT_VERIFIED（需一次新的 full run）。

## 2. 四项阻断逐项矩阵

| 项 | 代码/配置检查逻辑 | 需要的证据（字段/格式/有效期） | 目前是否具备 | 技术失败？ | 授权缺失？ | 不绕过门禁的满足方式 |
|---|---|---|---|---|---|---|
| `change_request` | `ProductionDrillEvidence::validate()`：`change_request_id` 匹配 `^CR-[A-Z0-9][A-Z0-9-]{1,19}-\d{3,8}$`；`approval_status=approved`；`approved_at` 带时区 ISO8601 且 `now - approved_at <= PRODUCTION_APPROVAL_MAX_AGE_SECONDS`（默认 86400s，最小 3600s）；`operator` 非空；`repository`/`version`（=v3.2.0）/`commit_sha`（=HEAD）一致；`evidence_id` 为 UUIDv4；`evidence_hash`=sha256(canonical 去掉 evidence_hash/signature)；`signature`=HMAC-SHA256(canonical 去掉 signature, `PRODUCTION_EVIDENCE_HMAC_KEY`)；`environment=production`；若非生产/无密钥 → 只记为 NOT_VERIFIED，不转 PASS | 以上全部字段的签名 JSON（`--drill-evidence=<file>` 或 CI 输入 `production_drill_evidence_path` 指向受保护环境内已就位文件），并由 CI 受保护 environment `production-gate` 的 secret `PRODUCTION_EVIDENCE_HMAC_KEY` 验签；`evidence_id` 不得重复（登记簿 `storage/logs/v218/production-evidence-registry.jsonl`） | **否**（无真实变更单、无签名工具运行、无密钥） | 否 | **是** | 1) 由负责人创建真实变更单号并批准，签发签名证据并登记；2) 或走单人项目确认路径（`--operator-confirm == release_tag`），见 §4 |
| `production_window` | 同一签名证据的 `window_start`/`window_end`/`drill_started_at`/`drill_finished_at` 均为带时区 ISO8601；`window_end > window_start`；`window_start >= approved_at`；`drill_end > drill_start`；`drill_start/drill_end` 落在窗口内；`drill_start >= approved_at`；`drill_end <= now+60`；`now - drill_end <= --evidence-max-age-hours`（默认 24h，最小 1h） | 同一签名证据 JSON 中的窗口与演练时间字段 | **否** | 否 | **是** | 同上；同时需真实生产演练在窗口内执行（当前生产演练 BLOCKED，见 22 报告） |
| `drill_evidence` | 同一签名证据：`drill_result=success`；`environment=production`；`operator` 非空；`evidence_id` UUIDv4 且未重复登记；`evidence_hash` 与 `signature` 通过；`tag_context`（`GITHUB_REF` 为 `refs/tags/`）下禁止生产放行 | 同一签名证据 JSON（其中 `drill_result=success`、`environment=production`），需真实生产演练证据 | **否**（G1/G4/G5 均 BLOCKED，无真实生产演练） | 否 | **是**（且依赖真实生产资源） | 完成真实生产演练后签发；或单人确认路径 |
| `production_preflight` | `bin/release-gate.php`：传 `--preflight-report=<file>` 时读 JSON，`EvidenceReport::assertShape()` 校验必需字段 `version/git_commit/branch/run_id/generated_at/test_duration/status/failure_reasons`，`version==APP_VERSION`，`git_commit` 为 40 位且 == 发布 HEAD；`status` 必须 PASS；或 `PRODUCTION_PREFLIGHT=1` 时现场执行 `ProductionPreflight::run()`（检查 configuration/php_runtime/queue_worker(PID 存活)/cron(含 migrate+worker 条目)/provider(可选 TCP)/database(SELECT 1)/migration(--status)/storage(目录可写+剩余≥100MiB)/uploads 读写/git SHA 等）；非生产上下文返回 NOT_VERIFIED（“禁止将 CI 结果当作生产预检”） | 在生产等价主机上运行 `php bin/production-preflight.php --out=<path> --expected-sha=<HEAD> [--worker-pid-file=… --cron-file=… --cron-check --provider-probe]` 生成的报告 JSON（或 CI 输入 `production_preflight_report_path`/`production_preflight_report_json`） | **否**（无生产主机；本地 `ProductionPreflight` 仅在非生产上下文运行） | 否 | **是**（依赖生产等价环境） | 在真实生产环境运行预检并提交报告；或单人确认路径 |

## 3. 其他阻断项（技术，非当前四项）

| 检查项 | 当前（`71c5a9c`）状态 | 解除条件 |
|---|---|---|
| `four_matrix_ci` / `capacity_long_running` / `worker_crash_recovery` / `backup_restore` / `clean_worktree` / `source_identity` / `version_identity` / `migration_status` / `release_sha_binding` | **NOT_VERIFIED**（尚无当前 HEAD 的 CI run；按 run 身份绑定，不能沿用 `7d8e01a` 的 run） | 授权后对 `71c5a9c`（或提交文档后的新 SHA）执行 full `workflow_dispatch` |
| `clean_worktree` | 在 CI 中 checkout 后为干净；本地当前有未跟踪 docs 目录 | 提交后干净 |

## 4. 满足方式（两条合法路径，均不做任何绕过）

### 路径 A：完整证据路径（推荐，真实生产发布）
1. 负责人创建变更单 `CR-…` 并批准（在 `PRODUCTION_APPROVAL_MAX_AGE_SECONDS` 内）；
2. 在批准窗口内完成真实生产等价演练（G1/G4/G5），生成 `ProductionDrillEvidence` JSON（所有必需字段），用 `PRODUCTION_EVIDENCE_HMAC_KEY` 计算 `evidence_hash` 与 `signature`，并登记 `evidence_id`；
3. 生产环境运行 `bin/production-preflight.php --out=... --expected-sha=<HEAD>` 生成预检报告，且 `status=PASS`；
4. 在受保护分支对该 SHA 执行 `workflow_dispatch`（`profile=full`，`release_tag=v3.2.0`，`production_drill_evidence_path=...`，`production_preflight_report_path=...`），`release_gate` 将给出 GO；
5. 再以 `release-authorization.yml` `workflow_dispatch(tag=v3.2.0, gate_run_id=<GO run>)` 创建 Release。

### 路径 B：单人项目确认路径（项目已有策略，需负责人明确批准）
- 在 `ci.yml` workflow_dispatch 中填 `release_tag=v3.2.0` 与 `release_operator_confirm=v3.2.0`（值必须精确等于 tag），`release-gate` 将 `change_request/production_window/drill_evidence/production_preflight` 四项标 `PASS(detail=single_operator_confirmation)` 并记录 `release_policy=single_operator` + `operator_confirm`；**但** 9 项技术阻断项（四矩阵 CI、容量长跑、崩溃注入、备份恢复、clean_worktree 等）仍必须真实 PASS，否则仍为 NO_GO 或 CONDITIONAL_GO。
- 该路径不产生真实生产演练证据，**发布评审中须记录为已接受风险**（项目仍缺 G1/G4/G5 真实环境验证）。

## 5. 严格禁止（已遵守，未执行）

- 未修改门禁默认值/检查逻辑（`git diff 71c5a9c -- bin/release-gate.php app/Release/` 为空）；
- 未写入虚假环境变量/伪造生产窗口/用模拟证据冒充真实演练；
- 未将 `NOT_VERIFIED` 改为 `VERIFIED`；
- 未跳过 `release_gate` 或删除其检查项。

## 6. 本轮本地尝试说明

- 尝试在本地运行 `php bin/release-gate.php --expect-version=v3.2.0 …`：因当前工作区含未跟踪 docs 目录 → `clean_worktree=FAIL`，且本地证据目录（`storage/logs/v218/ci`、`ci-load-evidence`、`restore-drill-ci-report.json`）为旧 SHA 证据/不匹配 → `four_matrix_ci=NOT_VERIFIED`、`capacity_long_running=FAIL`、`backup_restore=FAIL`，退出码 1（NO_GO）。这是预期的“本地无法替代 CI 证据”行为，**不作为任何结论依据**；临时输出已删除。

## 7. 结论

- 当前 release_gate 4 项阻断 = **授权/生产证据缺失**，非技术失败；
- 但当前 HEAD 的 9 项技术阻断项因无专属 CI run 而 **NOT_VERIFIED**；
- 必须授权后触发 full CI；若要在当前 HEAD 得到 GO，需路径 A 或 B 之一。
