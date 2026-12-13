# v2.1.7 发布门禁审计（06）

更新时间：2026-11-30（Asia/Shanghai）
证据提交：`784ebe15d291220996b27fb8bf0ed3d316b00104`

## 1. 门禁改造

`bin/release-gate.php` 由「布尔堆叠 + 二态 GO/NO-GO」改为分层检查，全部检查项状态限定为 `PASS` / `FAIL` / `SKIPPED` / `NOT_VERIFIED`，SKIPPED 与 NOT_VERIFIED 不自动转 PASS。

检查组：`version_identity`、`source_identity`、`clean_worktree`、`configuration_integrity`、`install_upgrade_scripts`、`migration_status`、`security_scan`、`gitleaks_evidence`、`four_matrix_ci`、`capacity_long_running`、`worker_crash_recovery`、`backup_restore`、`production_window`。

判定规则（`app/Release/ReleaseIdentity.php::verdict()`）：

- P0/P1 阻断组任一 FAIL 或 NOT_VERIFIED → `NO_GO`；
- 核心通过但生产窗口未确认 → `CONDITIONAL_GO`，`production_ready=false`；
- 全部通过且生产窗口确认 → `GO`。

CLI 参数（已有的全部保留并补充）：`--expect-version`（正式放行必填）、`--evidence-dir`、`--load-report`、`--restore-report`、`--out`、`--expected-run-id`、`--expected-sha`、`--expected-repository`、`--expected-workflow`、`--evidence-max-age-hours`、`--crash-injection`。

无当前 `GITHUB_RUN_ID` 且未显式传 `--expected-run-id` 时，`four_matrix_ci` 固定为 NOT_VERIFIED，避免把本机历史 JSON 误判为 CI 证据。

## 2. 实际执行命令

基础检查（退出码 0）：

```bash
git status --short
git rev-parse HEAD          # 784ebe15d291220996b27fb8bf0ed3d316b00104
php -v                      # 8.4.28
php -l app/bootstrap.php
php -l config/config.php
php -l bin/release-gate.php
vendor/bin/phpstan analyse --no-progress   # [OK] No errors
DB_DATABASE=jidian_test bash bin/test.sh   # 通过 313，失败 0，退出码 0
git diff --check            # 无输出
```

版本缺失校验：

```bash
DB_DATABASE=jidian_test php bin/release-gate.php --out=/tmp/opencode/gate-noversion.json
# 退出码 1，version_identity=FAIL，verdict=NO_GO
```

正式门禁（本环境证据）：

```bash
DB_DATABASE=jidian_test php bin/release-gate.php \
  --expect-version=v2.1.7 \
  --evidence-dir=storage/logs/ci \
  --load-report=storage/logs/v217/long-running-report.json \
  --restore-report=storage/logs/v217/restore-report.json \
  --out=storage/logs/v217/release-gate.json
```

最终 JSON 与逐项状态以 `storage/logs/v217/release-gate.json` 为准（该文件被 .gitignore 忽略，是真实运行产物）。

## 3. 预期与实测差异说明

- `four_matrix_ci`：本机无 GitHub Run → NOT_VERIFIED；不是代码测试失败，而是缺少可验证证据。CI workflow 已实现四份证据的生成、上传与门禁校验（见 04）。
- `clean_worktree`：本目录文档在证据提交后写入 → FAIL；正式发布须提交全部交付物、在干净工作区重跑。
- `production_window`：无生产环境确认 → NOT_VERIFIED，`production_ready=false`。

## 4. 自动化覆盖

`tests/integration/v217-release-evidence.php` 的隔离夹具验证：

- 缺失 `--expect-version`、空版本、非法版本、来源不一致 → FAIL；
- 版本覆盖冲突、Git SHA 不一致、无 SHA → FAIL；
- 四矩阵缺失/重复/损坏/过期/混用 SHA/Run/缺 ID → FAIL；
- 恢复报告标志失败、RPO/RTO 超标、历史报告 → FAIL；
- 容量报告故障注入失败、退出码非零、时长不足、不变量失败 → FAIL；
- `GO` / `CONDITIONAL_GO` / `NO_GO` 分层判定正确。

全部测试实际执行通过（313/313）。
