# 35 · v3.2.0 生产准入最终评估报告

- 评估时间：2026-12-19（+08:00）
- 目标版本：v3.2.0
- 执行工具：OpenCode（只读检查、既有证据复核、文档与验证脚本归档；无生产环境操作）
- 关联报告：`27`–`34`、`36`、`37` 及 `00`–`26`

---

## 1. Git 基线

| 项 | 值 |
|---|---|
| 分支 | `audit/v3.2.0-release-readiness` |
| 任务起始本地/远程 HEAD | `096f140194407dc5a496e1acb0b3a849e47339a5`（推送前本地领先 `06d688c` 1 个纯文档提交；已按授权 fast-forward 推送） |
| T01–T05 阶段提交后 HEAD | `190ad8a...`（`27`–`34` 文档 + `tools/` 两个校验脚本，均已推送至验收分支） |
| `origin/main` | `64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`（未变更） |
| 代码变更 | **无**（自 `3028060` 起所有后续提交均为 `docs/` 变更） |
| main 合并 / Tag / Release / 生产部署 | 均未执行、未授权 |

## 2. G1–G5 最终状态

| 门禁 | 任务起始状态 | 本轮实际执行 | 真实环境资源 | 最终状态 | 证据文件 |
|---|---|---|---|---|---|
| **G1** 真实 v3.1.0 历史快照升级与回滚 | BLOCKED | 只读代码审查（74 迁移、`migrate-persons.php`、`FamilyPersonService`、`GenealogyService`、`check-person-integrity`、备份恢复工具）；新增演练脚本并 `sh -n` 校验；无快照可执行 | **无**（无快照、无生产库配置） | **BLOCKED** | `28`、`29`、`tools/g1_real_snapshot_drill.sh` |
| **G2** 最终 SHA 远程 CI | PASS（`06d688c` / Run `50470162022`） | 复核 GitHub Actions 记录与 SHA 对应；`096f140` 为纯文档后继无专属 run（不循环追求） | GitHub Actions 记录 | **PASS**（代码状态 = `06d688c`；`096f140` 无专属 CI，仅文档差异） | `26`、`27` |
| **G3** 生产规模性能与灾备 | CONDITIONAL PASS | 复核基准/并发/CI 负载/恢复演练证据与 4 层证据边界；未重跑 | 仅本地合成 + CI | **CONDITIONAL PASS** | `34`、`08`、`09`、`10` |
| **G4** 真实云对象存储 | BLOCKED | 代码审查（OSS4 未实现、`verifiedProviders` 为空）；新增探针脚本并 `php -l`/拒绝路径验证；无凭据可执行 | **无**（无云凭据/测试桶） | **BLOCKED** | `30`、`31`、`tools/g4_real_object_storage_check.php` |
| **G5** 生产等价环境 E2E 与告警 | BLOCKED | 环境差异矩阵；本地 12 类告警规则逐一核查；复核本地告警演练证据；无生产等价主机 | **无**（无主机、无 HTTPS 域名、无真实告警通道） | **BLOCKED** | `32`、`33` |

## 3. 证据来源与真实性分类

| 类别 | 证据 | 位置 |
|---|---|---|
| 真实远程 CI | Run `50470162022` @ `06d688c`（4 测试矩阵 + 2 负载矩阵 + PHPStan/迁移/doctor/安全扫描全 success；`release_gate` exit 2 = CONDITIONAL_GO） | `26_FINAL_HEAD_CI_VERIFICATION.md`、GitHub Actions |
| 本地自动化（真实执行） | 592 通过 / 0 失败（HEAD `71c5a9c`，代码与当前相同）；PHPStan 0；`migrate-v2 --status` 74 applied；`check-person-integrity` 在 `jidian_test_v320*`/`jidian_upgrade_v320` `ok=true failures=0` | `19_FINAL_HEAD_REGRESSION_REPORT.md`、`27` |
| 本地合成（非生产） | 基准/8 并发 CLI 探针、恢复演练（RTO 3916 ms / RPO 17 s）、`jidian_upgrade_v320` 升级、告警 webhook 本地演练 | `08`–`10`、`14`、`34`、`evidence/` |
| 真实生产环境 | **无**（本轮所有真实环境检查均未具备） | — |

## 4. 门禁实现核验（T06）

- `bin/release-gate.php` 与 `app/Release/*` **未被修改**。
- Run `50470162022` 实际输出：`发布门禁：CONDITIONAL_GO（code=PASS, capacity=PASS, ci=PASS, restore=PASS, production_ready=false, release_authorized=false）`，exit 2。
- 技术阻断项全部 PASS；`change_request / production_window / drill_evidence / production_preflight` 均为 **NOT_VERIFIED**（未提供、未伪造）。
- 单一操作者确认路径（`--operator-confirm` 精确等于 `release_tag`）仍存在但本轮**未使用**。
- 结论：`production_ready=false`、`release_authorized=false` 保持原样；未把 CONDITIONAL_GO 改写为 GO。

## 5. 未验证事项

- 真实 v3.1.0 生产快照升级/对账/回滚（G1）；
- 真实云对象存储核心读写、签名、权限、故障恢复（G4）；
- 生产等价环境部署、HTTPS/Cookie、真实 SMTP/Redis/微信/真实 AI Provider、业务 E2E 与故障演练（G5）；
- 生产规模 HTTP 压测、L1–L5、主机/DB 指标、生产规模 RTO/RPO（G3）；
- 生产告警接收端与值班流程；4 类无内置告警规则的故障（API 5xx、文件存储异常、迁移卡住、SHA 校验失败）及 Cron 未执行/登录异常的推送告警；
- `release_gate` 4 项发布授权证据。

## 6. 最终结论

| 判定项 | 结果 |
|---|---|
| **技术验收** | **PASS**（代码与 `06d688c` 相同；CI 技术矩阵全通过；本地 592/0；无新 P0/P1；本轮无代码变更） |
| **G1** | **BLOCKED** |
| **G2** | **PASS**（`06d688c`；`096f140` 纯文档后继） |
| **G3** | **CONDITIONAL PASS** |
| **G4** | **BLOCKED** |
| **G5** | **BLOCKED** |
| **生产准入 / 发布门禁** | **BLOCKED**（`release_gate` = `CONDITIONAL_GO`，`production_ready=false`，`release_authorized=false`） |
| **是否具备申请正式发布授权条件** | **否（按门禁标准）**：审批申请材料已齐备（`24`、`35` 报告），但 G1/G4/G5 未通过、4 项授权证据缺失；需负责人提供真实资源，或书面接受 BLOCKED 风险后另行决策 |

## 7. 需要负责人提供的资源

1. **G1**：真实 v3.1.0 生产数据库脱敏快照（含表结构/迁移记录/附件验证文件脱敏副本/来源证明/SHA-256/脱敏记录）及隔离演练授权。
2. **G4**：任一真实云对象存储（S3/COS/R2/独立 MinIO 测试实例）的独立测试桶最小权限凭据（仅经 Secret 注入）与测试授权；OSS 需先实现 OSS4 签名（不在本轮）。
3. **G5**：生产等价主机/预发环境（独立 DB、HTTPS 域名、真实测试告警接收端、SMTP 接收端、独立 Worker/cron/timer、`APP_ENV=production`、`APP_DEBUG=false`、独立 `APP_KEY`/`BACKUP_ENCRYPTION_KEY`）。
4. **G3**：生产等价环境 + HTTP 压测工具/脚本 + 明确容量 SLA；或书面接受当前本地合成证据为已接受风险。
5. **发布授权**：完整签名 `ProductionDrillEvidence`（change_request / production_window / drill_evidence）+ 生产 `production-preflight` 报告；或按单人项目规则提供 `release_operator_confirm=v3.2.0` 确认（对同一 SHA 重跑）。

## 8. 下一步建议

1. 负责人决定是否投入真实资源补齐 G1/G4/G5（推荐），还是对缺失项做书面风险接受。
2. 资源到位后按 `37_PRODUCTION_READINESS_OPERATOR_RUNBOOK.md` 执行，结果回填 `28`/`29`/`30`/`31`/`32`/`33` 报告并重新评定 G1–G5。
3. 仅在负责人明确批准后，才执行 main 合并、Tag、Release 或生产部署。

## 9. Phase 1 增补（2026-12-19 晚，生产准入专项第二阶段）

- 本轮仅执行 Phase 1（基线核验、能力盘点、供应商选型建议、工作包差距评估），**未实现任何厂商专有签名，未修改业务代码/配置/迁移/测试**。
- 新增报告：
  - `38_OBJECT_STORAGE_PROVIDER_SELECTION.md`：对象存储架构/Provider 能力/认证/风险/成本对比与推荐路线（首选 S3 兼容路线：COS/AWS S3，待负责人决策；OSS4 未实现，未获确认前不实现）。
  - `42_G1_HISTORICAL_SNAPSHOT_READINESS.md`：G1 工具链盘点与差距（缺真实快照+附件、结构化对账/回滚编排/业务抽样能力）。
  - `45_G5_PRODUCTION_EQUIVALENT_ENVIRONMENT.md`：G5 环境差异矩阵（修正：本机已安装并运行 nginx 与 php-fpm 8.4，但未配置项目 vhost/HTTPS/生产模式，仍非生产等价环境）、告警规则缺口。
  - `48_G3_PERFORMANCE_DR_EVIDENCE_RECONCILIATION.md`：RTO 1839ms/RPO 28s 与 RTO 3916ms/RPO 17s 分属两次不同演练批次，分列保留，不取较优值。
- G1–G5 状态无变化：G1 BLOCKED、G2 PASS（`06d688c`，Run `50470162022`）、G3 CONDITIONAL PASS、G4 BLOCKED、G5 BLOCKED；`release_gate` 仍为 `CONDITIONAL_GO` / `production_ready=false` / `release_authorized=false`。
