# 17 · 验收文档与原始证据完整性审计

- 审计时间：2026-12-19（+08:00）
- 审计对象：`docs/releases/v3.2.0/`（上一轮 16 份 Markdown + 2 份原始证据；本轮新增 9 份 + 1 份原始证据）
- 审计工具：OpenCode（文件存在性/大小、`json_decode` 校验、逐项 SHA/Run ID/时间/数量比对）

## 1. 结论

**上轮 16 份文档 + 2 份证据全部存在、非空、JSON 合法；SHA/Run ID/时间/数量与真实证据一致；未发现将本地合成结果表述为生产验证结果的情况；未发现未经验证却标记 PASS 的适用门禁项。** 存在 3 处需补记/说明的文档一致性问题（均为表述/编号层面，非证据造假），见 §4。

## 2. 文件存在性与可读性

| # | 文件 | 大小 (B) | 状态 |
|---|---|---:|---|
| 00 | 00_GIT_BASELINE.md | 4732 | 存在 |
| 01 | 01_DATABASE_PRE_UPGRADE_BASELINE.md | 3330 | 存在 |
| 02 | 02_REAL_V31_UPGRADE_DRILL.md | 2353 | 存在 |
| 03 | 03_DATA_RECONCILIATION.md | 2232 | 存在 |
| 04 | 04_DATABASE_ROLLBACK_DRILL.md | 1991 | 存在 |
| 05 | 05_FINAL_GIT_PUSH.md | 2528 | 存在 |
| 06 | 06_FINAL_CI_VERIFICATION.md | 4822 | 存在 |
| 07 | 07_RELEASE_GATE_EVIDENCE.md | 5900 | 存在 |
| 08 | 08_PRODUCTION_LOAD_TEST.md | 5996 | 存在 |
| 09 | 09_CAPACITY_AND_BOTTLENECK_ANALYSIS.md | 3260 | 存在 |
| 10 | 10_PRODUCTION_SCALE_DR_DRILL.md | 3306 | 存在 |
| 11 | 11_REAL_OBJECT_STORAGE_DRILL.md | 4187 | 存在 |
| 12 | 12_PRODUCTION_DEPLOYMENT_DRILL.md | 4538 | 存在 |
| 13 | 13_END_TO_END_ACCEPTANCE.md | 3787 | 存在 |
| 14 | 14_MONITORING_ALERT_DRILL.md | 5840 | 存在 |
| 15 | 15_FINAL_RELEASE_GATE_ACCEPTANCE.md | 12138 | 存在 |
| E1 | evidence/alert-drill-20261219-result.json | 2630 | 存在，`json_decode` OK |
| E2 | evidence/alert-drill-20261219-webhook-sink.jsonl | 2018 | 存在，8 行全部 `json_decode` OK |

共 16 份 Markdown、2 份原始证据，全部非空（最小 1991 B）。

## 3. 与真实证据的一致性核对

| 文档声明 | 真实证据 | 一致 |
|---|---|---|
| 当前 HEAD `71c5a9c…` / 远程 `71c5a9c…` / main `64df267…` | `git rev-parse HEAD`、`git ls-remote origin …`（本轮重测） | 是 |
| `8101598` 为 `3028060` 子提交、差异仅 2 文档 +4/−4 | `git diff --stat 3028060..8101598`（本轮重测） | 是 |
| CI run `50230847660` @ `7d8e01a`：4 tests + 2 load-matrix success，release_gate exit 2 | `gh run view 50230847660`（本轮重测） | 是 |
| 本地 592 通过 / 0 失败 | 本轮重跑：`通过：592，失败：0`（`/tmp/opencode/regress-head-71c5a9c.log`） | 是 |
| `jidian_test_perf_v320` 完整性 `ok=false, failures=4750` | 本轮重跑一致；原始 JSON 已归档 `evidence/integrity-perf-v320-4750-raw.json` | 是 |
| `jidian_upgrade_v320` / `jidian_test_v320` 完整性 `ok=true, failures=0` | 本轮重跑一致 | 是 |
| 恢复演练备份 `20261218-103026`（RTO 1839 ms、RPO 28 s） | `docs/reviews/evidence/v3.2.0/restore-drill-20261218-103026-PASS.json` | 是 |
| 恢复演练备份 `20261218-124054`（RTO 3916 ms、RPO 17 s、9/9 阶段） | `restore-drill-20261218-124054-perf-PASS.json`（本轮重读：`rto_seconds=4`、`rpo_seconds_measured=17`、`total_ms=3916`、9 阶段 ok） | 是 |
| 告警演练 4 场景 firing+recovered、8 条投递全部 `sig_ok=true` | `evidence/alert-drill-*.json` / `.jsonl`（本轮重读：4 规则 + 1 残留 lease_expired recovered，共 8 条，`sig_ok` 全为 true） | 是 |
| 告警演练触发/送达时间 09:08:12 | JSON `triggered_at`/`delivered_at` 均为 `2026-12-19T09:08:12+08:00` | 是 |

## 4. 发现的一致性问题（非证据造假，需记录）

| # | 问题 | 严重度 | 处理 |
|---|---|---|---|
| 1 | `15_FINAL_RELEASE_GATE_ACCEPTANCE.md` 写“15 份 Markdown 文档”，实际上一轮目录为 16 份（00–15） | 文档计数笔误 | 已在 15 文档首部保留原结论；新编号 16–24 接续。不改写历史内容 |
| 2 | `10_PRODUCTION_SCALE_DR_DRILL.md` 的“基线 SHA（证据记录）”为 `cb96625`（恢复演练实际运行时的 HEAD），而当前 HEAD 为 `71c5a9c`；文档已注明“纯文档后继，代码相同” | 表述清晰但需注意 | 已确认 `cb96625..71c5a9c` 为纯文档提交，代码一致 |
| 3 | 上轮 10 份文档未写明“16 份/原始证据 2 份”的清单；`evidence/` 目录此前未单独列出 README | 导航缺失 | 本轮 17 报告即为此清单；本轮新增 `integrity-perf-v320-4750-raw.json` |

未发现：
- 将本地合成/模拟结果写成生产验证 PASS 的表述（G1/G4/G5 均准确标 BLOCKED，G3/G2 标 CONDITIONAL PASS 且注明本地/非生产 SLA）；
- 未经验证却标 PASS 的适用门禁项；
- 报告间结论冲突（各报告结论与 15 号汇总一致：技术 CONDITIONAL PASS / 发布门禁 BLOCKED）。

## 5. 证据缺失项（NOT_VERIFIED）

| 项 | 状态 | 说明 |
|---|---|---|
| 真实 v3.1.0 生产快照升级/对账/回滚（G1） | BLOCKED | 无快照；原始证据不存在（01–04 已如实标注） |
| 真实云对象存储（G4） | BLOCKED | 无凭据/桶（11 已如实标注） |
| 生产等价环境 E2E/告警（G5） | BLOCKED | 无主机（12/13/14 已如实标注） |
| 当前 HEAD `71c5a9c` 专属远程 CI（G2） | NOT_VERIFIED | 尚无该 SHA 的 run（06/20 已如实标注） |
| 生产规模 L1–L5 并发与生产 RPO/RTO（G3） | 未完成 | 仅本地合成（08/09/10 已如实标注） |
| 告警 4 项无内置规则（Web/对象存储/完整性/迁移） | 未内置 | 14 已如实标注 |
| 会话/告警演练脚本（`/tmp/opencode/alert_drill_run.php`）未入库 | 未入库 | 原始输出已归档；复现需重写临时脚本（未入库，NOT_VERIFIED 可复现性） |

## 6. 结论

验收材料**完整、可核验、与真实证据一致**；缺失项均已如实标记 BLOCKED/NOT_VERIFIED。文档层面无造假，无降低标准。
