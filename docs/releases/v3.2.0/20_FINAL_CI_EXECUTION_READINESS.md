# 20 · 最终 SHA 远程 CI 执行准备

- 核验时间：2026-12-19（+08:00）
- 核验工具：OpenCode（只读 `.github/workflows/*.yml`、`gh run list`、`gh run view`）
- 当前 HEAD：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`

## 1. 结论

| 项 | 结果 |
|---|---|
| 当前 HEAD `71c5a9c` 是否有专属 CI run | **否（NOT_VERIFIED）** — `gh run list --limit 30` 中无 `headSha == 71c5a9c…` 的 run |
| `ci.yml` 触发条件 | `push`(main/tags v*)、`pull_request`、`schedule`(周一 03:17 UTC)、`workflow_dispatch` |
| 是否可对验收分支自动触发 | `audit/v3.2.0-release-readiness` 的 push 不在 `push.branches` 内 → push 不会触发 CI；需 `workflow_dispatch` |
| 本轮是否推送/触发 | **否**（未获授权；未执行任何 push 或 workflow_dispatch） |
| 是否需要授权 | **需要**（推送纯文档提交 + `gh workflow run ci.yml --ref audit/v3.2.0-release-readiness -f profile=full`） |

## 2. 工作流配置核验（基于真实文件，不沿用历史报告）

### 2.1 `.github/workflows/ci.yml`

| Job | 矩阵 | 触发条件 / 跳过规则 | 关键步骤 |
|---|---|---|---|
| `tests` | PHP 8.4+MySQL 8.4、PHP 8.5+MySQL 8.4、PHP 8.4+MariaDB 11、PHP 8.5+MariaDB 11（4 组，`fail-fast: false`） | 始终运行 | gitleaks、本地密钥扫描、PHP 语法、小程序 JS 语法、PHPStan level 5（baseline）、全量集成套件（fresh DB + migrations + security）、迁移状态、迁移重复执行、doctor（生产式上传上限）、无凭据扫描、matrix evidence 上传 |
| `tests` 内的 `Isolated backup and restore drill (real CI evidence, one matrix)` | 仅 `matrix.evidence_name == 'php84-mysql84'` 执行 | **设计为仅 1 个矩阵执行**；其余 3 矩阵 skipped（预期，非失败） | 真实备份+恢复演练 |
| `load-matrix` | PHP 8.4+MySQL 8.4、PHP 8.5+MariaDB 11（2 组） | `pull_request` / `schedule` / `workflow_dispatch` / tags | 1w/100、2w/200、4w/500、8w/1000（2/4/5/6 步按 `profile=full` 或 main/schedule 执行；PR 仅 light），30 分钟长跑含 Worker 崩溃注入（仅 `profile=full`） |
| `release_gate` | 单实例（MySQL 8.4） | `workflow_dispatch`/tag/schedule/PR；`needs: [tests, load-matrix]`；`environment: production-gate`（非 PR 时） | `Gate lint (PR)`（PR 跳过）；`Install and migrate database for gate`；`Normalize load evidence`；`Normalize matrix evidence`；`Run release gate`（`--require-go` 仅 `workflow_dispatch`）；`State release gate verdict`；上传 `release-gate-report-v218` |

- `workflow_dispatch` 输入：`profile`（`light|full`，默认 `full`）、`release_tag`、`release_operator_confirm`、以及签名演练证据相关输入（`production_drill_evidence_path` 等）。
- 无 required checks 配置在仓库内（由分支保护设置决定，本轮未核查 GitHub 分支保护 API）。
- 未发现“被静默跳过而不解释”的必需检查：唯一条件跳过项是 `Isolated backup and restore drill`（`one matrix` 设计）与 PR 的 `Gate lint`/light 档位，均在配置中显式声明。

### 2.2 `.github/workflows/release-authorization.yml`

- `on: release [published]` / `workflow_dispatch(tag, gate_run_id)`。
- `audit-published-release`：分页查找绑定同一 SHA + tag 的 `ci.yml` `workflow_dispatch` run，下载 `release-gate-report-v218` 产物，要求 `verdict=GO` 且 `tag==TAG`。
- 单人项目策略：`environment production-gate` 仅有受保护分支策略（无 required reviewers）；操作者以 `release_operator_confirm=<tag>` 确认，`release-gate` 将审批/演练/预检四项标 `PASS(single_operator_confirmation)`，代码/CI/容量/回滚等阻断项仍须真实 PASS。
- 本轮**未触发**。

### 2.3 历史 Run 对照（全部为旧 SHA，不可继承）

| Run | SHA | 顶层结论 | 说明 |
|---|---|---|---|
| `50230847660` | `7d8e01a` | failure（6/7 success + `release_gate` exit 2） | 最近一次；**不是当前 HEAD 的 CI** |
| `50225567744` | `cb96625` | failure（6/7 + exit 2） | 历史 |
| `50212981273` | `3028060` | failure（6/7 + exit 2） | 历史 |
| `50205452467` | `9029a49` | failure（6/7 + exit 2） | 历史 |
| `50203161639` | `0f5cd8b` | failure | 历史 |
| `50194835589` | `73e4e92` | failure | 历史 |
| `50172289725` | `22942d9` | failure | php8.5 矩阵失败（已修） |

## 3. 当前 HEAD 的 CI 通过必要条件（任务书 §6.2）

- 4 个 `tests` 矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）全部 success（含 PHPStan、全量集成、迁移、迁移重复执行、doctor、安全扫描）；
- 2 个 `load-matrix` 全部 success（`profile=full` 时含 8 worker/1000 任务与 30 分钟长跑崩溃注入）；
- `release_gate`：在无发布授权/确认时以 exit 2 输出 `CONDITIONAL_GO` 属**设计预期**（`code/capacity/ci/restore` 四项 PASS）；若以 `release_tag=v3.2.0` + `release_operator_confirm=v3.2.0` 触发则为 GO；
- 无未解释的失败或跳过项。

## 4. 授权后的执行计划（本轮未执行）

```bash
# 1) 提交本轮纯文档（docs/releases/v3.2.0/ 含新 16–24 + 1 原始 JSON）
git add docs/releases/v3.2.0/
git diff --cached --check
git commit -m "docs(release): v3.2.0 最终候选核验、证据审计与发布审批申请"
# 2) 普通 fast-forward 推送（禁止 force）
git push origin audit/v3.2.0-release-readiness
git ls-remote origin refs/heads/audit/v3.2.0-release-readiness
# 3) 对推送后的精确 SHA 触发 full CI（--ref 指向分支，run 的 head_sha 记录精确 SHA）
gh workflow run ci.yml --ref audit/v3.2.0-release-readiness -f profile=full
gh run list --branch audit/v3.2.0-release-readiness --limit 3
# 4) 逐 Job 核对
gh run view <RUN_ID> --json headSha,conclusion,jobs
gh run view <RUN_ID> --log-failed
```

- 若需在 G2 取得 `release_gate` **GO**（而非 CONDITIONAL_GO），需追加输入 `-f release_tag=v3.2.0 -f release_operator_confirm=v3.2.0`（单人确认路径，需负责人明确批准；届时 `release_gate` 报告 `single_operator_confirmation`）。
- 触发前确认远程分支无分叉（`git ls-remote`），出现非预期更新则停止并报告。
- CI 运行约 30 分钟（load-matrix 的 30 分钟长跑）。

## 5. 未完成 / 阻断

| 项 | 状态 | 解除条件 |
|---|---|---|
| 当前 HEAD 专属 CI run（G2） | **NOT_VERIFIED** | 用户授权提交+推送+`workflow_dispatch` |
| `release_gate` GO | NOT_VERIFIED（需授权证据或单人确认） | 见 21 报告 |
| GitHub 分支保护 required checks 清单 | 未核查 | 如需要可 `gh api` 读取（本轮未做，避免扩大范围） |
