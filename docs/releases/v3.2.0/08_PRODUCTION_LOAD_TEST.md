# 08 · 生产规模并发与性能验证

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 执行工具：OpenCode（本地 PHP 8.4 CLI 多进程 + 既有性能脚本）
- 结论：**CONDITIONAL PASS（本地合成规模实测完成；受本机单实例资源与测试数据规模所限，不能等同生产 SLA）**

## 1. 已有测试能力核查（任务书 §5.1）

| 能力 | 现状 |
|---|---|
| `tests/performance/v320_workbench_benchmark.php` | 单进程基准：`small=10 / medium=200 / large=1000` 每家族节点；输出 overview/myMemory/todos/search 的 ms 与 query 数 |
| `bin/seed-performance.php` | 规模种子（`--families --persons --relations --archives --notifications --workflows`），仅 `*perf*` 库可运行，幂等 |
| `tests/concurrency/workflow-load-matrix.php` | Worker 池并发（1/2/4/8 worker，100–1000 任务），记录 p50/p95/p99、失败数、不变量、JSON 报告 |
| `tests/concurrency/workflow-long-running.php` | 30 分钟长跑 + Worker 崩溃注入 + 租约恢复 |
| 并发参数 / 持续时间 / 机器可读 JSON | 已有（`--tasks --workers --duration --tag`；JSON 落盘） |
| HTTP 层并发压测（并发用户、请求延迟分布、错误率） | **无现成脚本**（仓库仅有 CLI/Worker 级并发）；本轮未新建压测产品，采用一次性只读 CLI 并发探针 |
| CPU / 内存峰值 / DB 连接峰值 | 未采集（本机工具缺失：`wrk`/`ab`/`hey` 均未安装） |

## 2. 测试环境

| 项 | 值 |
|---|---|
| PHP | 8.4.29 (cli) |
| 数据库 | MariaDB 11.8.9（本地 127.0.0.1:3306） |
| 运行模式 | 本机 CLI 多进程（非 PHP-FPM/Web 服务器；HTTP 场景未覆盖） |
| 机器 | 16 核，15 GiB 内存（含其它任务运行中） |
| 数据规模（合成） | `jidian_test_perf_v320`：persons 1216、family_persons 6215、families 104、person_relationships 50005、archives 3212、ai_workflows 500、notifications 5001；库大小 32.78 MB |

**资源差异声明**：测试在本机单实例、无网络延迟、无反向代理、合成数据（1216 persons / 50k relations）条件下执行；与生产硬件、真实数据分布、多实例部署存在差异。

## 3. 业务场景覆盖

| 场景 | 覆盖方式 | 结果 |
|---|---|---|
| 登录与会话校验 | `POST /api/v1/auth/token`（demo 账号） | 可用（见 13 报告 E2E） |
| 个人工作台 `/api/v1/me/overview` | `WorkbenchService::overview()` 基准 + 并发探针 | 已测 |
| 个人记忆列表 | `WorkbenchService::myMemory($owner, 50)` | 已测 |
| 待办 | `WorkbenchService::todos()` | 已测 |
| 人物搜索 | `FamilySearchService::search(..., ['q'=>'PERF-','scope'=>'all'])` | 已测 |
| 人物详情 / 家族档案列表 / 档案详情 / 纪念馆详情 / AI 任务状态 / 贡献记录 | 通过 13 报告端到端 API 请求覆盖功能正确性；**未纳入并发压测** | 并发未测 |

## 4. 基准结果（`tests/performance/v320_workbench_benchmark.php`）

上一轮实测（`docs/reviews/V3.2.0_PUBLISH_GATE_CLOSURE.md` §4.2，本轮未重跑代码无变化）：

| 规模（每家族节点） | overview | myMemory(50) | todos | search |
|---|---|---|---|---|
| large=1000 | 9.66 ms / 69 query | 2.31 ms / 19 query | 1.02 ms / 8 query | 2.18 ms / 8 query（total 120） |
| medium=200 | — | 1.22 ms / 13 query | 0.95 ms / 8 query | 1.47 ms / 8 query |

查询数为有界常数级，未见 N+1 放大。

## 5. 并发探针（上一轮一次性脚本 `/tmp/opencode/perf_probe.php`，未入库）

每轮调用 `WorkbenchService::overview + myMemory(50) + todos + FamilySearchService::search(q='PERF-', scope=all)`：

| 并发 | 每进程 mean | p95 | 错误 | 墙钟 |
|---|---|---|---|---|
| 1（20 轮） | 8.09 ms | 8.63 ms | 0 | — |
| 4（各 10 轮） | 9.98–13.61 ms | 16.61–23.49 ms | 0 | 0.171 s |
| 8（各 10 轮） | 14.09–18.73 ms | 24.69–39.12 ms | 0 | 0.222 s |

本轮因脚本未入库且未改动业务代码，未重跑；原始数值引用自上一轮报告（已在仓库 `docs/reviews/V3.2.0_PUBLISH_GATE_CLOSURE.md` 归档）。

## 6. 性能验收参考目标对照（建议目标，非合同 SLA）

| 指标 | 参考目标 | 实测（本地合成） | 判定 |
|---|---:|---|---|
| 普通查询 API p95 | ≤ 800 ms | 基准 2–10 ms；8 并发 p95 ≤ 39 ms | 达标（本地） |
| 复杂聚合 API p95 | ≤ 1500 ms | overview 9.66 ms | 达标（本地） |
| 普通查询 API p99 | ≤ 2000 ms | 未采集 p99（CLI 探针仅 mean/p95/max） | 未测 |
| 请求错误率 | ≤ 0.5% | 0 | 达标（本地） |
| 数据一致性错误 | 0 | 0（并发轮无错误） | 达标 |
| 未授权访问成功数 | 0 | 0 | 达标（见 13 报告权限旅程） |
| 数据库连接泄漏 | 0 | 未采集 | 未测 |
| PHP 致命错误 | 0 | 0 | 达标 |

## 7. 并发分级与结论

| 级别 | 并发 | 持续时间 | 状态 |
|---|---:|---:|---|
| L1 | 10 | 10 分钟 | 未按要求时长执行（仅有 8 并发短时探针） |
| L2–L5 | 30–100+ | 15 分钟 | **未执行**（本机与脚本不具备 HTTP 层并发压测工具；未对生产施压） |

**结论**：本地合成规模下的单请求基准与 8 并发短时探针通过，无错误、无 N+1；**未达到任务书要求的 10/30/50/100 并发 × 10–15 分钟 HTTP 业务压测**。该差距属于测试工具与环境限制，记为 CONDITIONAL PASS 的限制项，不宣称生产容量已验证。

## 8. 未解决问题

1. 无 HTTP 层并发压测工具与脚本（需引入 `wrk`/`k6`/curl-multi 脚本并接入 CI）。
2. 未采集 CPU/内存/DB 连接峰值/慢查询。
3. 未在 PHP-FPM + Nginx + 多实例 + 真实规模数据下压测。
4. 除工作台/搜索外，其余 8 个 API 场景未纳入并发压测。

## 9. 是否影响发布

**影响 G3（生产规模负载未按目标分级完成）**。建议下版本补充 HTTP 并发压测工具与 CI 矩阵；本轮结论不升级为生产 SLA 通过。
