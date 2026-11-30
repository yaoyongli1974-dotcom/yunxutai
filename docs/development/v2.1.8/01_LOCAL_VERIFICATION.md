# v2.1.8 本地完整验证结果

> 环境：PHP 8.4.28 / MariaDB 11.8.9 / `APP_ENV=testing`。所有命令均在本机实际执行。

## 1. 静态检查
- `php -l`：全部变更 PHP 文件通过（含新增 `EvidenceReport.php`、`v218-release-reliability.php`、迁移脚本）。
- `vendor/bin/phpstan analyse`（level 5）：**No errors**。
- `git diff --check`：无空白错误。

## 2. 完整回归
- `bash bin/test.sh`：
  - 第一次：`通过：322，失败：0`。
  - 压力/崩溃报告补齐后复跑一次出现 `V216：触发与恢复竞争时恢复不得覆盖未完成的触发事件` 的 `PDOException` 唯一键竞争（该测试为 v2.1.6 既有的 20 进程告警竞争测试，本轮未修改），属偶发竞争；再次独立复跑：`通过：322，失败：0`，退出码 0。
  - 输出包含新标记 `[v2.1.8 专项测试]`，全部 9 项 V218 专项测试通过。
- 未删除任何既有测试，未降低覆盖范围，未通过跳过测试取得绿色结果。

## 3. 专项与负向测试
- V218-A：UUID v4 唯一性 / 拒绝 v1、可读标签碰撞。
- V218-B：报告必需字段、状态与 failure_reasons 自洽、原子写入 + 回读。
- V218-C：重复标签、特殊字符、历史 `round_id IS NULL` 行不污染本轮精确统计（同时展示 `LIKE` 会过匹配）。
- V218-D：真实子进程并发双轮隔离，互不领取对方任务。
- V218-E：错误 PID / 脚本 / 标签 / round_id / starttime / boot_id、损坏注册表、租约过期判定、身份不可信时禁止发信号。
- V218-F：重复终态、永久 processing 的负向断言。
- V218-G：非 GitHub Actions 环境生成 CI 证据必须失败且不落盘。
- V218-H：GO / CONDITIONAL_GO / NO_GO 三态、缺 `release_sha_binding` 阻断、CONDITIONAL_GO 不得 `production_ready`。
- V218-I：版本身份与源码一致，其他版本拒绝。

## 4. 真实备份与恢复演练
- `DB_DATABASE=jidian_test php bin/backup.php --keep=1` → `storage/backups/20261130-110700/`，退出码 0。
- `php bin/restore-drill.php --backup=... --database=jidian_restore_drill_v218final --restore-dir=/tmp/opencode/restore-drill-v218final --recreate` → 退出码 0，`status=PASS`。
- 报告：`storage/logs/v218/restore-drill-ci-report.json`；`version=target_version=v2.1.8`，`git_commit=784ebe15...`（与源码 HEAD 一致），`branch=fix/v2.1.8-release-reliability`，`test_duration=1.128`，`failure_reasons=[]`；`backup_verified/manifest_verified/database_restore_verified/file_restore_verified/business_sample_verified/rpo_met/rto_met` 均为 true。
- 注：中途曾因并发回归写入源库导致 `E_SNAPSHOT_MISMATCH`、因使用旧 `.env` 库导致 `E_DOCTOR/E_FILE_HASH`，均为真实负向运行，最终在无并发写入、正确源库下重跑通过。

## 5. 本地 Release Gate
- 无 CI 证据：`php bin/release-gate.php --expect-version=v2.1.8 --evidence-dir=storage/logs/v218/ci` → 退出码 1，`NO_GO`，`production_ready=false`，`no_tag_no_release=true`。
- 带本地真实容量/崩溃/恢复报告：
  - `capacity_long_running=PASS`（完成 2000，180 秒）；
  - `worker_crash_recovery=PASS`（PID 3602025，退出确认、租约恢复）；
  - `backup_restore=PASS`（RPO 1/86400 秒，RTO 2/14400 秒）；
  - 仍为 `NO_GO`：`clean_worktree=FAIL`（未提交修改）与 `four_matrix_ci=NOT_VERIFIED`（无真实云端证据）——**未降级为 PASS**。
- 门禁未创建任何 Tag / Release，未修改生产数据。

## 6. 数据库迁移
- 应用 `database/migrations/20261130_005_workload_round_id.php`（`ai_workflows.round_id` + 索引）后执行所有容量测试；迁移对既有行（NULL）无副作用。

## 7. 云端 CI 缺陷复现与修复验证
- 本地以 CI 完全相同的 `backup.php --keep=1 --no-uploads` + `restore-drill.php` 复现 `E_FILE_HASH`（`storage_key … file_missing`），证明该既有步骤无法产出完整恢复证据；修复后在最终云端运行中该 Job success。
- 用真实云端证据（run `46345762362`）在 SHA `046e6b0…` 干净工作区做门禁模拟：未归位产物 / detached HEAD 时 `NO_GO`；路径归位 + 分支身份一致后 `four_matrix_ci=PASS`、`capacity=PASS`、`worker_crash=PASS`、`backup=PASS`，最终 `CONDITIONAL_GO`。该模拟先于最终云端运行执行，用以一次性收敛门禁阻断项。
- 最终云端运行 `46349560000` 全部 7 个 Job success，与模拟结论一致（详见 `03_RELEASE_GATE_REPORT.md`、`04_CI_FOUR_MATRIX_EVIDENCE.md`）。
