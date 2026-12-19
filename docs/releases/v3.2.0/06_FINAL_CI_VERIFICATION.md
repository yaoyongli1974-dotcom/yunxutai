# 06 · 最终提交远程 CI 验证

- 核验时间：2026-12-19（+08:00）
- 核验工具：GitHub CLI（`gh run list` / `gh run view`，只读）
- 当前 HEAD：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 分支：`audit/v3.2.0-release-readiness`

## 1. 结论

| 项 | 结果 |
|---|---|
| 当前 HEAD `71c5a9c` 的远程 CI run | **无**（尚未对该 SHA 触发 CI） |
| 任务指定基线 `8101598` 的远程 CI run | **无**（`8101598` 之前/之后已运行的 CI 均对应其它 SHA） |
| 最近的、且覆盖全部 v3.2.0 代码的远程 CI run | `50230847660` @ `7d8e01a`（`7d8e01a` 为 `8101598` 的后代、仅文档提交） |
| 该 run 的 6 个测试/负载 Job | **全部 success** |
| `release_gate` Job | **failure，exit 2**（`CONDITIONAL_GO`，仅发布授权证据未完成） |

> 说明：`ci.yml` 无 `push` 触发（仅 `workflow_dispatch` / PR / tag / 周计划）。因此每次 HEAD 前进后不会自动产生 CI。`71c5a9c` 与 `7d8e01a` 之间只有 `docs/reviews/` 下的纯文档变更，但没有针对 `71c5a9c` 的新 run；按任务书 §4.4/§4.6 严格要求，当前 HEAD 的 CI 判定记为 **未对当前 SHA 完成**，有待一次 `workflow_dispatch` 补齐。

## 2. Run `50230847660`（`7d8e01a`）逐 Job 结果

| Job | 结果 | 开始(UTC) | 结束(UTC) |
|---|---|---|---|
| `tests (8.4, mysql:8.4, php84-mysql84)` | success | 05:15:44 | 05:21:10 |
| `tests (8.5, mysql:8.4, php85-mysql84)` | success | 05:15:43 | 05:20:52 |
| `tests (8.4, mariadb:11, php84-mariadb11)` | success | 05:15:44 | 05:20:33 |
| `tests (8.5, mariadb:11, php85-mariadb11)` | success | 05:15:43 | 05:20:05 |
| `load-matrix (8.4, mysql:8.4)` | success | 05:15:51 | 05:47:02 |
| `load-matrix (8.5, mariadb:11)` | success | 05:15:55 | 05:46:44 |
| `release_gate` | failure（exit 2） | 05:47:08 | 05:48:13 |

- Run 元数据：`workflow_dispatch`，commit `7d8e01aa54050d3100e48e5e6977ad31638a8668`，2026-12-18T05:15:35Z → 05:48:14Z，顶层结论 `failure`（仅 release_gate）。
- URL：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/50230847660

### 覆盖项（CI 工作流步骤，详见 `docs/reviews/V3.2.0_FINAL_COMMIT_CI_REPORT.md` §3–§5）

- 4 测试矩阵：gitleaks + 本地密钥扫描、PHP 语法、小程序 JS 语法、PHPStan level 5、全量集成套件（fresh DB + migrations + security tests）、迁移状态、重复迁移、doctor（生产式上传上限）、无凭据扫描、matrix evidence 上传。
- 备份恢复演练：仅在 `tests (8.4, mysql:8.4)` 矩阵真实执行且 success（步骤名即含 `one matrix`）；其余 3 矩阵 skipped 属预期设计。
- 负载矩阵：1w/100、2w/200、4w/500、8w/1000 + 30 分钟长跑含 Worker 崩溃注入，全 success。

## 3. `release_gate` 输出（原文摘要）

```
发布门禁：CONDITIONAL_GO（code=PASS, capacity=PASS, ci=PASS, restore=PASS,
          production_ready=false, release_authorized=false）
##[error]发布门禁未取得 GO：发布授权未完成或缺少发布确认，按严格 GO 门禁阻断（exit 2）
```

判定：技术检查项（code / capacity / ci / restore）PASS；发布授权相关项（change_request / production_window / drill_evidence / production_preflight）NOT_VERIFIED。**未删除、未跳过、未修改任何门禁检查**，也未把 `CONDITIONAL_GO` 记为发布通过。

## 4. 历史 run 一览（`gh run list --branch audit/v3.2.0-release-readiness --limit 20`）

| Run | SHA | 结论 | 备注 |
|---|---|---|---|
| `50230847660` | `7d8e01a` | failure（6/7 success + release_gate exit 2） | 最近且覆盖全部代码 |
| `50225567744` | `cb96625` | failure（6/7 + exit 2） | 历史 |
| `50212981273` | `3028060` | failure（6/7 + exit 2） | 历史 |
| `50205452467` | `9029a49` | failure（6/7 + exit 2） | 历史 |
| `50203161639` | `0f5cd8b` | failure | 历史 |
| `50194835589` | `73e4e92` | failure | 历史 |
| `50172289725` | `22942d9` | failure | php8.5 矩阵失败，已由 `73e4e92` 修复 |

## 5. 本地全量套件（参照，非远程 CI 替代）

- 上一轮两轮本地全量测试各 **592 通过 / 0 失败**（`TEST_DB=jidian_test_v320 TEST_PORT=8150 FAKE_S3_PORT=8151 bash bin/test.sh`），摘要见 `docs/reviews/evidence/v3.2.0/php-test-suite-summary.txt`。
- 本轮未改动任何 PHP/JS/配置/迁移文件（仅新增 `docs/releases/v3.2.0/*.md`），故未重复运行全量套件。

## 6. 是否影响发布

**部分影响 G2**：代码质量/测试矩阵证据充分（6/7 success），但
1. 当前 HEAD `71c5a9c` 无专属 CI run；
2. `release_gate` 仍为 `CONDITIONAL_GO`（需发布授权或单一操作者确认）。

补齐方式：待本轮文档提交后，由用户授权执行一次 `gh workflow run ci.yml --ref audit/v3.2.0-release-readiness -f profile=full`。
