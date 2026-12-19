# 26 · 最终 HEAD SHA 专属 CI 核验报告

- 执行时间：2026-12-19（+08:00）
- 授权依据：负责人 2026-12-19 授权（最终 SHA CI 补充核验，含本地归档提交）
- 执行工具：OpenCode（`git`、`gh` 只读核验 + 授权 `workflow_dispatch`）

---

## 1. 当前最终 HEAD 与前置核验

| 项 | 值 |
|---|---|
| 分支 | `audit/v3.2.0-release-readiness` |
| 本地 HEAD | `06d688c5332f28b6d5e6afe167db66081f756700` |
| 远程验收分支 HEAD | `06d688c5332f28b6d5e6afe167db66081f756700`（= 本地） |
| `origin/main` | `64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`（未变更） |
| 工作区 | clean |
| `git diff --stat 6e27f6e..06d688c` | `docs/releases/v3.2.0/25_FINAL_SHA_REMOTE_CI_REPORT.md` +124（仅 1 文件，A） |
| 业务代码/配置/迁移/依赖/测试变更 | **无** |

> **CI 对应关系**：本报告记录的是**提交本报告之前**的 HEAD `06d688c` 的 CI 结果（Run `50470162022`）。本报告写入后会形成新的纯文档提交（`docs/releases/v3.2.0/26_FINAL_HEAD_CI_VERIFICATION.md`），HEAD 再次前进；按任务书 §5，不循环追求每份 CI 报告自身有专属 CI。`06d688c` 与被证明的代码状态相同（差异仅 25 号报告）。

## 2. CI Run（Run `50470162022`）

- Run URL：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/50470162022
- Workflow：`CI`（`.github/workflows/ci.yml`）；事件：`workflow_dispatch`；参数：`profile=full`
- Commit SHA：`06d688c5332f28b6d5e6afe167db66081f756700`（与当前 HEAD 一致）
- 开始/结束：2026-12-19T09:21:00Z → 2026-12-19T09:53:33Z；顶层结论：`failure`（仅 `release_gate` exit 2）
- **不继承**上一轮 `50466663545` @ `6e27f6e` 的结果。

### 2.1 全部 Job 状态（7 个：6 success / 1 failure / 0 skipped）

| Job | 结果 | 开始(UTC) | 结束(UTC) |
|---|---|---|---|
| `tests (8.4, mariadb:11, php84-mariadb11)` | **success** | 09:21:08 | 09:25:47 |
| `tests (8.5, mariadb:11, php85-mariadb11)` | **success** | 09:21:08 | 09:25:51 |
| `tests (8.5, mysql:8.4, php85-mysql84)` | **success** | 09:21:09 | 09:26:08 |
| `tests (8.4, mysql:8.4, php84-mysql84)` | **success** | 09:21:16 | 09:25:40 |
| `load-matrix (8.5, mariadb:11)` | **success** | 09:21:08 | 09:52:19 |
| `load-matrix (8.4, mysql:8.4)` | **success** | 09:21:08 | 09:52:54 |
| `release_gate` | **failure**（exit 2 = CONDITIONAL_GO） | 09:53:01 | 09:53:32 |

### 2.2 四组测试矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11，全部 success）

每组包含：gitleaks 密钥扫描、本地密钥模式扫描、PHP 语法、小程序 JS 语法、PHPStan level 5、全量集成套件（fresh DB + migrations + security tests）、迁移状态、重复迁移、doctor（生产式上传上限）、无凭据扫描、matrix evidence 上传（以 `php84-mysql84` 实测步骤为准）。

- 备份恢复演练步骤 `Isolated backup and restore drill (real CI evidence, one matrix)`：在 `tests (8.4, mysql:8.4, php84-mysql84)` 为 **success**；其余 3 个测试矩阵该步骤 `skipped`（按工作流“one matrix”设计，非失败，已逐 job 经 `gh api .../jobs` 核实）。

### 2.3 两组负载矩阵（全部 success）

- `load-matrix (8.4, mysql:8.4)`：1/2/4/8 worker × 100/200/500/1000 任务 + 30 分钟含 Worker 崩溃注入长跑，全 success。
- `load-matrix (8.5, mariadb:11)`：同上，全 success。

### 2.4 `release_gate` 完整结果

```
发布门禁：CONDITIONAL_GO（code=PASS, capacity=PASS, ci=PASS, restore=PASS,
          production_ready=false, release_authorized=false），报告：storage/logs/v218/release-gate.json
##[error]Process completed with exit code 2.
```

- 技术阻断项（version_identity / source_identity / release_sha_binding / clean_worktree / migration_status / four_matrix_ci / capacity_long_running / worker_crash_recovery / backup_restore）：全 **PASS**。
- `change_request / production_window / drill_evidence / production_preflight`：**NOT_VERIFIED**（未提供、未伪造；未修改门禁规则）。
- **未把 `CONDITIONAL_GO` 写成 `GO`，`production_ready` 保持 `false`。**

### 2.5 所有 skipped 项及原因

| Job | skipped 步骤 | 原因 |
|---|---|---|
| `tests (8.4, mariadb:11, php84-mariadb11)` | `Isolated backup and restore drill (real CI evidence, one matrix)` | 按设计只在一个矩阵执行，实际在 `php84-mysql84` 执行且 success |
| `tests (8.5, mariadb:11, php85-mariadb11)` | 同上 | 同上 |
| `tests (8.5, mysql:8.4, php85-mysql84)` | 同上 | 同上 |
| `release_gate` | `Gate lint (PR)` | 仅 PR 事件执行，`workflow_dispatch` 下跳过，非失败 |

Job 级 skipped：0。

## 3. 结果判定

- 所有技术矩阵（4 tests + 2 load-matrix + 静态分析 + 迁移 + doctor + 备份恢复演练）**全部通过**；
- 唯一 failure 为 `release_gate` 的 `CONDITIONAL_GO`（exit 2），原因是 4 项发布授权证据 `NOT_VERIFIED`，**属于授权证据问题，不是业务代码、工作流配置或环境失败**；
- 未自动修改门禁规则，未扩大为其他版本开发。

## 4. G1–G5 更新状态

| 门禁 | 状态 | 说明 |
|---|---|---|
| G1 真实 v3.1.0 快照升级/回滚 | **BLOCKED** | 仍缺真实脱敏快照 |
| G2 最终 SHA 远程 CI | **PASS** | 当前 HEAD `06d688c` 专属 Run `50470162022`：4 测试矩阵 + 2 负载矩阵 + PHPStan + 迁移/doctor + 备份恢复演练全 success；无代码/配置/环境失败；`release_gate` 仅授权证据 NOT_VERIFIED 导致 exit 2 |
| G3 生产规模性能灾备 | CONDITIONAL PASS | 仅本地合成规模（无生产等价环境/L1–L5） |
| G4 真实云对象存储 | BLOCKED | 无真实云凭据/桶 |
| G5 生产等价 E2E 与告警 | BLOCKED | 无生产等价主机/告警通道 |

## 5. 最终技术验收结论

- **技术验收：PASS**（最终 SHA `06d688c` 专属 CI 全技术矩阵通过；本次变更仅文档；无新增 P0/P1）。
- **生产发布：仍 BLOCKED**（G1/G4/G5 未通过；`release_gate` 为 `CONDITIONAL_GO`，`production_ready=false`、`release_authorized=false`）。
- 未合并 main、未创建 v3.2.0 Tag、未创建 GitHub Release、未部署生产、未操作生产数据库或对象存储。
- 本报告作为独立文档提交（纯文档，仅 `docs/releases/v3.2.0/26_FINAL_HEAD_CI_VERIFICATION.md`）；提交后 HEAD 前进，属预期，不视为对 26 号报告的 CI 缺口。
