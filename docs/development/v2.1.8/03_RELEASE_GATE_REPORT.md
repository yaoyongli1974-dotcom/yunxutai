# v2.1.8 Release Gate 判定报告

## 1. 本地预检（提交前）
- 报告：`storage/logs/v218/release-gate-local-with-evidence.json`
- 判定：`NO_GO`，退出码 1，`production_ready=false`，`no_tag_no_release=true`。
- 通过项：`version_identity`、`source_identity`、`release_sha_binding`、`configuration_integrity`、`install_upgrade_scripts`、`migration_status`、`security_scan`、`capacity_long_running`、`worker_crash_recovery`、`backup_restore`。
- 阻断项：`clean_worktree=FAIL`（尚有待提交改动）、`four_matrix_ci=NOT_VERIFIED`（本地无法产生真实 GitHub Actions 证据）。
- 结论：本地预检正确阻断，未降级为 PASS，未创建 Tag/Release。

## 2. 云端最终判定（真实 GitHub Actions 运行）

- 运行：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000
- 分支/提交/attempt：`fix/v2.1.8-release-reliability` / `046e6b07a856894220b854fbecdfaf9875fa7c8a` / `1`
- 门禁 Job：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000/job/141629813321 （success）
- 最终报告产物：`release-gate-report-v218/release-gate.json`（本地副本 `/tmp/opencode/v218-final-artifacts/release-gate-report-v218/release-gate.json`）
- `generated_at=2026-11-30T12:22:08+08:00`，`test_duration=0.403`，`status=NOT_VERIFIED`
- **判定：`CONDITIONAL_GO`**，`production_ready=false`，`no_tag_no_release=true`，`never_downgrade_to_pass=true`
- 唯一未通过项：`production_window=NOT_VERIFIED`（未提供生产变更单号 / 生产演练窗口）
- `failure_reasons=['production_window=NOT_VERIFIED']`

### 检查项明细
| 检查项 | 状态 | 摘要 |
| --- | --- | --- |
| `version_identity` | PASS | 三个版本来源均 v2.1.8，目标 v2.1.8 |
| `source_identity` | PASS | HEAD=`046e6b07…`，分支=`fix/v2.1.8-release-reliability`，工作区干净 |
| `release_sha_binding` | PASS | Run `46349560000` / SHA `046e6b07…` / attempt `1` |
| `clean_worktree` | PASS | 证据与源码同一 SHA，无未提交改动 |
| `configuration_integrity` | PASS | 配置模板齐全 |
| `install_upgrade_scripts` | PASS | 安装/升级/灾备脚本语法通过 |
| `migration_status` | PASS | 无 pending/missing，含回滚策略 |
| `security_scan` | PASS | 受控文件未发现疑似凭据 |
| `gitleaks_evidence` | PASS | Gitleaks Run ID：`46349560000` |
| `four_matrix_ci` | PASS | 四矩阵全部 PASS，同 run / 同 SHA / 同 attempt |
| `capacity_long_running` | PASS | 1800 秒完成 53674（两个 load Job） |
| `worker_crash_recovery` | PASS | Worker PID 3788，进程退出确认、租约恢复、他人重领、终态唯一 |
| `backup_restore` | PASS | RPO 1/86400 秒，RTO 2/14400 秒；报告绑定同一 SHA |
| `production_window` | NOT_VERIFIED | 未取得生产变更单号 / 演练时间窗口 |

### 门禁边界
- 门禁只判定、只写报告；未创建任何 Tag / Release，未修改生产数据。
- `CONDITIONAL_GO` 明确 `production_ready=false`，不因技术证据齐全而升级为 GO；`NO_GO` 会退出 1 阻断。
- 真实生产放行仍需提供变更单号与演练窗口，并由运维审批。

## 3. 门禁修复的云端实证
- 首次 full 运行 `46345307441`（SHA `7357205…`）因既有 `--no-uploads` 恢复演练必然触发 `E_FILE_HASH` 被取消；本地复现同样失败。
- 第二次运行 `46345762362`（SHA `4223a50…`）六个证据 Job 全部成功，但门禁因下载产物 `ci/ci/` 嵌套与 detached HEAD 分支身份不符而未产出报告；用其真实证据本地模拟门禁修复后得到 `CONDITIONAL_GO`。
- 第三次（最终）运行 `46349560000`（SHA `046e6b0…`）修复全部三项后，六个证据 Job + 门禁 Job 全部 success，报告如上。
