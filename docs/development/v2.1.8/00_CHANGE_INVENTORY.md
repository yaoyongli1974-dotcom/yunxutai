# v2.1.8 修改清单与核心逻辑

> 分支：`fix/v2.1.8-release-reliability`；基线：`main` @ `784ebe15d291220996b27fb8bf0ed3d316b00104`。
> 本轮仅在 v2.1.7 之上增量加固，未重写既有发布门禁、版本身份校验与 CI 证据框架。

## 1. 修改文件与函数清单

| 文件 | 修改点（函数/常量/行为） |
| --- | --- |
| `app/Release/EvidenceReport.php`（新增） | `REQUIRED_FIELDS`、`newRoundId()`、`isUuid()`、`assertShape()`、`write()`：统一报告身份字段、UUID v4 轮次号、原子落盘与回读校验。 |
| `app/bootstrap.php`、`config/config.php`、`.env.example` | `APP_VERSION` 由 `v2.1.7` 提升为 `v2.1.8`（仅版本号，无判定逻辑改动）。 |
| `database/migrations/20261130_005_workload_round_id.php`（新增） | `ai_workflows.round_id CHAR(36)` + `idx_ai_workflow_round(round_id,status)`。 |
| `app/Services/AiWorkflowService.php` | `claimStrict(string $workerId, int $limit = 5, ?string $roundId = null)`：新增可选轮次约束，同时作用于 SELECT 与 CAS UPDATE；旧调用保持兼容。 |
| `tests/concurrency/workflow-load-matrix.php` | 新增 `--round-id`；每轮生成 UUID v4；所有统计查询改为 `round_id = ?`；目录 `storage/logs/v218/rounds/<uuid>/`；Worker 注册表校验 `round_id`；`report` 写入统一身份字段与 `failure_reasons`；预期崩溃 Worker 白名单环境变量。 |
| `tests/concurrency/workflow-load-worker.php` | 新增 `--round-id` 必填 UUID；身份文件与日志增加 `round_id`、`proc_starttime`、`boot_id`、`identity_nonce`；领取调用传入轮次约束。 |
| `tests/concurrency/workflow-long-running.php` | 输出目录 `storage/logs/v218/long-running-<tag>`；每轮生成独立 UUID 并贯穿 load/crash；`loadRoundReport()`、`runCrashInjection()` 传入 `roundId`；报告统一身份与失败原因；移除旧 v216/v217 输出标记。 |
| `app/Release/WorkerCrashInjection.php` | 新增 `procFingerprint()`、`leaseIsExpired()`、`inspectFinalInvariants()`；`verifyIdentity()` 校验 round_id、进程 starttime/boot_id、命令行 `--round-id`；`signalAndWait()` 发信号前二次核验身份并记录指纹/PID 复用；`inspectLeaseRecovery()` 强制实际过期观测与终态一致性检查。 |
| `app/Release/ReleaseIdentity.php` | `validateFourMatrix()` 增加 run_attempt、SHA 双向绑定、evidence_name/文件名一致、self_test 拒绝、失败原因非空拒绝、跨矩阵重复 attempt 拒绝；`validateLoadReport()` 增加逐轮 UUID 唯一性与报告轮次一致性、崩溃证据必要字段；`verdict()` 阻断列表增加 `release_sha_binding`。 |
| `bin/ci-evidence.php` | 仅允许 `GITHUB_ACTIONS=true`，`--self-test=1` 仅供单元测试；身份字段在真实模式只读环境变量；允许证据名白名单；必须包含 `[v2.1.8 专项测试]` 标记；统一经 `EvidenceReport::write()` 落盘；失败非零退出。 |
| `bin/release-gate.php` | 新增 `--expected-run-attempt`；默认证据/输出目录 `storage/logs/v218/...`；新增 `release_sha_binding` 检查；汇总写入统一字段、`no_tag_no_release=true`、`never_downgrade_to_pass=true`。 |
| `bin/restore-drill.php` | 报告补充 `branch`、`run_id`、`test_duration`、`failure_reasons`；成功/失败路径均填充。 |
| `.github/workflows/ci.yml` | 四矩阵证据目录统一为 `storage/logs/v218/ci`；checkout 保持触发分支（门禁分支身份与证据一致，HEAD 仍等于 `GITHUB_SHA`）；load 证据复制入 `ci-load-evidence`；门禁参数绑定 run_id / run_attempt / SHA / v2.1.8；产物 `release-gate-report-v218`。修复三个真实云端暴露的门禁阻断：恢复演练备份必须含 uploads（否则 `E_FILE_HASH`）、下载产物 `ci/ci/` 路径归位并断言四份齐全、gitleaks-run-id 同步归位。 |
| `tests/integration/v217-release-evidence.php` | 保留全部断言，硬编码版本改为 `APP_VERSION`；夹具补齐新增身份字段与崩溃终态证据；`verdict` 断言覆盖 `release_sha_binding`。 |
| `tests/integration/v218-release-reliability.php`（新增） | 9 项专项测试（UUID、报告结构、轮次隔离、并发隔离、身份负向、终态一致性、CI 本地拒绝、门禁三态、版本身份）。 |
| `tests/run.php` | 新增 `[v2.1.8 专项测试]` 标记并引入新测试文件；保留全部既有测试。 |

## 2. 核心逻辑说明

### 2.1 容量轮次身份不可碰撞
- 每轮由 `EvidenceReport::newRoundId()` 生成 UUID v4（122 位随机），直接进入任务表 `round_id` 精确匹配列。
- 停止使用 `input_json LIKE` 作为轮次判定；历史任务（`round_id IS NULL`）与相似标签即使文本相同也不会进入本轮统计。
- `claimStrict()` 在领取时即以 `round_id` 约束 SELECT/CAS，从根上阻止并发轮次互偷任务；Worker 注册表同样要求 `round_id` 一致。
- 全局统计保留作交叉核验，报告 `stats_explanation.scope` 明确写出本轮 UUID。

### 2.2 Worker 崩溃恢复真实性
- Worker 身份文件记录真实 PID、脚本路径、`round_id`、进程启动时间（`/proc/<pid>/stat` 字段 22）、`boot_id` 与随机 nonce。
- 注入器发信号前二次核验全部身份（含命令行 `--round-id`）；身份不确定即 FAIL 且绝不 `posix_kill`。
- 终止后 `/proc` 确认原进程退出；租约必须由 `leaseIsExpired()` 观测到真实过期后才允许 `recoverExpired()`；被其他 Worker 重新领取、终态唯一、无 stuck processing / 孤儿终态步骤均为 PASS 必要条件。
- PID 复用、进程身份不匹配、注册表损坏、提前退出、租约未过期、恢复失败、重复终态均为负向测试覆盖。

### 2.3 CI 四矩阵证据闭环
- 证据文件只能由 GitHub Actions 真实 Job 生成； repository / workflow / run_id / run_attempt / job / SHA / PHP / 数据库镜像均来自 `GITHUB_*` 环境变量，本地 CLI 覆盖仅在 `--self-test=1` 生效。
- 四矩阵必须同一 run_id、同一 SHA、同一 attempt；证据名与文件名、版本与目标版本、分支、`failure_reasons=[]` 全部强校验；夹具 `self_test=true` 直接拒绝。
- 证据目录旧版本混用已清除，统一为 `storage/logs/v218/ci`。

### 2.4 Release Gate 加固
- 保留原有判定框架，仅补充 `release_sha_binding` 阻断项、run_attempt 上下文、CONDITIONAL_GO 不得 production_ready、报告字段完整性与非零退出。
- 门禁只判定，不创建 Tag/Release，不修改生产数据（报告显式标注 `no_tag_no_release=true`）。

## 3. 数据库与并发一致性影响
- 新增 nullable 列与索引对既有数据零破坏；未带 `round_id` 的历史行不会被本轮查询命中。
- `claimStrict()` 新增参数可选，旧调用行为不变；新调用在 CAS UPDATE 中同时限定 `id` 与 `round_id`，避免跨轮次重复领取。
- 所有报告的 `round_id` 为 UUID，杜绝可读标签碰撞与历史数据混入；并发两轮实测互不污染（见 `01_LOCAL_VERIFICATION.md`）。
