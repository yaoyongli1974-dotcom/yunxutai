# v2.1.7 CI 四矩阵证据（04）

更新时间：2026-11-30（Asia/Shanghai）
分析对象：`.github/workflows/ci.yml`、`bin/ci-evidence.php`、`bin/release-gate.php`、`app/Release/ReleaseIdentity.php`

## 1. 现有 CI 审查结论

原有四矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）已存在且正常编排：服务定义、健康检查、迁移、集成测试、Doctor、安全扫描、Artifact 上传和Job 依赖均保留，本轮未缩小矩阵、未改变测试流程，只改造证据生成与门禁校验。

原证据缺陷：证据文件名按 `strategy.job-index` 命名，无法唯一识别矩阵；缺少 `schema_version`、`target_version`、`git_commit`、`github.repository/workflow/run_id/run_attempt/job_id`、`skipped`、`migration`/`doctor` 结果；门禁用 `glob evidence-tests-*.json` 放宽校验且无 `failed/passed/skipped` 语义校验；`release_gate` 未传 `--expect-version`；上传的恢复报告指向不存在的 v216 路径。

## 2. 本轮改造

`bin/ci-evidence.php`：

- 新增 `schema_version=1`、`target_version`、`generated_at`；
- `git_commit` 由 `proc_open(git -C BASE rev-parse HEAD)` 真实读取，失败时回退 `GITHUB_SHA` 并标记 `git_commit_source`，`--sha` 仅兼容、不作为权威；
- 新增 `github` 身份对象（run_id/run_attempt/job_id/repository/workflow/ref/sha）；
- 新增 `matrix.evidence_name`、`integration.skipped`、`required_markers`/`required_markers_ok`、`migration`/`doctor` 状态、`status`、`limitations`；
- `PASS` 条件：passed>0、failed=0、skipped=0、必需标记齐全、migration/doctor exit 0、身份字段非空；FAIL 仍写 JSON 并以退出码 1 失败 Job。

`.github/workflows/ci.yml`：

- 四矩阵分别指定 `evidence_name`：`php84-mysql84`、`php85-mysql84`、`php84-mariadb11`、`php85-mariadb11`；
- 证据与 Artifact 名称包含 `evidence_name` 与 `run_id`；
- Migration/Doctor 步骤输出 exit code 并传入证据生成；
- `release_gate` Job 显式核验四份文件存在且 `run_id`/`git_commit`/`evidence_name`/`status` 一致，调用门禁时传入 `--expect-version=v2.1.7 --expected-run-id --expected-sha`，JSON 输出 `storage/logs/v217/release-gate.json` 并上传；
- 新增单矩阵隔离恢复演练步骤（`php84-mysql84`），真实执行备份与恢复，报告作为 `restore-drill-ci-report.json` 上传；恢复报告路径从 v216 改为 v217。

## 3. 门禁校验（已实现且单元测试通过）

`ReleaseIdentity::validateFourMatrix()` 校验：四份证据存在且可解析、schema 受支持、目标版本正确、SHA 与当前发布源码一致且四份完全一致、四个矩阵组合齐全无重复、`integration.failed=0` 且 `passed>0`、`skipped` 已记录且必需标记为 0、migration/doctor 通过、Run ID/Job ID 存在且一致、仓库与 workflow 一致、分支正确、新鲜度（可配置阈值，默认 24h）达标、`status=PASS`。无当前 Run ID（`GITHUB_RUN_ID` 或 `--expected-run-id`）时直接 `NOT_VERIFIED`，拒绝把本机历史文件当作本次证据。

`tests/integration/v217-release-evidence.php` 使用独立临时目录验证：全部通过 PASS；缺证据、重复矩阵、损坏 JSON、不同 SHA、不同 Run、缺 Run ID/Job ID、数据库镜像或 PHP 版本错误、过期证据、历史证据混入、必需测试 skipped 均 FAIL。所有测试实际执行通过。

## 4. 未验证 / 局限

- 本环境无 GitHub Actions Runner、无 `GITHUB_RUN_ID`/Run 凭据；四矩阵未在真实 CI 运行，故本地发布门禁 `four_matrix_ci=NOT_VERIFIED`，不得据此伪造 PASS。
- 证据新鲜度阈值默认 24 小时，可通过 `--evidence-max-age-hours` 配置并记录在报告中；真实 CI Run 需确认阈值与运行时区一致。
- 同一 workflow 的四个 Job 证据归属同一 Run ID 与 SHA；如未来拆分 workflow，必须补充统一发布候选标识，当前实现未覆盖拆分场景。
