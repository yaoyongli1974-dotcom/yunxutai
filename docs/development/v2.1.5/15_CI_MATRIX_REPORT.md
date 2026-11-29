# CI 四矩阵报告（15）

## 1. 既有门禁（未降级）

`.github/workflows/ci.yml` 保留 `tests` 四矩阵：`php 8.4 + mysql:8.4`、`php 8.5 + mysql:8.4`、`php 8.4 + mariadb:11`、`php 8.5 + mariadb:11`，`fail-fast: false`，无 `continue-on-error`。`load-matrix` 仍为 `workflow_dispatch` 触发，1W/100、2W/200、4W/500、8W/1000。

门禁步骤：gitleaks → `bin/secret-scan.sh` → PHP `php -l` → JS `node --check` → `composer install` → PHPStan level 5 → `bash bin/test.sh` → 迁移状态与可重复执行 → `bin/doctor.php` → 两条凭据拒绝 `git grep`。本轮新增测试均已接入 `tests/run.php`，因此自动进入全部四个矩阵。

## 2. 本地实测与限制

| 项 | 本地结果 |
| --- | --- |
| PHP 8.4 + MariaDB 11.8.9 | 247/247 通过；PHPStan 0 错误；Doctor 0 阻断；迁移状态正常且可重复执行 |
| PHP 8.5 | BLOCKED（本地不可用） |
| MySQL 8.4 | BLOCKED（本地不可用） |
| GitHub Actions 实跑 | NOT_RUN（本环境无 GitHub 凭据；v2.1.4 曾有成功记录，但不代表 v2.1.5） |

## 3. 放行要求

发布前必须由维护者触发 CI `push`/`workflow_dispatch`，确认四矩阵全绿且 load-matrix 不变量全 0；任一失败即 NO-GO。不得将 v2.1.4 的 CI 记录当作 v2.1.5 证据。

---

## CI 实跑回填（2026-11-29）

GitHub Actions `CI` 运行 `46250803965`（push 事件，head commit `9d76929b6e4560841c98f21344b8642a7a2aae57`），`conclusion=success`。Job 结论：

- `tests (8.4, mysql:8.4)` — success
- `tests (8.5, mysql:8.4)` — success
- `tests (8.4, mariadb:11)` — success
- `tests (8.5, mariadb:11)` — success
- `load-matrix` — skipped（该 job 仅在 `workflow_dispatch` 触发，属容量验证，非四矩阵门禁）

每个 `tests` job 均执行 gitleaks、`bin/secret-scan.sh`、PHP/JS 语法检查、PHPStan level 5、247 项集成测试、迁移状态与可重复执行、Doctor，全部通过。四矩阵门禁已完成；`load-matrix` 容量验证待发布窗口以 `workflow_dispatch` 触发。
