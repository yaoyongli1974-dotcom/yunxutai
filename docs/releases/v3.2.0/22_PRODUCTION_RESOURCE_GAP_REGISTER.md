# 22 · 生产资源缺口登记（G1–G5）

- 核验时间：2026-12-19（+08:00）
- 核验方式：OpenCode 只读核查（环境变量、网络、Docker 镜像、`storage/`、`deploy/`、`docs/`）

## 1. G1–G5 最终状态

| 门禁 | 内容 | 状态 | 缺失项（阻断原因） |
|---|---|---|---|
| **G1** | 真实 v3.1.0 生产脱敏快照升级与回滚 | **BLOCKED：NO_AUTHENTIC_PRODUCTION_SNAPSHOT** | 真实脱敏快照、表结构/迁移记录、附件/验证文件脱敏副本、快照来源证明、SHA-256、脱敏记录 |
| **G2** | 最终候选 SHA 远程 CI | **NOT_VERIFIED** | 当前 HEAD `71c5a9c` 无专属 CI run（旧 run `50230847660` @ `7d8e01a` 不可继承）；需授权后 `workflow_dispatch` |
| **G3** | 生产规模性能与灾备 | **CONDITIONAL PASS / BLOCKED（生产等价）** | 仅本地合成规模（persons 1216 / relations 50005 / 32.78 MB；8 并发 CLI 探针；RTO 3916 ms / RPO 17 s）；缺生产等价环境、L1–L5 分级并发、HTTP 压测工具/脚本、真实规模 RPO/RTO |
| **G4** | 真实云对象存储 | **BLOCKED：NO_REAL_OBJECT_STORAGE_CREDENTIALS** | 任一真实 Provider（AWS S3 / 腾讯 COS / Cloudflare R2 / 独立 MinIO）的 endpoint/bucket/region/access_key/secret_key/权限策略；OSS 需先实现 OSS4 签名（当前拒绝） |
| **G5** | 生产等价环境 E2E 与告警 | **BLOCKED** | 独立生产等价主机、测试域名+HTTPS、生产等价 DB 实例、真实存储测试桶、测试邮件接收端、独立 Worker/cron、真实告警接收端（webhook 凭据） |

## 2. 逐项所需证据与验收清单

### G1（真实历史数据库升级）
- 所需：真实 v3.1.0 生产数据库脱敏快照（`mysqldump --single-transaction --no-tablespaces`；脱敏 PII 但保留结构与关联分布），或只读副本访问方式；数据库版本/字符集/迁移版本记录；附件/验证文件脱敏副本；快照来源证明/时间/SHA-256/脱敏记录。
- 验收：隔离环境 `jidian_v320_prod_drill`；升级前逐表行数与完整性基线；`migrate-v2 --status`/`doctor` → 升级至 head；前后对账；`check-person-integrity --json` exit 0 failures=0；业务抽样；备份 + 隔离恢复回滚（整库恢复）并记录 RTO/RPO。

### G2（最终 SHA 远程 CI）
- 所需：负责人授权提交本轮文档并推送验收分支；`gh workflow run ci.yml --ref audit/v3.2.0-release-readiness -f profile=full`。
- 验收：当前 SHA 的 run；4 tests 矩阵 + 2 load-matrix 全 success；`release_gate` 技术项 PASS（授权项按是否提供确认/证据决定 `CONDITIONAL_GO` 或 `GO`）；无未解释失败/跳过。

### G3（生产规模性能与灾备）
- 所需：生产等价环境（同 PHP 主版本、同数据库主版本、同 PHP-FPM/Nginx、同连接池/缓存/存储策略、接近生产的数据规模与分布）；明确容量目标。
- 验收：HTTP 层并发分级 L1 10/10min、L2 30/15min、L3 50/15min、L4 100/15min、L5 拐点；记录吞吐、错误率、p50/p95/p99、CPU/内存/DB 连接峰值、慢查询、超时；恢复演练 9/9、RTO ≤ 4h、RPO ≤ 24h（需业务确认）；恢复后完整性检查。
- 本地已有但不充分：`tests/performance/v320_workbench_benchmark.php`（CLI 基准）、`tests/concurrency/workflow-load-matrix.php`（Worker 池并发，含 p50/p95/p99、throughput、load_peak/worker_rss_peak_bytes/db_connections_peak、invariants）、`workflow-long-running.php`（30 分钟长跑 + 崩溃注入）、`bin/seed-performance.php`。**无 HTTP 层压测脚本**（无 `wrk`/`k6`/`ab`/`hey`，无 curl-multi 压测脚本）。

### G4（真实云对象存储）
- 所需：Provider、Endpoint、Bucket、Region、权限策略（最小权限）、测试前缀、access key/secret（仅 Secret/环境变量注入，禁止入 Git/报告）。
- 验收：身份认证；Bucket 访问；上传/大文件上传；下载；HEAD；SHA-256 回读校验；覆盖与重名；私有对象访问拒绝；预签名 URL（若使用）可访问与过期；网络超时；5xx 重试；断点/分片（若实现）；删除安全门；DB 记录与对象位置一致性；故障注入（网络中断/认证失败/Bucket 不存在/对象不存在/SHA 不匹配/5xx/上传超时/下载超时）；凭据撤销后拒绝。
- 现状：`app/Core/ObjectStorage.php` 实现 AWS SigV4（PUT/GET/HEAD/DELETE/预签名 GET）；`StorageBackendService::providers()` 元数据全部 `real_provider_verified=false`、`production_approved=false`；`verifiedProviders()` 为空；阿里云 OSS 被 `E_PROVIDER_SIGNER_UNSUPPORTED` 拒绝。

### G5（生产等价环境 E2E 与告警）
- 所需：生产等价主机/预发环境（`APP_ENV=production`、`APP_DEBUG=false`、`APP_URL=https://…`、独立 `APP_KEY`、`BACKUP_ENCRYPTION_KEY`、Secure Cookie、HTTPS）；独立演练 DB；真实存储测试桶；测试邮件接收端；禁用支付；独立 Worker 与 cron/systemd timer；真实告警接收端（`ALERT_CHANNEL=webhook` + URL + secret）。
- 验收：
  - 端到端旅程 A–F（个人记忆、家族人物、合并与撤销、档案与对象存储、AI Worker、权限与隐私矩阵）；
  - 故障恢复：Web 停止、Worker 停止、DB 连接中断、对象存储不可用、磁盘不足、备份失败、定时任务失败 → 识别/日志/错误不伪装成功/恢复后不重复副作用/无静默丢失/审计记录；
  - 告警：Web 不可用、DB 连接失败、备份失败、磁盘不足、Worker 持续失败、对象存储不可用、完整性检查失败、迁移状态异常 → 触发/接收/内容/恢复/是否重复/是否丢失（含值班处理流程）。
- 现状：本地隔离演练通过 6 类规则（`disk_low`、`backup_stale`、`database_connection_failure`、`restore_drill_failed`、`lease_expired` 恢复、另有 `worker_heartbeat_stale`/`ai_failure_rate`/`processing_stalled`/`provider_*`/`database_deadlock`/`ai_queue_backlog` 等规则），见 14 报告；**4 项无内置告警规则**（Web 不可用、对象存储不可用、完整性检查失败、迁移状态异常）。

## 3. 环境实际核查结果（本轮）

| 检查 | 结果 |
|---|---|
| 云存储环境变量（AWS_/S3_/COS_/R2_/MINIO_/OSS_/ALIYUN） | 无任何设置 → G4 BLOCKED |
| 生产 DB / 快照文件 | 无；`storage/backups/` 仅有本机合成库备份 `20261218-103026`、`20261218-124054` |
| Docker 可用镜像 | 仅有 `postgres:17`、`redis:7-alpine`、`nginx:1.29-alpine`、`python:3.13-slim`、`hello-world`、无关项目镜像、`gitleaks`；**无 MySQL/MariaDB/MinIO** |
| 本机数据库 | MariaDB 11.8.9；无 MySQL 8.4 |
| 本机 PHP | 8.4.29 only；无 PHP 8.5 |
| 本机压测工具 | 无 `wrk`/`ab`/`hey`/`k6`/`autocannon`/`vegeta` |
| 网络 | 外网可达（`api.github.com` 200），但无生产主机/域名/凭据 |
| 生产等价主机 | 无 |

## 4. 本地产出与 gap 对照（不夸大）

| 已有本地证据 | 可证明 | 不可证明 |
|---|---|---|
| 合成库 `jidian_upgrade_v320` 升级 + 完整性 0 失败 + 幂等 | 迁移脚本在合成结构上可执行、幂等 | 真实生产数据分布/脏数据兼容（G1） |
| 合成规模库 `jidian_test_perf_v320` + benchmark + 8 并发 CLI 探针 | 本地小规模延迟/查询数有界 | 生产并发/SLA/HTTP 层吞吐（G3） |
| 备份 `20261218-124054` 恢复演练 PASS 9/9，RTO 3916 ms / RPO 17 s | 备份/恢复链路在合成规模工作 | 生产规模与生产网络下的 RPO/RTO（G3） |
| fake S3 集成测试（v2.8 存储可靠性） | 本地 S3 协议仿真链路 | 真实云对象存储（G4） |
| 本地/CI 集成套件 592 通过 | 业务逻辑、权限、Web/API/小程序一致性 | 生产等价环境部署/HTTPS/SMTP/短信/微信/Redis/cron 真实链路（G5） |
| 本地 webhook sink 告警演练 | 本地通知链路（签名、去重、恢复） | 生产告警已接通、值班流程（G5） |

## 5. 结论

- G1 **BLOCKED**、G4 **BLOCKED**、G5 **BLOCKED**；G2 **NOT_VERIFIED**；G3 **CONDITIONAL PASS（仅本地合成）**。
- 上述 5 项均需负责人提供真实资源或明确授权后方可解除；本轮未伪造任何生产证据。
