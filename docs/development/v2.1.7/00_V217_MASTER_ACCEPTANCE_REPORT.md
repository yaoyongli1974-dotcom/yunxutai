# 云叙台 v2.1.7 主验收报告（00）

执行时间：2026-11-30（Asia/Shanghai）
基线提交：`128e0138d20136631e3a8b87a209df79cf0f972e`（`git fetch origin main` 后与 HEAD 一致，无新增提交）
最终候选提交：`784ebe15d291220996b27fb8bf0ed3d316b00104`
本地环境：PHP 8.4.28、MariaDB 11.8.9-MariaDB-0+deb13u1、隔离库 `jidian_test` / `jidian_restore_drill_v217r3`、Demo/Mock Provider。无 PHP 8.5、无 MySQL 8.4、无 GitHub Runner 凭据。

## 1. 最终结论

| 字段 | 结论 | 依据 |
|---|---|---|
| `verdict` | **NO_GO** | 四矩阵证据无真实 CI Run；文档尚未提交导致 `clean_worktree=FAIL`；生产窗口未执行 |
| `code_quality` | FAIL | 仅因文档未提交使 `clean_worktree=FAIL`；其余代码质量项均 PASS（见 06） |
| `capacity_validation` | PASS | 1802 秒 / 44 轮 / 1000 任务 × 8 Worker / 43,806 完成，见 03 |
| `ci_matrix_validation` | NOT_VERIFIED | 本机无 GitHub Run，拒绝读取历史证据，见 04 |
| `backup_restore` | PASS | 真实隔离恢复演练，五项验证为 true，RPO 2/86400、RTO 2/14400，见 05 |
| `production_ready` | false | 未取得生产/预发窗口确认，见 07 |

结论解释：代码、容量、恢复演练均已真实通过；缺少可验证的 CI 四矩阵证据属于必需证据缺失，因此不能降级为 `CONDITIONAL_GO`。若补齐真实 CI 证据、提交全部交付物并在干净工作区重跑门禁，且生产窗口仍未执行，则可进入 `CONDITIONAL_GO`；生产窗口确认完成后方可 `GO`。

## 2. 修改文件清单与原因

| 文件 | 修改原因 |
|---|---|
| `app/bootstrap.php` | `APP_VERSION` 由 v2.1.5 改为 v2.1.7（版本身份 A1） |
| `config/config.php` | 配置默认版本改为 v2.1.7，并注明环境变量覆盖由门禁强校验（A1） |
| `.env.example` | `APP_VERSION=v2.1.7`（A1） |
| `tests/run.php` | 页脚测试改为跟随 `config('app.version')`，避免升级后误报（A1） |
| `app/Release/ReleaseIdentity.php`（新增） | 版本/Git/四矩阵/恢复/容量/分层判定的可测试内核（A3、C3、D4、E） |
| `app/Release/WorkerCrashInjection.php`（新增） | 进程身份核对、SIGTERM 后退出确认、租约恢复取证（B1、B2） |
| `bin/release-gate.php` | 重写为 13 项分层检查、强制 `--expect-version`、结构化 JSON、三级判定（A2、E） |
| `tests/integration/v217-release-evidence.php`（新增） | 版本/矩阵/恢复/容量/判定/注入边界的隔离夹具测试（F） |
| `tests/concurrency/workflow-load-worker.php` | Worker 身份文件、round tag、租约回收调用、故障注入可观测 fixture（B1、B2） |
| `tests/concurrency/workflow-load-matrix.php` | Worker 注册表、本轮统计与不变量隔离、全局数据单列（B4、B5） |
| `tests/concurrency/workflow-long-running.php` | `--crash-injection=require|off`、最终 PASS 纳入注入/恢复、报告增强（B3、B5） |
| `bin/ci-evidence.php` | 证据 schema/版本/Git/GitHub 身份/跳过/迁移/Doctor 字段（C2） |
| `bin/restore-drill.php` | 报告加入目标版本、真实 SHA、五项验证标记与 RPO/RTO 依据（D1、D2） |
| `.github/workflows/ci.yml` | 四矩阵证据命名、身份绑定、门禁参数、隔离恢复演练步骤与 Artifact（C4、C5、D1） |
| `docs/development/v2.1.7/`（新增） | 本轮九份真实报告 |

## 3. 关键函数修改说明

- `ReleaseIdentity::validateVersion()`：三来源 + 运行时覆盖必须与显式目标一致，非法格式/空值 FAIL。
- `ReleaseIdentity::gitIdentity()`：真实 `git rev-parse HEAD`、分支、`status --porcelain`，40 位十六进制校验，失败返回 null 并使门禁 FAIL。
- `ReleaseIdentity::validateFourMatrix()`：四组合齐全、同 SHA/同 Run、身份字段、失败/跳过/迁移/Doctor/新鲜度校验；无 Run ID 直接 NOT_VERIFIED。
- `ReleaseIdentity::validateRestoreReport()`：五项验证标记、RPO/RTO 达标、SHA 与新鲜度。
- `ReleaseIdentity::validateLoadReport()`：时长、轮数、退出码、不变量、Git/版本、故障注入关键事实。
- `ReleaseIdentity::verdict()`：阻断组 FAIL/NOT_VERIFIED → NO_GO；核心通过且生产未确认 → CONDITIONAL_GO；全部通过 → GO。
- `WorkerCrashInjection::verifyIdentity()`：同时核对 PID、脚本绝对路径、轮次 tag、worker_id，失败不 kill。
- `WorkerCrashInjection::signalAndWait()`：`posix_kill(SIGTERM)` 后轮询 `/proc/<pid>/status` 与 `proc_get_status()` 确认退出，记录退出时间与状态。
- `WorkerCrashInjection::inspectLeaseRecovery()`：只调用既有 `recoverExpired()`，从审计、状态历史与终态取证。
- `workflow-load-matrix.php`：所有统计和不变量按本轮 `input_json` tag 过滤；`started_at` 使用真实脚本启动时间。

## 4. 数据库迁移

未新增数据库迁移。保留现有表结构、状态机与业务语义；租约恢复使用既有 `AiWorkflowService::recoverExpired()`，未直接修改数据库状态。

## 5. 版本身份检查

三个来源（bootstrap 常量、配置默认、`.env.example`）均为 `v2.1.7`；门禁实测：未传 `--expect-version` → `version_identity=FAIL`、`verdict=NO_GO`、退出码 1；传入 `v2.1.7` → PASS；运行时覆盖冲突、非法版本、来源不一致、Git SHA 不一致、脏工作区均通过隔离测试验证为 FAIL。详见 01。

## 6. Worker 故障注入与长时间容量

见 02、03。真实运行：1802 秒、44 轮、1000 任务 × 8 Worker、43,806 完成、0 失败、不变量全 0；第 2 轮 Worker PID 3352961 经身份核对后 SIGTERM，退出确认、租约到期、另一 Worker 接管、终态完成均有独立证据。

## 7. CI 四矩阵证据清单

目标文件（由 CI 生成，本机未生成，未伪造）：

- `evidence-tests-php84-mysql84.json`
- `evidence-tests-php85-mysql84.json`
- `evidence-tests-php84-mariadb11.json`
- `evidence-tests-php85-mariadb11.json`

工作流已实现生成、上传与门禁校验；本机 `four_matrix_ci=NOT_VERIFIED`。详见 04。

## 8. 备份恢复演练

见 05。报告 `storage/logs/v217/restore-report.json`：PASS，绑定候选 SHA，备份编号 `20261130-064904`，五项验证为 true，RPO 2/86400、RTO 2/14400。

## 9. 发布门禁 JSON

`storage/logs/v217/release-gate.json`（被 .gitignore 忽略，真实运行产物），退出码 1，逐项状态见 06。

## 10. 全部测试命令与实际退出码

| 命令 | 退出码 | 结果 |
|---|---|---|
| `git status --short` / `git branch --show-current` / `git rev-parse HEAD` / `git log -5 --oneline` | 0 | 基线确认 |
| `git fetch origin main` | 0 | 无新增提交 |
| `php -l app/bootstrap.php` / `config/config.php` / `bin/release-gate.php` 及全部改动文件 | 0 | 无语法错误 |
| `vendor/bin/phpstan analyse --no-progress` | 0 | `[OK] No errors` |
| `DB_DATABASE=jidian_test bash bin/test.sh` | 0 | 通过 313，失败 0 |
| `git diff --check` | 0 | 无空白错误 |
| `php bin/backup.php --keep=1` | 0 | 备份 20261130-064904 |
| `php bin/restore-drill.php --backup=... --database=jidian_restore_drill_v217r3 --restore-dir=...` | 0 | PASS |
| `php tests/concurrency/workflow-long-running.php --duration=1800 --tasks=1000 --workers=8 --tag=v217-final-r3 --crash-injection=require` | 0 | PASS，1802 秒，44 轮 |
| `php bin/release-gate.php --expect-version=v2.1.7 ...` | 1 | NO_GO（NO_GO 即退出码 1） |
| 未传 `--expect-version` 的门禁 | 1 | version_identity FAIL，NO_GO |

## 11. 缺陷清单

| 等级 | 问题 | 处理 |
|---|---|---|
| P1 | 版本来源残留 v2.1.5、目标版本可选 | 已修复并测试通过 |
| P1 | 容量不变量/统计混入整库历史数据、`started_at` 硬编码偏移 | 已修复；重跑 30 分钟 PASS |
| P1 | `killWorker()` 无进程退出证据、租约恢复未接入既有 API | 已修复；真实注入 PASS |
| P1 | 容量最终 PASS 未纳入故障注入/退出码 | 已修复；测试覆盖 |
| P1 | 四矩阵证据缺身份、可混用历史报告 | 已修复；集成测试覆盖；真实 CI 运行 NOT_VERIFIED |
| P1 | 恢复报告缺版本/SHA/验证标记 | 已修复；真实演练 PASS |
| P1 | 门禁二态且缺强校验 | 已修复为分层判定 + 结构化 JSON |
| 无 | P0 | 未发现数据丢失、安全漏洞或核心业务不可用 |
| P2/P3 | 非关键体验、排版、非必要重构 | 不纳入本轮，留待后续迭代 |

## 12. 未验证事项

PHP 8.5、MySQL 8.4、GitHub Actions 四矩阵真实 Run、Artifact 下载、真实生产 Provider 网络、生产窗口确认、SIGKILL/OOM、告警升级路径。全部在 08 与对应专项文档中标注 NOT_VERIFIED，未记为 PASS。
