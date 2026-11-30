# v2.1.8 GitHub Actions 四矩阵真实证据

- 最终运行：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000
- 触发方式：`workflow_dispatch`，`profile=full`
- 源码 SHA：`046e6b07a856894220b854fbecdfaf9875fa7c8a`（分支 `fix/v2.1.8-release-reliability`）
- `run_attempt=1`；四个 tests Job 与两个 load-matrix Job 均为 success；release_gate Job success。

## 1. 四矩阵 Job 与证据身份

| 矩阵 | Job 链接 | PHP | 数据库镜像（实测版本） | 通过/失败/跳过 | 迁移 / Doctor | 证据文件 |
| --- | --- | --- | --- | --- | --- | --- |
| PHP 8.4 + MySQL 8.4 | [141619693953](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000/job/141619693953) | 8.4.28 | mysql:8.4（8.4.13） | 322 / 0 / 0 | PASS / PASS | `evidence-tests-php84-mysql84.json` |
| PHP 8.5 + MySQL 8.4 | [141619693957](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000/job/141619693957) | 8.5.13 | mysql:8.4（8.4.13） | 322 / 0 / 0 | PASS / PASS | `evidence-tests-php85-mysql84.json` |
| PHP 8.4 + MariaDB 11 | [141619694028](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000/job/141619694028) | 8.4.28 | mariadb:11（11.8.10） | 322 / 0 / 0 | PASS / PASS | `evidence-tests-php84-mariadb11.json` |
| PHP 8.5 + MariaDB 11 | [141619693986](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000/job/141619693986) | 8.5.13 | mariadb:11（11.8.10） | 322 / 0 / 0 | PASS / PASS | `evidence-tests-php85-mariadb11.json` |

四份证据共同身份（逐份核对一致）：
- `version=target_version=v2.1.8`；`git_commit=github.sha=046e6b07…`；`branch=fix/v2.1.8-release-reliability`
- `github.repository=yaoyongli1974-dotcom/yunxutai`；`github.workflow=CI`
- `github.run_id=46349560000`；`github.run_attempt=1`；`github.job_id=tests`
- `status=PASS`；`failure_reasons=[]`；`self_test=false`；`schema_version=1`
- 必需标记均存在：`云叙台 · 集成测试`、`[v2.1.6 专项测试]`、`[v2.1.7 专项测试]`、`[v2.1.8 专项测试]`、`通过：`

## 2. 容量与崩溃证据 Job

| Job | 链接 | 结果 |
| --- | --- | --- |
| load-matrix (8.4, mysql:8.4) | [141619694079](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000/job/141619694079) | success，1800 秒长跑，崩溃轮次 `b1877c63…` PID 3788 |
| load-matrix (8.5, mariadb:11) | [141619693741](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46349560000/job/141619693741) | success，1800 秒长跑，崩溃轮次 `68055b0f…` PID 3145 |

产物：`load-matrix-8.4-0/`、`load-matrix-8.5-1/`（含 112 份 `round-report.json` 与两份 `long-running-report.json`）。

## 3. 备份恢复证据
- 由 `php84-mysql84` Job 在同 SHA 上真实执行 `bin/backup.php --keep=1` + `bin/restore-drill.php`，报告 `restore-drill-ci-report.json`。
- 身份：`version=target_version=v2.1.8`，`git_commit=046e6b07…`，`branch=fix/v2.1.8-release-reliability`，`run_id=46349560000`，`status=PASS`，`failure_reasons=[]`，`test_duration=1.26`，`rpo_met=true`，`rto_met=true`。

## 4. 证据真实性约束
- 证据目录统一 `storage/logs/v218/ci/`；未发现 v214/v216/v217 报告混入。
- `bin/ci-evidence.php` 真实模式仅接受 `GITHUB_ACTIONS=true`，CLI 身份覆盖仅 `--self-test=1` 生效；夹具 `self_test=true` 会被 `ReleaseIdentity::validateFourMatrix()` 拒绝。
- 缺失、重复、损坏、过期、混用 SHA/Run/attempt、failed>0、skipped>0、runtime 与矩阵不符均已在 `tests/integration/v217-release-evidence.php` 负向测试中验证阻断。
- 本次四矩阵证据与本地夹具、历史报告无任何混用；门禁核对结果见 `03_RELEASE_GATE_REPORT.md`。

## 5. 过程中发现并修复的 CI 缺陷（均有真实运行记录）
1. `46345307441`（SHA `7357205…`）：既有 `backup.php --no-uploads` 使隔离恢复的 `file_hash_check` 必然 `E_FILE_HASH`，本地同条件复现；已移除该参数。该次运行被取消，未作为最终证据。
2. `46345762362`（SHA `4223a50…`）：六个证据 Job 全绿，但 `merge-multiple` 下载后证据位于 `ci/ci/`，且 checkout 到 SHA 导致 detached HEAD 分支身份为 `HEAD`，门禁 Job 未产出报告；已增加路径归位/数量断言并恢复分支 checkout。用其真实证据本地模拟门禁得到 `CONDITIONAL_GO`。
3. `46349560000`（SHA `046e6b0…`）：全部修复生效，门禁 Job success。
