# 34 · G3 容量与灾备证据复核

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`096f140194407dc5a496e1acb0b3a849e47339a5`
- 执行工具：OpenCode（只读复核既有报告/原始证据/CI 记录；本轮未重跑性能测试）
- 复核对象：`08_PRODUCTION_LOAD_TEST.md`、`09_CAPACITY_AND_BOTTLENECK_ANALYSIS.md`、`10_PRODUCTION_SCALE_DR_DRILL.md`、`docs/reviews/V3.2.0_PERFORMANCE_REPORT.md`、CI Run `50470162022`

---

## 1. 结论

**G3 维持 CONDITIONAL PASS**。已有证据覆盖本地合成规模基准、8 并发 CLI 探针、CI 负载矩阵（Worker 任务吞吐 + 30 分钟崩溃注入）和合成规模备份恢复演练；**没有生产等价环境性能证据**，也没有 HTTP 层并发/延迟/吞吐/SLA 分级（L1–L5）证据。按任务书 §7，不得将 G3 提升为 PASS，也不得把合成结果表述为生产容量已验证。

## 2. 证据分层与判定

| 层级 | 是否具备 | 内容 | 结论 |
|---|---|---|---|
| 1. 本地合成负载 | 具备 | 基准（`tests/performance/v320_workbench_benchmark.php`，`jidian_test_perf_v320`）、8 并发 CLI 探针、备份恢复演练 | 仅作本地参考 |
| 2. CI 自动化负载 | 具备 | CI Run `50470162022`（与 `50466663545`）两组 `load-matrix` success：1/2/4/8 Worker × 100/200/500/1000 任务 + 30 分钟长跑含 Worker 崩溃注入；`four_matrix_ci` / `capacity_long_running` / `worker_crash_recovery` 在 `release_gate` 技术项为 PASS | 证明 Worker 队列/租约/崩溃恢复与 4 测试矩阵可用；不是 HTTP 业务压测 |
| 3. 生产等价环境负载 | **缺失** | 无生产等价主机、无真实 PHP-FPM/Nginx、无生产级数据规模、无 HTTP 压测工具（本机无 `wrk`/`ab`/`hey`/`k6`） | **BLOCKED（G3 不能升 PASS）** |
| 4. 真实生产负载 | **缺失** | 禁止对生产施压，也没有生产访问 | 不适用/未验证 |

## 3. 已有数据复核

### 3.1 本地合成数据规模（`jidian_test_perf_v320`）

| 项 | 值 |
|---|---|
| 库大小 | 32.78 MB（106 表，`schema_migrations` 最大 `20261218_001`） |
| persons | 1216 |
| family_persons | 6215 |
| families | 104 |
| person_relationships | 50005 |
| archives | 3212 |
| ai_workflows | 500 |
| notifications | 5001 |

> 注：该库由 `bin/seed-performance.php` 种子 + 基准脚本生成；`check-person-integrity` 报告 4750 条缺 `person_id` 属种子绕过 services 的合成形态（见 `18` 报告），不影响性能数据，但该库不能被当作完整性通过样本。

### 3.2 仓库基准（`docs/releases/v3.2.0/08_PRODUCTION_LOAD_TEST.md` §4，引自上一轮实测）

| 规模（每家族节点） | overview | myMemory(50) | todos | search |
|---|---|---|---|---|
| large=1000 | 9.66 ms / 69 query | 2.31 ms / 19 query | 1.02 ms / 8 query | 2.18 ms / 8 query（total 120） |
| medium=200 | — | 1.22 ms / 13 query | 0.95 ms / 8 query | 1.47 ms / 8 query |

- `docs/reviews/V3.2.0_PERFORMANCE_REPORT.md` 中另一次基准运行记录为 large：overview 16.58 ms / 69 query、myMemory 5.86 ms / 19 query、todos 2.04 ms / 8 query、search 2.45 ms / 8 query。两次运行时间不同、数值不同但查询数一致（有界常数级，无 N+1 放大），不构成结论冲突；本报告以近期 `08` 记录为准并保留差异说明。
- 基准为 CLI 单进程单请求测量，**不是 HTTP 端到端延迟**（不含网络、PHP-FPM、Nginx、TLS）。

### 3.3 并发探针（一次性 CLI 脚本 `/tmp/opencode/perf_probe.php`，未入库）

| 并发 | 每进程 mean | p95 | 错误 | 墙钟 |
|---|---|---|---|---|
| 1（20 轮） | 8.09 ms | 8.63 ms | 0 | — |
| 4（各 10 轮） | 9.98–13.61 ms | 16.61–23.49 ms | 0 | 0.171 s |
| 8（各 10 轮） | 14.09–18.73 ms | 24.69–39.12 ms | 0 | 0.222 s |

- 调用内容：`WorkbenchService::overview + myMemory(50) + todos + FamilySearchService::search(q='PERF-', scope=all)`。
- **局限**：CLI 多进程直调 Service，未经过 HTTP/鉴权/中间件；仅 8 并发、持续时间为秒级；无 p99、无吞吐量（req/s）、无 CPU/内存/DB 连接数/慢查询采集；未覆盖登录、人物详情、档案详情、纪念馆详情、AI 任务查询、贡献记录、文件上传等关键 HTTP 接口；未覆盖 L1–L5（10/30/50/100 并发 × 10–15 分钟）。

### 3.4 备份与恢复（合成规模）

| 项 | 值 | 证据 |
|---|---|---|
| 备份 | `storage/backups/20261218-124054`（database 12,078,441 B；uploads 44,281,293 B；verifications 19,796 B；AES-256-GCM + manifest HMAC） | `docs/reviews/evidence/v3.2.0/restore-drill-20261218-124054-perf-PASS.json` |
| 恢复演练 | PASS 9/9 阶段；RTO 3916 ms（目标 14400 s）；RPO 17 s（目标 86400 s） | 同上 |
| 故障注入 | `HASH_MISMATCH` → `E_FILE_HASH` 精确检出（1715 ms），源备份未篡改 | `restore-drill-inject-HASH_MISMATCH-FAIL.json` |
| restore-check | exit 0，4 产物 sha256/bytes 全匹配 | `restore-check-20261218-124054.txt` |

- **局限**：32.78 MB 合成库、本机单实例、本地磁盘；真实生产数据规模、网络存储、真实对象存储、多实例下的 RTO/RPO 未验证。

### 3.5 CI 负载矩阵（Run `50470162022`）

| Job | 内容 | 结果 |
|---|---|---|
| `load-matrix (8.4, mysql:8.4)` | 1/2/4/8 worker × 100/200/500/1000 任务；30 分钟长跑 + Worker 崩溃注入 + 租约恢复；`Collect load evidence` | success |
| `load-matrix (8.5, mariadb:11)` | 同上 | success |

- 这些是 Worker 任务吞吐/一致性/崩溃恢复测试，不是 Web/API 并发性能测试。

## 4. 生产准入要求对照

| 要求 | 现状 | 判定 |
|---|---|---|
| HTTP 层并发与延迟（p50/p95/p99、错误率、吞吐） | 无 HTTP 压测工具/脚本/数据 | 缺失 |
| 并发分级 L1–L5 | 仅 8 并发 CLI 短时探针 | 缺失 |
| 生产规模数据与资源（同 PHP/DB/Web/缓存/存储接口） | 无生产等价环境 | 缺失 |
| Worker 队列积压指标 | CI 覆盖队列吞吐/崩溃恢复；但无持续队列长度/积压监控压测数据 | 部分 |
| 数据库连接池/连接数、CPU、内存、磁盘、慢查询 | 未采集 | 缺失 |
| 存储读写性能（真实对象存储） | G4 BLOCKED | 缺失 |
| 备份恢复 RTO/RPO 生产规模 | 仅本地合成规模 | 缺失 |
| 性能验收参考目标（p95 ≤ 800 ms / 聚合 ≤ 1500 ms / p99 ≤ 2000 ms / 错误率 ≤ 0.5% / 0 一致性错误等） | 本地 CLI 基准远低于目标；但非 HTTP 测量 | 不能据此判定达标 |

## 5. 结论与建议

- **G3 = CONDITIONAL PASS**（保持，不升级）。核心限制：缺少生产等价环境 HTTP 压测、容量分级与生产规模灾备实测。
- 建议（不在本任务实施）：补充 HTTP 并发压测脚本（如 curl-multi/k6）与 CI 档位；采集主机/DB 指标与慢查询；获取生产等价环境后执行 L1–L5 分级与生产规模 RTO/RPO 演练；与业务确认 SLA 目标。
