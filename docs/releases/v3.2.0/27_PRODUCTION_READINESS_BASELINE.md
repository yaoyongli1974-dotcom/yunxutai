# 27 · v3.2.0 生产准入基线与历史验收证据核验

- 执行时间：2026-12-19（+08:00）
- 执行工具：OpenCode（只读 Git / 文件 / GitHub Actions 核验）
- 基线版本：v3.2.0
- 分支：`audit/v3.2.0-release-readiness`

---

## 1. Git 基线（本轮 T01 执行前核验）

| 项 | 值 |
|---|---|
| 当前分支 | `audit/v3.2.0-release-readiness` |
| 本轮起始本地 HEAD | `096f140194407dc5a496e1acb0b3a849e47339a5` |
| 本轮起始远程验收分支 HEAD | `06d688c5332f28b6d5e6afe167db66081f756700` |
| 本地领先远程差异 | 1 文件：`docs/releases/v3.2.0/26_FINAL_HEAD_CI_VERIFICATION.md`（+98，纯文档） |
| `origin/main` | `64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`（未变更） |
| 工作区（推送前） | clean |
| 推送结果 | 普通 fast-forward `06d688c..096f140`，exit 0；推送后本地 = 远程 = `096f140` |
| 代码最后变更提交 | `3028060`（`chore(release): 统一 v3.2.0 版本常量…`）；`3028060..096f140` 全部为 `docs/` 纯文档变更（`git diff --name-only 3028060..HEAD \| grep -v '^docs/'` 无输出） |

## 2. 验收材料清单核验（`docs/releases/v3.2.0/`）

- 27 份 Markdown：`00_GIT_BASELINE.md` … `26_FINAL_HEAD_CI_VERIFICATION.md`（全部存在、非空）。
- 3 份原始证据（`evidence/`）：
  - `alert-drill-20261219-result.json`（2,630 B，JSON 合法）
  - `alert-drill-20261219-webhook-sink.jsonl`（8 行，逐行 JSON 合法，全部 `sig_ok=true`）
  - `integrity-perf-v320-4750-raw.json`（974 B，JSON 合法）
- 本轮新增：`tools/g1_real_snapshot_drill.sh`、`tools/g4_real_object_storage_check.php`（验证脚本模板）、`27`–`37` 报告。

## 3. CI Run 与 SHA 交叉核验（GitHub Actions 实际记录）

`gh run list --branch audit/v3.2.0-release-readiness --limit 12`：

| Run ID | 对应 SHA | 事件 | 结论 | 备注 |
|---|---|---|---|---|
| `50470162022` | `06d688c` | workflow_dispatch | failure（6/7 success + release_gate exit 2） | 26 报告；技术矩阵全通过 |
| `50466663545` | `6e27f6e` | workflow_dispatch | failure（6/7 success + release_gate exit 2） | 25 报告 |
| `50230847660` | `7d8e01a` | workflow_dispatch | failure（6/7 success + release_gate exit 2） | 23 报告等 |
| `50225567744` | `cb96625` | workflow_dispatch | failure | 历史 |
| `50212981273` | `3028060` | workflow_dispatch | failure | 历史 |
| `50205452467` | `9029a49` | workflow_dispatch | failure | 历史 |
| `50203161639` | `0f5cd8b` | workflow_dispatch | failure | 历史 |
| `50194835589` | `73e4e92` | workflow_dispatch | failure | 历史 |
| `50172289725` | `22942d9` | workflow_dispatch | failure | php8.5 两矩阵失败，已由 `73e4e92` 修复 |

核验结论：

- 文档中的 SHA、Run ID、测试数量（本地 592/0；CI 四测试矩阵 + 两负载矩阵 success）与 `gh` 记录一致。
- 当前最终 HEAD `096f140` **没有**自己的远程 CI run；其代码状态与 `06d688c`（Run `50470162022`）完全相同（仅多 26 号报告的纯文档提交）。26 报告已明确记录“不循环追求每份 CI 报告自身有专属 CI”。**不将 `50470162022` 表述为 `096f140` 的 CI 结果**。
- `release_gate` 在 `50470162022` 的真实结果为 `CONDITIONAL_GO`（`production_ready=false, release_authorized=false`），exit 2；未改写成 GO。

## 4. 证据类型区分（本地 / CI / 合成 / 真实）

| 证据 | 类型 | 位置 |
|---|---|---|
| 本地全量集成测试 592 通过 / 0 失败（HEAD `71c5a9c`，代码与当前相同） | 本地自动化（真实执行，本地 PHP 8.4 + MariaDB 11） | `19_FINAL_HEAD_REGRESSION_REPORT.md`、`docs/reviews/evidence/v3.2.0/php-test-suite-summary.txt` |
| PHPStan level 5 `[OK] No errors`、`migrate-v2 --status`、`doctor`、`check-person-integrity`（本地测试库） | 本地自动化 | `19`、`20` 报告 |
| CI Run `50470162022`（4 测试矩阵 PHP 8.4/8.5 × MySQL 8.4/MariaDB 11 + 2 负载矩阵 + 备份恢复演练） | 真实远程 CI（GitHub Actions） | `26_FINAL_HEAD_CI_VERIFICATION.md` |
| 备份恢复演练（`20261218-103026`、`20261218-124054`；RTO 3916 ms / RPO 17 s） | **本地合成数据** | `10` 报告 + `docs/reviews/evidence/v3.2.0/` |
| 工作台基准、8 并发 CLI 探针（p95 ≤ 39 ms） | **本地合成规模** | `08`、`09` 报告 |
| `jidian_upgrade_v320` 升级演练 | **合成 v3.1.0 结构库** | `02`、`03` 报告 |
| 告警闭环 webhook 投递（`evidence/alert-drill-*`） | **本地隔离演练**（webhook sink 在 127.0.0.1） | `14` 报告 |
| G1 真实生产快照升级/回滚 | **不存在**（BLOCKED） | `01`–`04`、`28`、`29` 报告 |
| G4 真实云对象存储 | **不存在**（BLOCKED） | `11`、`30`、`31` 报告 |
| G5 生产等价环境 E2E/告警 | **不存在**（BLOCKED） | `12`、`13`、`32`、`33` 报告 |

## 5. 文档一致性与问题复核

| 项 | 发现 | 处置 |
|---|---|---|
| `15` 文档写“15 份 Markdown”，实际当时为 16 份（00–15） | 计数笔误 | `17` 报告已记录；不改写历史内容，本报告说明 |
| `10` 文档记录的演练 SHA 为 `cb96625`（当前 HEAD 代码相同） | 时间点差异 | `17` 报告已记录“代码相同” |
| `23`/`22` 报告写 G2=NOT_VERIFIED | 当时（`71c5a9c`）无专属 CI | 由 `25`/`26` 报告更新为：`6e27f6e` 与 `06d688c` 已取得专属 CI，技术矩阵通过（G2 = PASS）；当前 `096f140` 为纯文档后继 |
| `release_gate` 结论 | 全部报告均为 CONDITIONAL_GO / 未取得 GO | 一致，无 PASS 膨胀 |
| 本地合成结果是否被写成生产验证 | 未发现；各报告均有“非生产 SLA / 合成数据”标注 | 一致 |

## 6. G1–G5 当前状态（核验后）

| 门禁 | 状态 | 主要证据来源 | 阻塞/限制 |
|---|---|---|---|
| G1 真实 v3.1.0 快照升级与回滚 | **BLOCKED** | 仅合成库 `jidian_upgrade_v320`（integrity ok=true） | `NO_AUTHENTIC_PRODUCTION_SNAPSHOT` |
| G2 最终 SHA 远程 CI | **PASS**（`06d688c` / Run `50470162022`；`096f140` 为纯文档后继无专属 run） | GitHub Actions | 无代码/配置失败；`release_gate` 为 CONDITIONAL_GO |
| G3 生产规模性能与灾备 | **CONDITIONAL PASS** | 本地合成规模 + CI 负载矩阵 | 无生产等价环境、无 HTTP 压测/L1–L5、无生产规模 RTO/RPO |
| G4 真实云对象存储 | **BLOCKED** | 仅本地 fake S3 仿真 | `NO_REAL_OBJECT_STORAGE_CREDENTIALS`；OSS4 签名未实现 |
| G5 生产等价 E2E 与告警 | **BLOCKED** | 本地集成套件 592/0 + 本地告警演练 | 无生产等价主机/真实告警通道；4 类故障无内置告警规则 |
| `release_gate` | **CONDITIONAL_GO**（`production_ready=false`, `release_authorized=false`） | Run `50470162022` | `change_request / production_window / drill_evidence / production_preflight` 均 NOT_VERIFIED |

## 7. 当前运行环境资源核实（只读）

| 检查 | 结果 |
|---|---|
| 云存储环境变量（AWS_/S3_/COS_/R2_/MINIO_/OSS_/ALIYUN） | 无（`env \| grep -iE ...` 无输出） |
| 生产数据库/快照文件 | 未发现（`find / -maxdepth 4` 搜索 snapshot/sql 无结果；无 prod 环境变量） |
| 生产等价主机 / PHP-FPM / Nginx | 本机无 `php-fpm` / `nginx` 可执行文件 |
| 本地 PHP / DB | PHP 8.4.29（CLI）+ MariaDB 11.8.9；无 PHP 8.5、无 MySQL 8.4、无 docker mysql/mariadb 镜像 |
| Docker 运行容器 | 仅 `openim-pg-s1`（postgres:17）、`xm-redis-test`（redis:7）——与本项目无关，不可复用 |
| 本地 .env（脱敏查看） | `APP_ENV=local`、`APP_DEBUG=true`、`APP_URL=http://127.0.0.1:8099`、`MAIL_DRIVER=log`、`AI_PROVIDER=demo`、`REDIS_URL=`、`RATE_DRIVER=mysql` |
| 本地测试库 | `jidian_test_v320` / `jidian_upgrade_v320` / `jidian_test_v320_regress` / `jidian_test_v320_finalcheck`：各 106 表，maxver `20261218_001`；`jidian_test_perf_v320` 为合成规模库（4750 条种子缺 person_id，见 `18` 报告） |

## 8. 结论

T01 **PASS**：v3.2.0 历史验收文档与原始证据完整、SHA/Run 对应准确、无 PASS 膨胀；G1–G5 状态与历史报告一致。**生产准入仍 BLOCKED**（详见 `35`、`36` 报告）。
