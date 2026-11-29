# v2.1.4 Phase 0 · 基线与差异审查报告

## 1. 仓库状态（执行前实测）

| 项目 | 实测值 |
|---|---|
| 当前分支 | `main` |
| 本地 HEAD | `518b5831d767eec423f389b55daaba25881ae3c7` |
| `origin/main` HEAD | `518b5831d767eec423f389b55daaba25881ae3c7`（fetch 后比对 `0 0`） |
| v2.1.3 核心功能提交 | `370c1efdfcae3084bcc50565555d7a82461bc713`（在 `main` 历史中） |
| v2.1.3 Tag | `v2.1.3` → tag object `2ea222d174ef04014a858f26e10df8ddb1323055` → commit `518b5831...` |
| 工作区 | 干净（无未提交改动） |
| 未合并分支 | 无（`git branch -a --no-merged` 为空） |
| 版本号 | `app/bootstrap.php: APP_VERSION = v2.1.3`；`config/config.php: app.version = v2.1.3`；`README.md` 标题 v2.1.3 |
| 基线测试 | `DB_NAME=jidian_test bash bin/test.sh` → EXIT=0，通过 194，失败 0（日志 `storage/logs/v214/baseline-tests.log`） |
| 迁移状态 | `jidian_test.schema_migrations` 共 39 行，最高版本 `20261129_001_workflow_status_history`，无 failed（快照 `storage/logs/v214/baseline-migrations.txt`） |

`370c1efd..518b5831` 仅有 3 个提交后回填的文档差异（CI/验收/已知限制），无代码或数据库变更，不存在需要分析的新增功能提交。

## 2. 任务书路径 → 真实仓库路径映射

| 任务书路径 | 仓库真实路径 | 结论 |
|---|---|---|
| `app/Services/AiClientFactory.php` | `app/Services/Ai/AiClientFactory.php` | 已定位，不重复创建 |
| `app/Services/ProcessingClient.php` | `app/Services/Ai/ProcessingClient.php` | 已定位，不重复创建 |
| `app/Services/OpenAiClient.php` | `app/Services/Ai/OpenAiClient.php` | 已定位，不重复创建 |
| `bin/worker.php` | `bin/ai-workflow-worker.php`（另有旧 `bin/ai-worker.php`） | 已定位，不重复创建 |
| `app/Services/AiWorkflowService.php` | 同路径 | 已定位 |
| `app/Controllers/AiWorkshopController.php` | 同路径 | 已定位 |
| `bin/restore-drill.php` / `config/config.php` / `tests/concurrency/` / `docs/development/v2.1.3/` | 同路径 | 已定位 |

## 3. 已核实基线能力（逐项确认真实代码，不重复开发）

| 能力 | 真实文件/函数 | 证据 |
|---|---|---|
| 工作流领取 | `AiWorkflowService::claimOneById()`（L224）、`claimStrict()`（L167） | FOR UPDATE + CAS + lock_version + `lease_until`；测试 `tests/concurrency/web-claim-single.php` |
| Worker fencing | `owns()`（L376）、`heartbeat()`（L361）、`lock_version` CAS | `process()` 入口与提交前双重校验；`workflow-step-crash-recovery.php` |
| 步骤状态机 | `STEP_TRANSITIONS`（L35）、`applyStepTransition()`（L301） | 校验 from/to、CAS 影响行数、写 `ai_workflow_step_transitions`；`workflow-step-transition.php` |
| 状态历史 | `recordStepTransition()`（L894）、`recordWorkflowStatusTransition()`（L923） | 与业务状态同事务；迁移 `20261128_006`、`20261129_001` |
| 任务取消 | `cancel()`（L815） | 行锁 + CAS + 角色权限 + fencing 递增；`workflow-step-transition.php` |
| 租约恢复 | `recoverExpired()`（L387） | CAS + 指数退避 + `cancelOpenSteps()`；`workflow-step-crash-recovery.php` |
| 一致性核对 | `reconcileWorkflowStatus()`（L992） | 只读；已检测 `multiple_active_steps` 等 10 类异常 |
| 备份加密/恢复 | `bin/backup.php`、`bin/restore-drill.php`、`bin/restore-check.php` | v2.1.3 已有 AES-256-GCM + 隔离演练，本轮复用 |
| 告警 | `AlertDispatcher` + `LogChannel`/`WebhookChannel` | `tests/monitoring/alert-closure.php`，本轮只验证不重写 |
| Web 单任务领取 | `AiWorkshopController` + `claimOneById()` | 6/6 测试通过 |
| 文件巡检 | `bin/file-integrity-check.php` | 只读执行，禁止自动清理 |

## 4. 已核实缺口（本轮实际需要修改的文件）

| 编号 | 缺口 | 代码位置 | 严重度 |
|---|---|---|---|
| G-01 | 步骤终态批量提交：`process()` 先把每个步骤置为 processing，却在循环结束后统一写 completed/awaiting_review；一次执行中可出现多个 processing 步骤，崩溃后无法反映最后成功位置 | `AiWorkflowService::process()` L592–L707 | P0 |
| G-02 | 状态机被绕过：`resetStaleProcessingSteps()` L278、`cancel()` L875、`cancelOpenSteps()` L966、`reviewStep()` L1139、`process()` 异常路径 L770 直接 `Db::update('ai_workflow_steps')`，各自复制 CAS/历史逻辑 | 同上 | P0 |
| G-03 | 无 `assertSingleActiveStep()`：缺统一的单活动步骤、顺序、awaiting_review 冲突校验与审计 | 全文件 | P0 |
| G-04 | 步骤级提交未校验 `execution_id`：提交时只校验工作流 lock_version，旧执行可能覆盖同一步骤的新结果 | `process()` L653–L689 | P0 |
| G-05 | Provider 超时不统一：`AiClientFactory` 仅传单一 `ai.timeout`；`OpenAiClient` 用 `file_get_contents` 的 socket timeout，无独立连接/TLS/读取/总超时；`ProcessingClient` 硬编码 `CURLOPT_CONNECTTIMEOUT=10` | `Ai/*.php`、`config/config.php` | P1 |
| G-06 | 异常分类部分正确但重试路径可能重复收费：需在文档与测试中明确幂等边界，禁止盲目重试 | `process()` catch L733–L812 | P1 |
| G-07 | v2.1.3 验收报告证据不一致：报告写"发布提交 SHA 370c1efd；Tag v2.1.3"，但 tag 实际指向 `518b5831`；CI Run `46223786003` 的 head_sha 为 `370c1efd`（Run 真实存在且 success，已用 GitHub API 核验）。本轮报告中纠正口径，不改写历史提交 | `docs/development/v2.1.3/13_RELEASE_ACCEPTANCE_REPORT.md` | P2 |
| G-08 | 无 8 Worker / 1000 任务真实并发测试；现有并发测试仅覆盖单步竞争与领取 | `tests/concurrency/` | P1 |

## 5. 数据库结构（基线）

- `ai_workflows.status`：`queued|processing|completed|failed|cancelled`（**无** `awaiting_review`；现有业务中人工审核停留在步骤级，工作流终态仍为 `completed`，属既有约定，本轮不删除、不改枚举）。
- `ai_workflow_steps.status`（迁移 `20261128_006` 后）：`queued|processing|completed|failed|skipped|cancelled|awaiting_review|approved|rejected`；含 `step_attempt`、`execution_id CHAR(32)`、`step_error_code`、`step_updated_at`。
- 索引：`uq_ai_workflow_step (workflow_id, step_no)`；历史表索引 `(workflow_id,id)` / `(step_id,id)` / `(to_status,created_at)`。
- 结论：单活动步骤由行锁 + CAS + 事务保证；步骤数有限，现有 `(workflow_id, step_no)` 唯一索引已覆盖查询路径，**本轮不新增空迁移、不重建表**。

## 6. 本轮实际需要修改的文件（计划）

1. `app/Services/AiWorkflowService.php`（G-01~G-04，统一入口 + 步骤级事务 + assertSingleActiveStep）
2. `config/config.php`（G-05 超时配置）
3. `app/Services/Ai/AiClientFactory.php`、`app/Services/Ai/OpenAiClient.php`、`app/Services/Ai/ProcessingClient.php`（G-05 超时与异常分类）
4. `app/bootstrap.php`、`config/config.php`、`README.md`、`composer.json`、`SECURITY.md`（Phase 12 版本号）
5. `tests/concurrency/` 与 `tests/integration/` 新增测试，`tests/run.php` 引入（G-08）
6. `.github/workflows/ci.yml`（分层并发门禁，不降低现有门禁）
7. `docs/development/v2.1.4/`（21 份交付文档）

## 7. 环境能力与限制（实测）

- 本机：PHP 8.4.28、MariaDB 11.8.9（root 可连）、`pdo_mysql` / `pcntl` 可用；**未安装 PHP curl 扩展**（`function_exists('curl_init') === false`），因此 `ProcessingClient` 的 curl 路径只能由 CI 矩阵验证，本地相关项标记 BLOCKED；`OpenAiClient` 将改用 stream socket 实现以便本地 Mock 验证。
- MySQL 8.4、PHP 8.5 本机不可用，仅 CI 矩阵覆盖；本机无法执行对应版本实测，报告按 BLOCKED/NOT_RUN 如实记录。
- GitHub Actions 远端 Run 需推送后产生，本阶段无本轮 Run ID。
