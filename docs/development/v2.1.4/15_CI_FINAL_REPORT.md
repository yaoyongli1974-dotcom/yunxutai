# v2.1.4 CI 门禁报告

## 1. 门禁配置（未降低）

`.github/workflows/ci.yml`：

- `tests` 作业矩阵：PHP 8.4 / 8.5 × MySQL 8.4 / MariaDB 11，`fail-fast: false`，无任何 `continue-on-error`。
- 步骤：gitleaks（fetch-depth 0）→ 本地 secret scan → PHP 语法检查 → 小程序 JS 语法 → PHPStan level 5 → 完整 `bin/test.sh` → 迁移状态/重复执行 → Doctor → 凭据 grep。
- 新增 `workflow_dispatch` 手动 `load-matrix` 作业：PHP 8.4/MySQL 8.4 与 PHP 8.5/MariaDB 11 两档，分别跑 1W/100、2W/200、4W/500、8W/1000 并上传日志产物；不改变 PR/main 门禁。
- 新增测试已由 `tests/run.php` 纳入 `bin/test.sh`：`workflow-step-atomicity.php`、`workflow-race-matrix.php`、`provider-timeout-matrix.php`、`workflow-security-regression.php`、`alert-closure.php` 新增断言。

## 2. 本机实际执行证据

| 门禁 | 命令 | 结果 |
|---|---|---|
| 完整测试 | `DB_NAME=jidian_test DB_DATABASE=jidian_test bash bin/test.sh` | EXIT=0，215 通过 / 0 失败；`storage/logs/v214/tests-final5.log` |
| PHPStan L5 | `vendor/bin/phpstan analyse --no-progress` | EXIT=0，No errors；`storage/logs/v214/phpstan-final.log` |
| Secret scan | `bash bin/secret-scan.sh` | EXIT=0，未发现疑似凭据；`storage/logs/v214/secret-scan.log` |
| Doctor | `php -d upload_max_filesize=20M -d post_max_size=25M bin/doctor.php` | EXIT=0，无阻断项（3 条环境警告）；`storage/logs/v214/doctor.log` |
| 迁移状态 | `php bin/migrate-v2.php --status` | 全部 applied（39 行） |
| 迁移重复执行 | `php bin/migrate-v2.php` 两次 | 成功，无重复变更 |
| 文件完整性 | `DB_DATABASE=jidian_test php bin/file-integrity-check.php --all` | EXIT=0，411 孤儿只读列出，无删除 |
| 备份恢复 | `bin/backup.php` + `bin/restore-drill.php` | PASS，EXIT=0；`storage/logs/v214/restore-drill.log` |

## 3. GitHub Actions

- 基线参考：v2.1.3 时期 CI Run `46223786003`（success，head_sha=`370c1efd`），见 `00_BASELINE_REPORT.md`。
- **本轮 main 推送 CI Run：`46229043623`，结论 `success`，head_sha `a42f940e427a148c90526a705e5d3dc8237dc981`**（[运行页](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46229043623)）。
- 矩阵逐项结论（GitHub Actions jobs API 实测）：`tests (8.4, mysql:8.4)` success；`tests (8.5, mysql:8.4)` success；`tests (8.4, mariadb:11)` success；`tests (8.5, mariadb:11)` success。四档均完成 gitleaks、secret scan、PHP 语法、JS 语法、PHPStan L5、完整测试、迁移状态/重复执行、Doctor 与凭据 grep。
- 该 push Run 中 `load-matrix` 按设计为 skipped（仅 `workflow_dispatch` 触发）。
- **手动压测 Run：`46229280301`，event=`workflow_dispatch`，head_sha=`a42f940e427a148c90526a705e5d3dc8237dc981`**（[运行页](https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46229280301)）。`load-matrix (8.4, mysql:8.4)` 与 `load-matrix (8.5, mariadb:11)` 的 1W/100、2W/200、4W/500、8W/1000 全部 success；8W/1000 分别为 1000/1000 完成、0 失败、P95 130ms / 91ms、吞吐 12.27 / 13.69 任务每秒、全部不变量为 0。同 Run 的 `tests` 四档也 success。artifact：`load-matrix-8.4-0`、`load-matrix-8.5-1`。

## 4. 门禁判定

本机可执行门禁全部通过；MySQL 8.4 与 PHP 8.5 由 CI 四矩阵实测通过；8 Worker / 1000 任务在 CI 两种数据库/PHP 组合下有真实通过证据。全部放行条件满足，放行状态升级为 **GO**。
