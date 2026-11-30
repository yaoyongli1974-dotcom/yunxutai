# 云端四矩阵与最终门禁证据（v2.1.8 后续专项）

## 验证运行

- Run ID：`46387917757`，Attempt：`1`，触发：`workflow_dispatch(profile=full)`
- Commit SHA：`d739709a2dbd7e93d4ebfb8c739e88392cf67394`
- 分支：`fix/v2.1.8-production-gate-hardening`
- 结论：`success`（7 个 Job 全部成功）
- 运行链接：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46387917757

| Job | 结论 | 链接 |
| --- | --- | --- |
| tests (8.4, mysql:8.4) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46387917757/job/141742820280 |
| tests (8.5, mysql:8.4) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46387917757/job/141742820162 |
| tests (8.4, mariadb:11) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46387917757/job/141742820199 |
| tests (8.5, mariadb:11) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46387917757/job/141742819763 |
| load-matrix (8.4, mysql:8.4) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46387917757/job/141742820338 |
| load-matrix (8.5, mariadb:11) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46387917757/job/141742820437 |
| release_gate | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46387917757/job/141759279363 |

## 四矩阵证据身份

四份 `evidence-tests-*.json` 均为：`version=target_version=v2.1.8`、`git_commit=github.sha=d739709a…`、`branch=fix/v2.1.8-production-gate-hardening`、`repository=yaoyongli1974-dotcom/yunxutai`、`workflow=CI`、`run_id=46387917757`、`github.run_attempt=1`、`job_id=tests`、`status=PASS`、`failure_reasons=[]`、`self_test=false`。

| 矩阵 | PHP | 数据库 | 集成测试 | 迁移/Doctor |
| --- | --- | --- | --- | --- |
| php84-mysql84 | 8.4.28 | MySQL 8.4.13 | 346 通过 / 0 失败 / 0 跳过 | PASS |
| php85-mysql84 | 8.5.13 | MySQL 8.4.13 | 346 / 0 / 0 | PASS |
| php84-mariadb11 | 8.4.28 | MariaDB 11.8.10 | 346 / 0 / 0 | PASS |
| php85-mariadb11 | 8.5.13 | MariaDB 11.8.10 | 346 / 0 / 0 | PASS |

346 = 原 322 项 + 本轮新增 24 项生产门禁专项测试，证明新增负向测试在真实四矩阵中执行。

## 容量与崩溃恢复（真实云端报告）

- 两份 `long-running-report.json`：`status=PASS`，`version=v2.1.8`，SHA/branch 与发布运行一致，时长 1800s / 1802s。
- 真实崩溃注入：PID `3638`（round `807fafca-a248-4be9-a7db-224e72d797ae`）与 PID `3286`（round `92eb4492-612f-4ed5-b73e-d310ed70f885`）；`identity_verified=true`、`identity_reverified_before_signal=true`、`pid_reuse_detected=false`、`process_exit_confirmed=true`、`lease_expired_observed=true`、`lease_recovered=true`、`reclaimed_by_other_worker=true`、`terminal_state_verified=true`、`final_invariants.status=PASS`。
- 备份恢复报告：`version=target_version=v2.1.8`、`git_commit=d739709a…`、`branch` 一致、`status=PASS`、`rpo_met=true`、`rto_met=true`、`test_duration=1.528`。

## 最终 Release Gate 报告

来源：`release-gate-report-v218/release-gate.json`（Run 46387917757）。

| 字段 | 值 |
| --- | --- |
| verdict | `CONDITIONAL_GO` |
| status | `NOT_VERIFIED` |
| `production_ready` | `false` |
| `release_authorized` | `false` |
| `no_tag_no_release` | `true` |
| `never_downgrade_to_pass` | `true` |
| `failure_reasons` | `change_request=NOT_VERIFIED`, `production_window=NOT_VERIFIED`, `drill_evidence=NOT_VERIFIED`, `production_preflight=NOT_VERIFIED` |
| `unverified_items` | 同上四项 |

检查项：`version_identity`、`source_identity`、`release_sha_binding`、`clean_worktree`、`configuration_integrity`、`install_upgrade_scripts`、`migration_status`、`security_scan`、`gitleaks_evidence`、`four_matrix_ci`、`capacity_long_running`、`worker_crash_recovery`、`backup_restore` 全部 PASS；四项生产授权相关检查为 NOT_VERIFIED。

结论：技术验证完整通过，但缺少受控变更审批签名、已批准生产演练窗口与签名演练证据，门禁按设计保持 CONDITIONAL_GO，**不具备生产放行条件**；未创建 Tag/Release，未部署生产。

## 迭代二：受控签发机制补齐后的最终云端运行

- Run ID：`46372973297`，Attempt：`1`，触发：`workflow_dispatch(profile=full)`
- Commit SHA：`cdd54ec883801d9c0897f845cba0d0d1cad41664`
- 结论：`success`（7 个 Job 全部成功）
- 运行链接：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46372973297

| Job | 结论 | 链接 |
| --- | --- | --- |
| tests (8.4, mysql:8.4) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46372973297/job/141693872897 |
| tests (8.5, mysql:8.4) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46372973297/job/141693872858 |
| tests (8.4, mariadb:11) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46372973297/job/141693873071 |
| tests (8.5, mariadb:11) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46372973297/job/141693872887 |
| load-matrix (8.4, mysql:8.4) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46372973297/job/141693872805 |
| load-matrix (8.5, mariadb:11) | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46372973297/job/141693872503 |
| release_gate | success | https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46372973297/job/141706807058 |

四矩阵证据身份复核：`version=target_version=v2.1.8`、`git_commit=github.sha=cdd54ec8…`、`branch=fix/v2.1.8-production-gate-hardening`、`run_id=46372973297`、`run_attempt=1`、`status=PASS`、`failure_reasons=[]`、`self_test=false`；集成测试均为 **346 通过 / 0 失败 / 0 跳过**（新增受控签发工具正负向测试已在真实四矩阵执行）。

最终门禁（artifact `release-gate-report-v218/release-gate.json`）：`verdict=CONDITIONAL_GO`、`status=NOT_VERIFIED`、`production_ready=false`、`release_authorized=false`、`no_tag_no_release=true`、`never_downgrade_to_pass=true`；13 项技术检查全部 PASS，`change_request`/`production_window`/`drill_evidence`/`production_preflight` 仍为 NOT_VERIFIED。原因不是技术实现不足，而是**没有授权人员提供真实审批/演练/预检输入与受控密钥**；签发工具已具备在受控环境生成合法证据的能力，但本专项不会代替审批人签发。
