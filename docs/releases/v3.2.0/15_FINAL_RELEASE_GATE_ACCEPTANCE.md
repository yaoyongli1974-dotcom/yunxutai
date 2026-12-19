# 15 · v3.2.0 最终发布门禁统一复核与验收结论

- 复核时间：2026-12-19（+08:00）
- 复核工具：OpenCode（只读核验 + 本地隔离演练）
- 当前 HEAD：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`（分支 `audit/v3.2.0-release-readiness`）
- 任务指定候选基线：`81015988cc7173ea633d4e4d92ef644ba726d3ad`（其后 4 个纯文档提交，代码未变）
- 原始 `main` 基线：`64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`（未合并、未变更）
- 本文件为 15 份交付文档的统一汇总；各项证据见同目录 00–14 报告与 `evidence/`。

---

## 0. 最终结论（三项独立结论）

| 维度 | 结论 |
|---|---|
| **技术验收** | **CONDITIONAL PASS**（P0=0，P1=0；代码、测试、CI 矩阵、静态分析、本地隔离演练通过；生产规模负载分级、真实对象存储、生产等价环境未完成） |
| **生产发布门禁** | **BLOCKED**（G1/G3 部分/G4/G5 未通过或未执行；`release_gate` 为 `CONDITIONAL_GO`，非 GO） |
| **Git / 发布状态** | 验收分支 `audit/v3.2.0-release-readiness`；**Tag 未创建、Release 未创建、生产部署未执行、main 未合并**；本轮报告尚未提交（见 §8） |

**v3.2.0 技术上是否已经达到正式发布标准？** 代码与技术质量层面达到（P0=0、P1=0、CI 6/7 success、本地 592/0、PHPStan 0 error），但**正式发布所需的五项生产门禁尚未全部通过**，因此**目前不具备正式生产发布条件**。

---

## 1. 五项发布门禁（G1–G5）状态

| 门禁 | 验收内容 | 状态 | 依据 | 结论类型 |
|---|---|---|---|---|
| **G1** | 真实 v3.1.0 生产脱敏快照升级与回滚 | **BLOCKED** | `01`–`04` 报告；`RESULT=BLOCKED, REASON=NO_AUTHENTIC_PRODUCTION_SNAPSHOT` | BLOCKED（缺少真实快照） |
| **G2** | 最终提交远程 CI | **CONDITIONAL PASS** | `05`、`06` 报告；run `50230847660` @ `7d8e01a`：6/7 job success，`release_gate` exit 2（`CONDITIONAL_GO`）；当前 HEAD `71c5a9c` 尚无专属 run | CONDITIONAL PASS |
| **G3** | 生产规模负载与灾备（RPO/RTO） | **CONDITIONAL PASS** | `08`、`09`、`10` 报告；本地合成规模：基准 2–10 ms、8 并发 p95 ≤ 39 ms、0 错误；备份恢复 9/9 PASS，RTO 3916 ms / RPO 17 s；**L1–L5 并发分级未执行** | CONDITIONAL PASS（非生产 SLA） |
| **G4** | 真实云对象存储 | **BLOCKED** | `11` 报告；无任何云存储凭据，`RESULT=BLOCKED, REASON=NO_REAL_OBJECT_STORAGE_CREDENTIALS`；OSS4 不支持，各厂商 `real_provider_verified=false` | BLOCKED（缺少真实云凭证/桶） |
| **G5** | 生产等价环境端到端、告警与故障恢复 | **BLOCKED** | `12`、`13`、`14` 报告；无生产等价主机；本地旅程 A–F 已测（`13`），告警闭环本地演练通过 6 项规则（`14`），但 4 项故障无内置规则、生产通道未配置 | BLOCKED（缺少生产等价环境） |

> 附着在 G2 内的 `release_gate` 发布授权证据：`change_request / production_window / drill_evidence / production_preflight` 全部 **NOT_VERIFIED**（见 `07` 报告）。未提供单一操作者确认，未修改门禁逻辑。

---

## 2. 缺陷统计（P0 / P1 / P2 / P3）

| 级别 | 本轮新增 | 历史（v3.2.0 复审修复后） | 状态 |
|---|---:|---:|---|
| P0 | 0 | 0 | 全部 CLOSED（G-001、G-002 已修并回归） |
| P1 | 0 | 0 | 全部 CLOSED（G-003～G-012、A-001～A-006） |
| P2 | 0 新增（登记） | 12 | OPEN（非阻断：数据权利仅 Web、小程序高级 UI、控制器重复、搜索无分页、生产压测、真实云存储、RPO/RTO、nginx/php 上限、Redis/SMTP/短信/微信链路等） |
| P3 | 0 | 3 | OPEN（同族重复身份唯一约束、`deceased.person_id` 无 FK、anniversaries 通知边界） |

**未关闭 P0/P1：无（0/0）。** 本轮验证发现但归为限制/改进的项：

| 项 | 归类 | 说明 |
|---|---|---|
| 生产规模并发分级（L1–L5）未执行、无 HTTP 层压测脚本 | G3 限制 / P2（已登记“生产压测”） | 见 `08`、`09` |
| Web 服务不可用、对象存储不可用、完整性检查失败、迁移状态异常 4 项无内置告警规则 | G5 限制 / P3 建议 | 由 `doctor`、`cron-run.sh` 失败告警、外部探针兜底；见 `14` |
| `jidian_test_perf_v320` 合成种子直接插 `family_persons` 导致 `check-person-integrity` failures=4750 | 测试种子形态（非产品缺陷） | 见 `01`、`03`；不影响产品代码 |
| 当前 HEAD `71c5a9c` 无专属 CI run | G2 限制 | 见 `06`；需一次 `workflow_dispatch` |

---

## 3. 任务书 §13 九个问题逐项回答

| # | 问题 | 回答 |
|---|---|---|
| 1 | v3.2.0 技术上是否已经达到正式发布标准？ | **代码与技术质量：是**（P0=0、P1=0、CI 6/7 success、本地 592 通过/0 失败、PHPStan 0 error、本地隔离演练通过）。**正式发布标准：否**——G1/G4/G5 BLOCKED、G3 有限、`release_gate` 非 GO。 |
| 2 | 五项发布门禁分别是什么状态？ | G1 **BLOCKED**；G2 **CONDITIONAL PASS**（6/7 success + release_gate CONDITIONAL_GO）；G3 **CONDITIONAL PASS**（本地合成规模，非生产 SLA）；G4 **BLOCKED**；G5 **BLOCKED**。 |
| 3 | 是否存在仍然未关闭的 P0/P1？ | **无。P0=0，P1=0。** 剩余为 P2=12、P3=3（非阻断，已登记）。 |
| 4 | 最终 SHA 是否经过远程 CI？ | `7d8e01a`（`8101598` 的后代、仅文档差异）已经过 run `50230847660`（6/7 job success）。**当前 HEAD `71c5a9c` 尚无专属远程 CI run**；需用户授权后再 `workflow_dispatch` 一次。 |
| 5 | 是否完成真实 v3.1.0 数据升级和恢复演练？ | **否，BLOCKED**（无真实生产脱敏快照）。仅完成合成 v3.1.0 结构库升级演练与合成规模备份恢复演练（RTO 3916 ms / RPO 17 s），不得表述为真实生产数据演练。 |
| 6 | 是否验证真实云对象存储？ | **否，BLOCKED**（无真实云凭据/桶）；仅本地 fake S3 仿真。 |
| 7 | 是否完成生产等价环境端到端演练？ | **否，BLOCKED**（无生产等价主机）。本地/CI 测试环境旅程 A–F 通过，本地告警闭环演练通过。 |
| 8 | 是否具备正式发布条件？ | **否。** 技术质量达标，但 G1/G4/G5 外部环境准入缺失，G2 的 `release_gate` 为 `CONDITIONAL_GO`。 |
| 9 | 还需要用户批准哪些操作？ | 见 §7（授权清单）。 |

---

## 4. 本轮执行的命令与关键输出（摘要）

| 命令 | 结果 |
|---|---|
| `git status --short` / `git rev-parse HEAD` / `git ls-remote origin ...` | 工作区干净；HEAD `71c5a9c` = 远程分支头；main `64df267` 未变 |
| `git diff --stat 3028060..8101598` | 仅 2 个 `docs/reviews/*.md`，+4/-4 |
| `git merge-base --is-ancestor 3028060 8101598` | 是（8101598 基于 3028060） |
| `git diff --name-only 8101598..HEAD \| grep -v '^docs/'` | 无输出（纯文档） |
| `gh run view 50230847660 --json ...` | `7d8e01a`：4 tests + 2 load-matrix success；release_gate failure（exit 2） |
| `php bin/doctor.php`（开发库 `jidian`） | exit 1：阻断 5（缺 4 张 v3.2 表 + 4 条迁移，开发库为 v3.1 结构）；警告 6 |
| `DB_DATABASE=jidian_test_v320 php bin/doctor.php` | exit 0，警告 7 |
| `DB_DATABASE=jidian_test_perf_v320 php bin/check-person-integrity.php --json` | `ok=false, failures=4750`（合成种子形态，见 01/03） |
| 环境变量检测（AWS/S3/COS/R2/MINIO/OSS） | 无输出 → G4 BLOCKED |
| `WEBHOOK 演练`：`DB_DATABASE=jidian_test_v320 php /tmp/opencode/alert_drill_run.php` | exit 0；4+1 场景告警 firing/recovered 全部签名投递（`sig_ok=true`），0 失败、0 重复 |
| 本地全量测试（上一轮，代码未变） | 592 通过 / 0 失败（`docs/reviews/evidence/v3.2.0/php-test-suite-summary.txt`） |

本轮**未修改**任何 PHP、JS、配置、迁移、测试文件；仅新增 `docs/releases/v3.2.0/` 下的报告与证据文件。

---

## 5. release_gate 证据逐项核实

| 检查项 | 所需证据 | 来源 | 当前状态 |
|---|---|---|---|
| `change_request` | 签名 `ProductionDrillEvidence`（HMAC，受控密钥 `PRODUCTION_EVIDENCE_HMAC_KEY`） | CI 受保护环境 / 本地 `--drill-evidence` | NOT_VERIFIED |
| `production_window` | 同一签名证据的 `window_start/window_end` 覆盖当前时间 | 同上 | NOT_VERIFIED |
| `drill_evidence` | 同一签名证据 `drill_result=success`、`environment=production`、登记于 evidence registry、时效 ≤24h | 同上 | NOT_VERIFIED |
| `production_preflight` | 生产环境运行 `bin/production-preflight.php --expected-sha=<HEAD>` 的报告 | 生产主机 | NOT_VERIFIED |
| `release_authorized` | 由以上全部 PASS（或单人项目 `--operator-confirm` == `release_tag`）推导 | `bin/release-gate.php` | false |

技术阻断项（version_identity / source_identity / release_sha_binding / clean_worktree / migration_status / four_matrix_ci / capacity_long_running / worker_crash_recovery / backup_restore）在 run `50230847660` 为 PASS。

---

## 6. 未解决 / BLOCKED 清单与解除条件

| 项 | 状态 | 所需输入 |
|---|---|---|
| G1 真实 v3.1.0 生产脱敏快照升级/对账/回滚 | BLOCKED | 脱敏快照（表结构、迁移记录、附件/验证文件脱敏副本、来源证明、SHA-256、脱敏记录），或只读副本访问方式 |
| G4 真实云对象存储 | BLOCKED | 任一真实提供商（S3/COS/R2/MinIO 测试实例）的测试桶最小权限凭据；OSS 需先实现 OSS4 签名（不在本轮） |
| G5 生产等价环境 E2E + 告警 | BLOCKED | 生产等价主机/预发环境（独立 DB、测试域名+HTTPS、真实存储测试桶、测试邮件接收端、独立 Worker/cron、`APP_ENV=production`、`APP_DEBUG=false`、独立 `APP_KEY`/`BACKUP_ENCRYPTION_KEY`） |
| G3 L1–L5 并发分级 + 生产规模 RPO/RTO | 未完成（有限） | HTTP 并发压测工具/脚本 + 生产等价环境；或书面接受当前“本地合成规模”作为已接受风险 |
| G2 当前 HEAD 独立 CI run | 未完成 | 用户授权后 `gh workflow run ci.yml --ref audit/v3.2.0-release-readiness -f profile=full`（或等本轮文档提交后对新 SHA 触发） |
| `release_gate` 发布授权 | NOT_VERIFIED | 完整签名证据 4 项，或用户书面确认单一操作者 `--operator-confirm=v3.2.0` 路径 |

---

## 7. 需要用户批准的操作

1. **提交并推送本轮文档** `docs/releases/v3.2.0/`（纯文档，普通 fast-forward push 到 `audit/v3.2.0-release-readiness`）。
2. **触发最终 CI**：对提交后的 HEAD 执行 `workflow_dispatch`（`profile=full`），取得当前 SHA 的 CI run。
3. **提供真实环境资源**（按需）：① 生产脱敏快照；② 真实对象存储测试桶凭据；③ 生产等价主机/预发环境。
4. **明确批准以下任一动作**（均未执行）：合并 `main`；创建 `v3.2.0` Tag；创建 GitHub Release；部署生产环境。
5. 可选：批准发布授权路径——填报签名证据（change_request/production_window/drill_evidence + production_preflight），或按单人项目规则在 CI `workflow_dispatch` 填报 `release_tag=v3.2.0` 与 `release_operator_confirm=v3.2.0`。

---

## 8. Git 与发布状态（截至本报告写入）

| 项 | 状态 |
|---|---|
| 分支 | `audit/v3.2.0-release-readiness`（HEAD `71c5a9c`，= `origin/audit/v3.2.0-release-readiness`） |
| 本轮报告 | 已写入 `docs/releases/v3.2.0/`（15 份 Markdown + `evidence/` 2 文件），**尚未提交**（待用户授权） |
| main | `64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`，未合并 |
| Tag | 未创建 |
| GitHub Release | 未创建（最新仍为 v3.1.0） |
| 生产部署 / 生产数据库 | 未执行 |

---

## 9. 下一版本建议（不扩大本轮范围）

- v3.2.1：补齐 HTTP 并发压测脚本与 CI 档位；把 `storage-backend-health`、`check-person-integrity`、`migrate-v2 --status` 纳入 cron 告警；数据权利 API/小程序；搜索分页；控制器去重。
- 生产准入后：按 `07` 报告执行签名证据路径，或按单人确认路径重跑 `release_gate` 取得 GO。
