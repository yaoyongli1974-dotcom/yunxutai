# 07 · release_gate 证据闭环

- 核验时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 执行工具：OpenCode（只读代码核查 + `gh run view`）
- 实现位置：`bin/release-gate.php`、`app/Release/ProductionDrillEvidence.php`、`app/Release/ProductionPreflight.php`、`app/Release/ReleaseIdentity.php`、`.github/workflows/ci.yml`、`.github/workflows/release-authorization.yml`

## 1. 结论

| 项 | 状态 |
|---|---|
| `release_gate` 技术阻断项（version_identity / source_identity / release_sha_binding / clean_worktree / migration_status / four_matrix_ci / capacity_long_running / worker_crash_recovery / backup_restore） | 在 run `50230847660` @ `7d8e01a` 中为 **PASS**（`code=PASS, capacity=PASS, ci=PASS, restore=PASS`） |
| `change_request` | **NOT_VERIFIED** |
| `production_window` | **NOT_VERIFIED** |
| `drill_evidence` | **NOT_VERIFIED** |
| `production_preflight` | **NOT_VERIFIED** |
| 单一操作者确认（`--operator-confirm == release_tag`） | 未提供 |
| 最终 `verdict` | **CONDITIONAL_GO**（`production_ready=false, release_authorized=false`） |

结论：**release_gate 仍为 BLOCKED（未取得 GO）**。本轮未修改任何门禁逻辑、未绕过任何检查、未伪造任何签名证据。

## 2. 四项发布授权证据的来源与有效期（代码核查）

| 项 | 所需证据格式 / 来源 | 有效期 / 绑定 | 授权人 |
|---|---|---|---|
| `change_request` | `ProductionDrillEvidence` 签名证据 JSON，字段 `change_request_id` 需匹配 `^CR-[A-Z0-9][A-Z0-9-]{1,19}-\d{3,8}$`，`approval_status=approved`，并含 `repository/version/commit_sha/approved_at/operator/environment/evidence_id/evidence_hash/signature` 等全部 `REQUIRED_FIELDS` | `approved_at` 超过 `PRODUCTION_APPROVAL_MAX_AGE_SECONDS`（默认 86400s）失效；`commit_sha` 须绑定当前 HEAD | 受控密钥 `PRODUCTION_EVIDENCE_HMAC_KEY` 签发的审批记录 |
| `production_window` | 同一签名证据中的 `window_start`/`window_end`，当前时间须落在窗口内 | 窗口时间 | 同上 |
| `drill_evidence` | 同一签名证据中的 `drill_started_at`/`drill_finished_at`/`drill_result=success`/`environment=production`；且需在 `PRODUCTION_EVIDENCE_REGISTRY`（默认 `storage/logs/v218/production-evidence-registry.jsonl`）登记 | 证据时间不超过 `--evidence-max-age-hours`（默认 24h 且最低 1h） | 同上 |
| `production_preflight` | 由受控生产环境运行 `php bin/production-preflight.php --out=<file> --expected-sha=<HEAD> ...` 产出的报告（`EvidenceReport` 形状 + `git_commit` == HEAD），经 `--preflight-report=` 传入；或在 `PRODUCTION_PREFLIGHT=1` 下现场执行 `ProductionPreflight::run()` | 报告 SHA 必须 == 发布 HEAD；非生产上下文返回 NOT_VERIFIED | 生产环境操作者 |

算法事实（`bin/release-gate.php` §12–§13）：

- 未提供 `--drill-evidence` 时，三项统一 `NOT_VERIFIED`，提示“未提供真实变更审批/生产演练签名证据；非空字符串不构成审批”。
- 未提供 `--preflight-report` 且未设置 `PRODUCTION_PREFLIGHT=1` 时，`production_preflight` 为 `NOT_VERIFIED`，提示“未取得受控生产预检上下文；禁止将 CI 结果当作生产预检”。
- 单人项目放行路径：`--operator-confirm` 精确等于 `release_tag`（或 `--expect-version`）时，把上述四项标记 `PASS` 且 `detail=single_operator_confirmation`，并在报告 JSON 记录 `operator_confirm` 与 `release_policy=single_operator`。这是“操作者确认”，**不是**签名证据；本轮未使用。

## 3. 本轮未提供这些证据的原因

| 缺失 | 原因 |
|---|---|
| `change_request` 签名记录 | 未产生真实变更单与签名（需要用户确认真实变更单号、审批时间、责任人，并用 `PRODUCTION_EVIDENCE_HMAC_KEY` 签名） |
| `production_window` | 无经用户确认的生产演练窗口 |
| `drill_evidence` | 无“生产环境”演练（生产环境 E2E、真实对象存储、真实快照升级均 BLOCKED，见 01/11/12 报告） |
| `production_preflight` | 无生产主机/生产环境访问（见 12 报告 BLOCKED） |

按任务书 §4.5：不得用伪造文件、空文件或合成数据冒充真实证据；不得通过修改脚本让门禁无条件返回成功。因此以上四项保持 `NOT_VERIFIED`，`release_gate` 维持 `CONDITIONAL_GO`。

## 4. 证据链现状

| 证据 | 位置 | 对应门禁 |
|---|---|---|
| CI run `50230847660`（`7d8e01a`，6/7 success） | GitHub Actions；摘要 `docs/reviews/V3.2.0_FINAL_COMMIT_CI_REPORT.md` | four_matrix_ci / capacity_long_running / worker_crash_recovery |
| 备份恢复演练 PASS（合成库 `20261218-103026`、`20261218-124054`） | `docs/reviews/evidence/v3.2.0/restore-drill-*-PASS.{json,md}` | backup_restore |
| 故障注入 `HASH_MISMATCH` → `E_FILE_HASH` | `docs/reviews/evidence/v3.2.0/restore-drill-inject-HASH_MISMATCH-FAIL.json` | backup_restore |
| 本地全量 592 通过 / 0 失败 | `docs/reviews/evidence/v3.2.0/php-test-suite-summary.txt` | 参照 |

## 5. 是否影响发布

**是**：`release_gate` 未 GO。解除方式（任选其一）：

1. **完整证据路径**：提供签名 `ProductionDrillEvidence`（change_request + production_window + drill_evidence）+ 生产 `production-preflight` 报告（均绑定当前 HEAD SHA），按 CI 严格 GO 门禁重跑；
2. **单人项目确认路径**：用户在 `workflow_dispatch` 填报 `release_tag=v3.2.0` 与 `release_operator_confirm=v3.2.0`（或本地 `--operator-confirm=v3.2.0`），由 release_gate 记录 `single_operator_confirmation` 后放行；该路径仍需技术阻断项全部真实 PASS。

无论哪条路径，在 `drill_evidence` 缺失真实生产演练的前提下，正式生产发布仍应完成 G1/G3/G4/G5（见 `15_FINAL_RELEASE_GATE_ACCEPTANCE.md`）。
