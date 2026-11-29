# 云叙台 v2.1.5 — 基线与范围报告（01）

生成时间：2026-11-29
执行环境：OpenCode / PHP 8.4.28 / MariaDB 11.8.9
仓库：`/mnt/data/project/jidian`

---

## 1. 基线实测结果

以下结果均来自本轮实际执行的命令，非引用历史报告。

| 检查项 | 实测值 |
| --- | --- |
| 当前分支 | `main` |
| 工作区状态 | 干净（`git status --short` 无输出） |
| HEAD | `ea95589d11287c02dcea5903359b33ba29477b07` |
| `git describe --tags --always` | `v2.1.4` |
| `git diff v2.1.4..HEAD --stat` | 空（基线之后无新增提交） |
| 基线 Tag | `v2.1.4` |
| 核心功能提交 | `a42f940e427a148c90526a705e5d3dc8237dc981` |
| v2.1.4 Tag 说明 | `GO (CI 46229043623 / 46229587647, load 46229280301)` |

**结论：** 当前 `main` 与任务书基线完全一致，不存在需要识别或归并的基线后新增代码；以当前 HEAD 作为 v2.1.5 真实改造基线。未执行任何回退、覆盖或改写历史操作。

现有 Tag 清单：`v1.0.0`、`v2.0.0`、`v2.0.0-rc1`、`v2.0.1`、`v2.1.0`、`v2.1.1`、`v2.1.2`、`v2.1.3`、`v2.1.4`。本轮不移动、不覆盖、不删除任何既有 Tag。

---

## 2. 项目形态与质量门禁实测

本仓库为**无框架 PHP 项目**，不存在以下通常假设的设施（已实测确认，禁止臆造脚本）：

- 无 `phpunit.xml`、无 `vendor/bin/phpunit`
- 无 `package.json`，无 npm scripts
- `composer.json` 仅 `require-dev: phpstan/phpstan ^2.0`，无 `scripts` 段

实际测试入口为自定义 PHP 测试框架：

- 驱动脚本：`bash bin/test.sh`
- 测试总线：`tests/run.php`（约 4583 行）
- 支撑库：`tests/Support/Harness.php`
- 执行流程：校验 `TEST_DB` 前缀必须为 `jidian_test` → `php bin/install.php --fresh --demo` → `php bin/migrate-v2.php` 连续两次 → 启动 `php -S 127.0.0.1:8110 -t public` → `BASE_URL=... php tests/run.php`

新增测试必须通过向 `tests/run.php` 末尾附近追加 `require __DIR__ . '/...';` 接入，**不得**新建并声称已接入的测试入口。

### 2.1 基线测试结果（实际执行）

```
命令：cd /mnt/data/project/jidian && bash bin/test.sh > storage/logs/v215_baseline_tests.log 2>&1
退出码：EXIT=0
结果：通过：215，失败：0
日志：storage/logs/v215_baseline_tests.log
```

基线测试包含 Provider 成功/非法 JSON/空响应/429/500/503/401/读取超时/总超时/网络失败分类、密钥脱敏、重试分类、并发领取、fencing token、状态转换竞争、告警触发/去重/恢复/重试/敏感字段过滤等既有能力。

### 2.2 CI 实测结构

唯一工作流 `.github/workflows/ci.yml`（187 行），包含：

- `tests` 任务：四矩阵 `php 8.4 + mysql:8.4`、`php 8.5 + mysql:8.4`、`php 8.4 + mariadb:11`、`php 8.5 + mariadb:11`；`fail-fast: false`，无 `continue-on-error`
- `load-matrix` 任务：仅 `workflow_dispatch` 触发；`8.4/mysql` 与 `8.5/mariadb`；1W/100、2W/200、4W/500、8W/1000

质量门禁步骤：gitleaks → `bin/secret-scan.sh` → PHP 全量 `php -l` → JS 全量 `node --check` → `composer install` → PHPStan（level 5 + baseline）→ `bash bin/test.sh` → 迁移状态与可重复执行 → `bin/doctor.php` → 两条 `git grep` 凭据拒绝规则。

---

## 3. 环境能力边界（实测）

| 项目 | 本地可用性 | 处理方式 |
| --- | --- | --- |
| PHP 8.4.28 | 可用 | 本地实测 |
| PHP 8.5 | 不可用 | CI-only，本地标记 BLOCKED，不伪造结果 |
| MariaDB 11.8.9 | 可用 | 本地实测 |
| MySQL 8.4 | 不可用 | CI-only，本地标记 BLOCKED，不伪造结果 |
| `curl` 扩展 | 本地不可用 | `OpenAiClient` 使用 stream socket，本地可测；`WebhookChannel` 使用 curl，本地不可测，须以本地模拟 HTTP + 条件测试覆盖，CI 验证 |
| 生产环境 | 不可访问 | 生产 Webhook、生产恢复演练、生产容量验证均 NOT_RUN，列入 CONDITIONAL GO 说明，不伪造 |

---

## 4. 现有实现清单与分类（初步）

以下能力在 v2.1.4 已实现且基线测试通过，本轮**禁止重复开发**：

- `STEP_TRANSITIONS`、`applyStepTransition()`、`startStep()`、`commitStepResult()`、`assertSingleActiveStep()`
- `execution_id` 执行身份校验、`lock_version` Worker fencing
- `advanceWorkflow()`、`resetStaleProcessingSteps()`、`cancel()`、`claimOneById()`
- 并发测试矩阵（含 crash recovery、race matrix、load matrix）
- `restore-drill` 恢复工具与 AES-256-GCM 备份
- `AlertDispatcher`、`LogChannel`、`WebhookChannel` 基础设施
- `OpenAiClient` 的 stream socket 连接、读取超时、总预算、Content-Length/chunked 解析、分类异常
- `ProcessingClient` 的 curl 超时参数
- 文件只读完整性检查 `bin/file-integrity-check.php`

详细分类（NEW / ALREADY_FIXED / PARTIAL / BLOCKED / NOT_APPLICABLE）见后续各专项报告与 `00_V215_MASTER_ACCEPTANCE_REPORT.md`。

---

## 5. 本轮范围与禁区

### 5.1 五个专项

1. **Provider 通信安全（P0）**：请求前统一 deadline、全路径 8 MiB 限制、HTTP 解析加固、TLS 默认安全、错误分类与脱敏。
2. **Provider 重试治理（P0）**：区分建连/429/5xx/结果不确定，禁止重复收费，调用审计，配置闭环。
3. **工作流终态与迁移安全（P1）**：消除生产环境兼容静默放行，Doctor 阻断，只读一致性检查。
4. **文件资产治理（P0）**：重新扫描、只读分类 A–H、流式 SHA-256、默认关闭的隔离与人工审批、禁止自动永久删除、访问越权检查。
5. **生产告警闭环（P1）**：Webhook 真实送达测试、故障注入、去重与恢复通知、Doctor 巡检、恢复演练证据。

### 5.2 明确禁区

- 不重复实现已有状态机、通道、恢复工具。
- 不删除、不跳过、不弱化既有测试。
- 不降低 PHPStan 等级，不关闭 Secret Scan / Gitleaks。
- 不虚构 Webhook 送达、文件哈希、数据库恢复、生产环境结果。
- 不将 411 个历史孤儿文件数量当作当前真实数量（必须重新扫描）。
- 不自动删除任何未经审批的用户文件。
- 不对结果不确定的收费请求盲目重试。
- 不修改或删除既有 Tag。

---

## 6. 待修复问题（侦察中，后续报告细化）

| 专项 | 初步结论 | 依据 |
| --- | --- | --- |
| Provider 总超时 | PARTIAL：现有总预算在连接建立后计算，DNS/TCP/TLS 未纳入统一 deadline | v2.1.4 已知限制 + 代码审查 |
| HTTP 响应体限制 | PARTIAL：需核实 Content-Length / chunked / connection-close / EOF 是否共用同一累计上限 | 代码审查中 |
| Provider 重试 | PARTIAL：需核实 `AI_PROVIDER_MAX_RETRIES` / `AI_PROVIDER_RETRY_BASE_DELAY_SECONDS` 是否真正参与执行，以及不确定结果处理 | 代码审查中 |
| 工作流兼容放行 | PARTIAL：`isStepTerminalStateValid()` 中历史表缺失时 `return true` 的生产策略需收紧 | 任务书与 v2.1.4 文档 |
| 文件资产 | NEW：需要重新扫描、A–H 分类、隔离/审批最小流程；411 为历史值不可信 | v2.1.4 已知限制 |
| Webhook E2E | NEW：现有测试仅覆盖 Log Channel；无 Webhook 测试、无 Retry-After、`.env.example` 未列出 `ALERT_*` | 告警代码审查 |

---

## 7. 阶段状态

- 阶段 0（基线审查）：**完成**，基线一致，测试 215/215 通过。
- 阶段 1–7：待各专项侦察结论落地后执行。
