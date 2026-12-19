# 25 · 最终 SHA 文档提交、验收分支推送与远程 CI 闭环报告

- 执行时间：2026-12-19（+08:00）
- 授权依据：负责人 2026-12-19 明确授权（文档提交、推送验收分支、对最终 SHA 触发完整 CI、CI 证据归档）；**未授予** main 合并、Tag、Release、生产部署授权。
- 执行工具：OpenCode（`git`、`gh` 只读核验与授权操作）

---

## 1. 结论

| 项 | 结果 |
|---|---|
| 文档提交 | `6e27f6e4fd7d97177b8b674686c49c54d06518c2`（纯文档，28 文件，+1937 行） |
| 推送 | `71c5a9c..6e27f6e` fast-forward，普通 push，exit 0 |
| 远程验收分支 SHA | `6e27f6e4fd7d97177b8b674686c49c54d06518c2`（= 本地 HEAD） |
| 远程 CI | Run **`50466663545`** @ `6e27f6e`，`workflow_dispatch`，`profile=full` |
| CI 测试/负载 Job | **6/7 success**：4 个 tests 矩阵 + 2 个 load-matrix 全部 success |
| `release_gate` | failure（**exit 2 = CONDITIONAL_GO**；技术项全部 PASS，仅 4 项发布授权证据未提供） |
| G1–G5 | G1 BLOCKED / G2 **CONDITIONAL PASS（当前 SHA 专属 CI 已取得）** / G3 CONDITIONAL PASS / G4 BLOCKED / G5 BLOCKED |
| 技术验收 | **PASS**（无新 P0/P1；本报告不改动任何业务代码） |
| 生产发布 | **仍 BLOCKED**（G1/G4/G5 未通过，`release_gate` 非 GO；未合并 main、未建 Tag、未建 Release、未部署） |

---

## 2. Git 前置核验（推送前）

| 项 | 值 |
|---|---|
| 原始 HEAD | `71c5a9cc25c7fe5938e5ece21e09184e98c17969`（与任务指定一致） |
| 推送前分支 | `audit/v3.2.0-release-readiness` |
| 推送前远程分支 | `71c5a9cc25c7fe5938e5ece21e09184e98c17969`（与本地一致） |
| `origin/main` | `64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`（未变更） |
| 工作区 | 仅 `docs/releases/v3.2.0/` 28 个未跟踪文件（25 MD + 3 evidence），无其它变更 |
| 证据完整 | 25 份 MD 全部 >200 B；2 个 JSON 合法；JSONL 每行合法；count=28 |
| 业务代码/配置/迁移/测试变更 | 无（`git diff --cached --name-only` 全部为 `docs/releases/v3.2.0/`） |

## 3. 提交与推送

```
$ git add docs/releases/v3.2.0
$ git diff --cached --check      → 无输出（通过）
$ git diff --cached --stat       → 28 files changed, 1937 insertions(+)
$ git commit -m "docs(release): v3.2.0 最终候选核验、证据审计与发布审批申请"
→ 6e27f6e4fd7d97177b8b674686c49c54d06518c2
$ git push origin audit/v3.2.0-release-readiness
→ 71c5a9c..6e27f6e  audit/v3.2.0-release-readiness -> audit/v3.2.0-release-readiness
$ git ls-remote origin refs/heads/audit/v3.2.0-release-readiness refs/heads/main
→ 6e27f6e4fd7d97177b8b674686c49c54d06518c2  refs/heads/audit/v3.2.0-release-readiness
→ 64df267ef13a9b5cf26ca84f98d7c2f8ef22f019  refs/heads/main
```

- 提交前后 HEAD：`71c5a9c` → `6e27f6e`；提交后工作区 clean。
- 提交文件列表（28）：`00_GIT_BASELINE.md` … `24_V3.2.0_RELEASE_APPROVAL_REQUEST.md`（25 份 MD）+ `evidence/alert-drill-20261219-result.json`、`evidence/alert-drill-20261219-webhook-sink.jsonl`、`evidence/integrity-perf-v320-4750-raw.json`。

## 4. 远程 CI（Run `50466663545`）

- Run URL：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/50466663545
- Workflow：`CI`（`.github/workflows/ci.yml`）；触发：`workflow_dispatch`；参数：`profile=full`（未填写 `release_tag` / `release_operator_confirm` / 任何生产证据）
- Commit SHA：`6e27f6e4fd7d97177b8b674686c49c54d06518c2`（= 当前最终 HEAD，**非继承旧 SHA**）
- 时间：2026-12-19T08:42:40Z → 2026-12-19T09:14:39Z；顶层结论：`failure`（仅 `release_gate` exit 2）

### 4.1 各 Job 结果

| Job | 结果 | 开始(UTC) | 结束(UTC) |
|---|---|---|---|
| `tests (8.4, mysql:8.4, php84-mysql84)` | **success** | 08:42:41 | 08:47:45 |
| `tests (8.5, mysql:8.4, php85-mysql84)` | **success** | 08:42:41 | 08:48:10 |
| `tests (8.4, mariadb:11, php84-mariadb11)` | **success** | 08:42:40 | 08:47:03 |
| `tests (8.5, mariadb:11, php85-mariadb11)` | **success** | 08:42:44 | 08:46:33 |
| `load-matrix (8.4, mysql:8.4)` | **success** | 08:42:41 | 09:13:56 |
| `load-matrix (8.5, mariadb:11)` | **success** | 08:42:40 | 09:13:36 |
| `release_gate` | **failure**（exit 2） | 09:14:04 | 09:14:39 |

共 7 个 Job：6 success / 1 failure / 0 skipped（Job 级）。

### 4.2 测试矩阵（4 组，均 success）

- PHP 8.4 + MySQL 8.4；PHP 8.5 + MySQL 8.4；PHP 8.4 + MariaDB 11；PHP 8.5 + MariaDB 11。
- 每组包含：gitleaks/本地密钥扫描、PHP 语法、小程序 JS 语法、PHPStan level 5、全量集成套件（fresh DB + migrations + security tests）、迁移状态、重复迁移、doctor（生产式上传上限）、无凭据扫描、matrix evidence 上传。
- 备份恢复演练步骤 `Isolated backup and restore drill (real CI evidence, one matrix)`：仅在 `php84-mysql84`（`tests (8.4, mysql:8.4)`）执行且 success；其余 3 个测试矩阵中该步骤为 `skipped`（按工作流“one matrix”设计，非失败，经 `gh api .../jobs` 逐 job 核实）。

### 4.3 负载矩阵（2 组，均 success）

- `load-matrix (8.4, mysql:8.4)`、`load-matrix (8.5, mariadb:11)`：1 worker/100、2 worker/200、4 worker/500、8 worker/1000 任务全部 success；`30-minute continuous run with worker-crash injection (full profile only)` success；证据已上传 artifact。
- 跳过项：无。

### 4.4 `release_gate`（唯一失败项）

```
发布门禁：CONDITIONAL_GO（code=PASS, capacity=PASS, ci=PASS, restore=PASS,
          production_ready=false, release_authorized=false）
##[error]发布门禁未取得 GO：发布授权未完成或缺少发布确认，按严格 GO 门禁阻断（exit 2）
```

- 9 项技术阻断（version_identity / source_identity / release_sha_binding / clean_worktree / migration_status / four_matrix_ci / capacity_long_running / worker_crash_recovery / backup_restore）**全部 PASS**。
- `change_request / production_window / drill_evidence / production_preflight` 保持 **NOT_VERIFIED**（本轮未提供、未伪造；未修改门禁规则）。
- 步骤级 skipped：`Gate lint (PR)`（仅 PR 事件执行，workflow_dispatch 下跳过，非失败）。

## 5. 工作区最终状态

- 写入本报告前：工作区 clean，HEAD `6e27f6e`，远程分支 = 本地 = `6e27f6e`。
- 本报告 `25_FINAL_SHA_REMOTE_CI_REPORT.md` 作为独立文档提交并推送（见 §7 提交记录），推送后 HEAD 将前进一个纯文档提交。

## 6. G1–G5 状态更新

| 门禁 | 状态 | 变化 |
|---|---|---|
| G1 真实 v3.1.0 快照升级/回滚 | **BLOCKED** | 不变（仍需真实脱敏快照） |
| G2 最终 SHA 远程 CI | **CONDITIONAL PASS** | **本轮更新**：当前 SHA `6e27f6e` 专属 Run `50466663545` 取得，4 测试矩阵 + 2 负载矩阵 + PHPStan + 迁移/doctor/安全扫描全 success；`release_gate` exit 2 = CONDITIONAL_GO（仅授权证据缺失） |
| G3 生产规模性能与灾备 | **CONDITIONAL PASS** | 不变（仅本地合成规模；无生产等价环境/L1–L5） |
| G4 真实云对象存储 | **BLOCKED** | 不变（无真实云凭据/桶） |
| G5 生产等价 E2E 与告警 | **BLOCKED** | 不变（无生产等价主机/告警通道） |

## 7. v3.2.0 最终技术验收结论

- **技术验收：PASS**——当前最终 SHA `6e27f6e` 的专属远程 CI 全矩阵通过（6/7 Job success；唯一 failure 为 `release_gate` 的 `CONDITIONAL_GO`，属发布授权缺失而非代码失败）；本次变更仅文档，无新 P0/P1。
- **生产发布：仍 BLOCKED**——G1/G4/G5 未通过，`release_gate` 非 GO（未提供 change_request / production_window / drill_evidence / production_preflight，未做单一操作者确认）。
- 未执行且未授权：合并 main、创建 v3.2.0 Tag、创建 GitHub Release、生产部署、连接/修改生产库或对象存储。`origin/main` 仍为 `64df267`，最新 Release 仍为 v3.1.0，无 `v3.2.0` Tag。

## 8. 后续（需负责人另行授权）

1. 继续补齐 G1/G4/G5 真实资源与证据，或书面接受相应风险；
2. 决定是否走发布授权路径（签名证据 4 项，或单人项目 `release_operator_confirm=v3.2.0` 对同一 SHA 重跑 `release_gate` 取得 GO）；
3. 决定是否批准合并 main / Tag / Release / 生产部署。
