# 09 · 容量与瓶颈分析

- 时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 依据：`docs/reviews/V3.2.0_PUBLISH_GATE_CLOSURE.md` §4–§5、`docs/releases/v3.2.0/08_PRODUCTION_LOAD_TEST.md`

## 1. 已实测数据摘要

| 指标 | 值 | 来源 |
|---|---:|---|
| 合成数据规模 | persons 1216 / family_persons 6215 / relations 50005 / archives 3212 / workflows 500 / notifications 5001 | `jidian_test_perf_v320` |
| 库大小 | 32.78 MB | 本轮只读查询 |
| overview 基准（large=1000 节点/家族） | 9.66 ms / 69 query | 上轮 benchmark |
| myMemory(50) | 2.31 ms / 19 query | 上轮 benchmark |
| todos | 1.02 ms / 8 query | 上轮 benchmark |
| search（fulltext + LIKE 回退） | 2.18 ms / 8 query | 上轮 benchmark |
| 8 并发 CLI 探针 p95 | 24.69–39.12 ms，0 错误 | 上轮 perf_probe |
| 备份（含 44 MB uploads） | backup `20261218-124054` | 上轮 |
| 恢复演练 RTO / RPO | 3916 ms / 17 s（目标 14400 s / 86400 s） | `restore-drill-20261218-124054-perf-PASS.json` |

## 2. 瓶颈与风险点（基于代码与实测）

| 风险 | 说明 | 影响 | 建议 |
|---|---|---|---|
| 搜索中文短词（1 字）召回 | MariaDB 11 无 `ngram` 解析器；全文索引仅作为 `OR` 附加条件，短词（如单字）依赖 `LIKE '%q%'` 回退，无法走索引 | 大数据量下 person/archive 搜索 1 字查询全表扫描 | 生产评估 `innodb_ft` 分词或外部检索引擎；至少把 `LIKE` 回退量化（已在任务书 P2 登记） |
| 无 HTTP 层压测脚本 | 仓库缺少并发 HTTP 压测工具；仅有 CLI/Worker 级并发 | 无法给出 API 级 p95/p99、吞吐与连接峰值 | 补 `k6`/`wrk` 或 curl-multi 脚本 + CI 档位 |
| 数据库连接与进程模型 | PHP-FPM per-request 连接，无持久连接池（本地单实例） | 高并发下连接数受 `max_connections` 限制 | 生产按 FPM 子进程数 × 实例数核算连接上限；确认 MariaDB `max_connections` |
| `tests/run.php` 单文件 243 KB | 集成测试全为 DB 依赖，无单元测试隔离 | CI 时间长（约 5 分钟/矩阵）、维护成本高 | 按域拆分（P2） |
| AI 队列吞吐 | Worker 单进程 `--limit=5 --max-runtime=55`（cron）或常驻；8 worker 并发测试 1000 任务 30 分钟通过 | 高并发 AI 任务依赖多 Worker | 生产按队列深度扩容 Worker；已集成 `ai_queue_backlog` 告警 |
| 恢复吞吐 | 44 MB uploads 恢复 864 ms + 数据库导入 2643 ms（合成 32 MB 库） | 真实 10x 以上数据时 RTO 仍远低于 4 小时目标，但需实测 | G3 需在生产等价规模复测 |
| 备份体积 | uploads 44 MB/次备份（本地保留 2 份 88 MB） | 磁盘增长 | 已 `--keep=14` 默认；建议异地同步 `backup-sync.php`（配置项） |

## 3. 未覆盖的容量验证

- L1–L5 分级并发（10/30/50/100 × 10–15 分钟）——未执行。
- CPU / 内存 / DB 连接峰值 / 慢查询统计——未采集。
- PHP-FPM / Nginx / HTTPS / 多实例部署下的端到端吞吐——未测（见 12 报告）。

## 4. 是否影响发布

影响 G3 结论为 **CONDITIONAL PASS**（实测范围有限），不构成代码缺陷；生产发布前需按生产等价环境补测（任务书 §5.5）。
