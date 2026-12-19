# 48 · G3 性能与灾备证据口径统一（Phase 1 · 工作包 D）

- 执行时间：2026-12-19（+08:00）
- 基线 HEAD：`46c72db977bdf48ff9b32074b3247be767d4ed73`
- 分支：`audit/v3.2.0-release-readiness`
- 性质：复核既有原始证据；本轮未重跑性能/恢复演练
- 原始证据：`docs/reviews/evidence/v3.2.0/restore-drill-20261218-103026-PASS.json`、`restore-drill-20261218-124054-perf-PASS.json`、`restore-drill-inject-HASH_MISMATCH-FAIL.json`、`restore-check-20261218-124054.txt`

---

## 1. 结论

`RTO 1839ms / RPO 28s` 与 `RTO 3916ms / RPO 17s` **不是同一批演练**：分别来自 2026-12-18 两次不同演练（不同源库、不同备份、不同数据规模、不同代码基线时间点、不同开始时间）。二者均为真实本地执行的合成数据恢复演练结果，**不能互相替代，也不能取较优值作为统一 G3 结果**。

**G3 维持 CONDITIONAL PASS**：有本地合成规模证据与 CI 负载证据，无生产等价环境 HTTP 性能与生产规模 RTO/RPO 证据。

## 2. 两次演练逐字段对照（来自原始 JSON）

| 字段 | 备份 `20261218-103026` | 备份 `20261218-124054` |
|---|---|---|
| 状态 | PASS（9/9 阶段 ok） | PASS（9/9 阶段 ok） |
| 源库 | `jidian_upgrade_v320`（合成 v3.1.0 结构 + demo） | `jidian_test_perf_v320`（合成规模种子） |
| 记录 git_commit | `9029a490d102838601fc26d657e910186a535381` | `cb96625c9ae681c021498a0370078e36fd4662a7` |
| 演练开始/结束 | 2026-12-18T10:30:54+08:00 → 10:30:56+08:00 | 2026-12-18T12:41:09+08:00 → 12:41:13+08:00 |
| 恢复目标库 | `jidian_restore_drill_audit_v320` | `jidian_restore_drill_perf_v320` |
| total_ms | **1839 ms** | **3916 ms** |
| rto_seconds（四舍五入） | 2 s（目标 14400 s） | 4 s（目标 14400 s） |
| rpo_seconds_measured | **28 s**（目标 86400 s） | **17 s**（目标 86400 s） |
| backup_created_at | 2026-12-18T10:30:28+08:00 | 2026-12-18T12:40:56+08:00 |
| backup file_count / total_bytes | 4869 / 119,401,920 B（119.4 MB） | 4933 / 120,923,775 B（120.9 MB） |
| uploads archive entries/written/bytes | 4658 / 4513 / 118,996,425 B | 4722 / 4575 / 120,514,502 B |
| verifications archive entries/written/bytes | 361 / 356 / 405,495 B | 363 / 358 / 409,273 B |
| 数据快照（用户/家庭/家庭成员/纪念人物/档案/档案文件/AI 工作流/通知） | 4 / 2 / 3 / 8 / 2 / 2 / 0 / 1 | 6 / 104 / 106 / 6215 / 3212 / 2 / 500 / 5001 |
| database_import | 610 ms | 2643 ms |
| file_restore | 854 ms | 864 ms |
| file_hash_check | 6 ms | 6 ms |
| doctor / migration_status | 25 ms / 24 ms | 29 ms / 30 ms |
| backup_authentication / decrypt_artifacts | 158 ms / 151 ms | 173 ms / 155 ms |

## 3. RTO / RPO 口径（原始 JSON 字段定义）

- `rto_calculation_basis`：`本次演练墙钟总耗时 total_ms（started_at -> finished_at）`；`rto_seconds` 为总耗时取整秒（1839 ms→2 s；3916 ms→4 s）。
- `rpo_calculation_basis`：`备份 created_at -> 演练开始时刻(started_at) 的实测数据年龄`。
- `rpo_note`（原文）：`RPO 以备份 created_at 至本次演练开始时刻的数据年龄实测；生产故障真实数据丢失范围需结合异地备份与故障时间复核`。
- 检核：`10:30:54 - 10:30:28 = 26s`（记录 28 s，含秒级/取整差异），`12:41:09 - 12:40:56 = 13s`（记录 17 s）；原始 JSON 已记录 `rpo_seconds_measured` 与 `backup_created_at`/`started_at`，本报告不修改原始值，仅指出系“备份时间 → 演练开始”的数据年龄，**不是业务写入中断后的真实丢失窗口**。

## 4. 为什么两组数值不同（结论）

1. **源库/数据规模不同**：103026 为升级演练库（8 纪念人物、2 档案），124054 为合成规模库（6215 人物、3212 档案、500 AI 工作流、5001 通知）。
2. **备份大小不同**：119.4 MB vs 120.9 MB（uploads 118.9 vs 120.5 MB）。
3. **演练时间点/代码基线不同**：`9029a49` vs `cb96625`（两者均为文档/修复后的连续演练批次；核心恢复脚本未变）。
4. **RPO 由备份时间与演练开始时间的间隔决定**，受两次人工操作间隔影响（28 s vs 17 s），不是系统性能差异。
5. 两次均为**本机单实例、本地磁盘、合成数据**；均不构成生产 RTO/RPO 承诺。

## 5. 其他 G3 指标口径复核

| 指标 | 已有值 | 口径/来源 | 局限 |
|---|---|---|---|
| 单请求基准 | overview 9.66 ms/69q（large=1000 节点/家族）；myMemory 2.31 ms/19q；todos 1.02 ms/8q；search 2.18 ms/8q | `tests/performance/v320_workbench_benchmark.php`（CLI 单进程） | 非 HTTP；无网络/FPM/Nginx/TLS；数据为本地合成 |
| 并发探针（一次性脚本 `/tmp/opencode/perf_probe.php`，未入库） | 8 并发 p95 24.69–39.12 ms，错误 0，墙钟 0.222 s | CLI 多进程直调 Service | 仅 8 并发、秒级；无 p50/p99、吞吐量、CPU/内存/DB 连接/慢查询；未做 L1–L5（10/30/50/100 × 10–15 min） |
| 历史基准（`V3.2.0_PERFORMANCE_REPORT.md`） | overview 16.58 ms 等 | 另一轮 CLI 基准 | 数值差异为运行波动；查询数一致（69/19/8/8）；不构成冲突 |
| CI 负载矩阵 | 4 tests + 2 load-matrix（1/2/4/8 worker × 100–1000 任务 + 30 分钟崩溃注入）success（Run `50470162022`） | GitHub Actions | Worker 队列吞吐/一致性/崩溃恢复；非 HTTP 业务压测 |
| 备份恢复 | 上述两组；`HASH_MISMATCH` 注入 1715 ms 被 `E_FILE_HASH` 精确检出；`restore-check` exit 0 | 本地合成 | 非生产网络/存储 |
| 磁盘/上传容量 | 本机剩余 ~9.17 GB；uploads 44 MB/backup | `doctor`/实测 | 非生产容量规划 |

## 6. 尚未具备的证据（G3 不能升 PASS 的原因）

- 生产等价环境（Nginx+PHP-FPM+HTTPS+独立 DB+独立存储）上的 HTTP 业务压测（登录、人物、档案、文件上传等），含 p50/p95/p99、吞吐量、错误率。
- 并发分级 L1–L5 与持续时间要求（10/30/50/100 并发 × 10–15 分钟，或负责人批准的容量目标）。
- 主机/数据库指标：CPU、内存、磁盘、DB 连接数/峰值、慢查询、Worker 队列积压、存储读写性能。
- 不同数据集规模（小/中/大/生产等价）的对照。
- 生产规模（真实数据量/网络存储/多实例）的 RTO/RPO 与恢复后完整性复核。
- 生产等价环境故障恢复演练（DB/Worker/队列/存储/备份失败）与告警。

## 7. 结论

- **G3：CONDITIONAL PASS（维持）**。
- 统一口径：两组 RTO/RPO 分列保留（103026：RTO 1839 ms / RPO 28 s；124054：RTO 3916 ms / RPO 17 s），不取较优值；报告中引用必须同时注明备份 ID、源库与数据规模。
- 生产等价环境就绪后按第 6 节补测，方可评估升 PASS。
