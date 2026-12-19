# 36 · 生产阻塞项与风险登记

- 登记时间：2026-12-19（+08:00）
- 基线 SHA：`096f140194407dc5a496e1acb0b3a849e47339a5`（后续仅文档/工具脚本提交）
- 责任角色说明：`负责人`=项目负责人；`运维`=授权生产/预发运维；`开源执行方`=OpenCode/自动化验收；`研发`=后续版本开发。

| 风险编号 | 风险描述 | 风险等级 | 影响范围 | 真实证据 | 责任角色 | 前置条件 | 解决方案 | 验收标准 | 当前状态 |
|---|---|---|---|---|---|---|---|---|---|
| R-001 | 无真实 v3.1.0 生产脱敏快照，历史数据升级/回滚未在真实数据分布上验证 | **高（阻断 G1）** | 生产数据库升级安全、历史人物/纪念馆/档案关联 | `28`、`29` 报告；`find`/env 检查无快照 | 负责人提供资源；开源执行方执行 | 脱敏快照（含来源/SHA-256/脱敏记录/附件副本）与演练授权 | 按 `37` §1 建隔离库 → 基线 → 备份 → 升级 → 校验 → 恢复演练 | `check-person-integrity` exit 0/failures=0；逐表对账一致；恢复后行数/SHA 一致；RTO≤4h、RPO≤24h（或确认目标） | **BLOCKED** |
| R-002 | 无真实云对象存储凭据/测试桶；所有云厂商 `real_provider_verified=false`、`production_approved=false`；阿里云 OSS4 签名未实现 | **高（阻断 G4）** | 生产对象存储可用性、数据完整性、源删除安全 | `30`、`31` 报告；`StorageBackendService::providers()`；`ObjectStorage` L50–56 | 负责人提供资源；研发（如需 OSS） | 独立测试桶 + 最小权限凭据 + 测试授权（OSS4 需先实现签名） | 按 `37` §3 运行探针与故障矩阵（`tools/g4_real_object_storage_check.php`） | 上传/HEAD/下载/SHA-256/权限/故障注入/删除安全门全部通过；文档回填 | **BLOCKED** |
| R-003 | 无生产等价环境（主机、HTTPS 域名、PHP-FPM/Nginx、SMTP/Redis/真实 AI/测试账号/变更窗口），G5 E2E 未执行 | **高（阻断 G5）** | 生产部署可用性、真实链路、权限边界、会话/HTTPS | `32`、`33` 报告；环境检查无 `php-fpm`/`nginx`；`.env` 为 local 配置 | 负责人提供资源；运维部署 | 生产等价环境 + 独立测试账号 + 批准窗口 | 按 `37` §8/§1 部署并执行旅程 A–F + 故障演练 | `doctor` 无阻断、`production-preflight` 全 PASS、旅程 A–F 业务与权限结果符合预期 | **BLOCKED** |
| R-004 | G3 仅本地合成规模证据：无 HTTP 层压测、无 L1–L5 分级、无 CPU/内存/DB 连接/慢查询/存储读写指标、无生产规模 RTO/RPO | **中（限制 G3）** | 容量规划、SLA 承诺、灾备承诺 | `34` 报告；本机无 `wrk`/`ab`/`hey`/`k6` | 负责人确认 SLA；研发补充压测脚本；运维提供环境 | 生产等价环境 + 压测工具 + 业务 SLA | 补充 HTTP 并发脚本、采集指标、执行 L1–L5 与生产规模恢复演练 | 达到已批准 p95/p99/错误率/一致性目标；生产规模 RTO/RPO 达标 | **CONDITIONAL PASS** |
| R-005 | `release_gate` 缺 4 项发布授权证据（change_request / production_window / drill_evidence / production_preflight），`production_ready=false`、`release_authorized=false` | **高（阻断发布）** | 正式发布授权 | Run `50470162022` 输出；`21`、`35` 报告 | 负责人（授权/窗口/责任人）；运维（预检） | 真实变更单、批准窗口、生产演练证据与预检 | 提供签名证据或将单人确认 `release_operator_confirm=v3.2.0` 用于同一 SHA | `release_gate` verdict=GO、`production_ready=true`、`release_authorized=true` | **BLOCKED / NOT_VERIFIED** |
| R-006 | 4 类故障无内置告警规则（API 5xx、文件存储异常、迁移任务卡住、SHA-256 校验失败）；Cron 未执行仅 doctor 警告；登录异常仅采集未告警；数据库连接数/容量无阈值 | **中** | 生产故障发现与响应时效 | `33` 报告 §2 | 运维（外部探针/平台告警）；研发（后续版本规则） | 生产告警接收端与值班流程 | 外部探针/调度失败告警兜底；后续版本补充规则 | 12 类故障均能产生可定位的业务告警并送达值班 | **OPEN（G5 内已登记）** |
| R-007 | 本地无 `ALERT_CHANNEL=webhook` 真实接收端；本地告警演练为 127.0.0.1 sink，不能证明生产告警已接通 | **中** | 生产故障通知 | `33` 报告 §3；`14` 报告 | 运维；负责人 | 真实 webhook URL/secret + 测试接收端 | 配置生产通道并执行告警演练 | 触发/接收/恢复通知均到达真实接收端，无丢失/重复 | **未验证（G5 BLOCKED）** |
| R-008 | `jidian_test_perf_v320` 上 `check-person-integrity` 4750 条失败（合成种子绕过 services 写 `family_persons` 缺 `person_id`）；`person_relationships` 50000 行引用含 NULL person_id 行 | **低（非产品缺陷，P3 建议）** | 测试数据可信度；未来 seed 脚本维护 | `18` 报告、`evidence/integrity-perf-v320-4750-raw.json` | 研发（后续） | 无 | 后续版本让 `bin/seed-performance.php` 同步 `persons` 并把关系指向有效人物 | seed 后 `check-person-integrity` failures=0 | **OPEN（P3 建议，未阻断）** |
| R-009 | 历史 P2 项 12 个、P3 项 3 个未关闭（数据权利仅 Web、小程序高级 UI、控制器重复、搜索无分页/结果上限、生产压测/真实云/RPO-RTO、nginx/php 上限说明、Redis/SMTP/短信/微信链路等、同族重复身份唯一约束、`deceased.person_id` 无 FK、anniversaries 通知边界） | **低-中（非阻断）** | 体验、可维护性、部分边界正确性 | `23_V3.2.0_FINAL_TECHNICAL_ACCEPTANCE.md`、`docs/reviews/V3.2.0_RELEASE_FINAL_ACCEPTANCE.md` | 研发（v3.2.1+） | 无 | 纳入后续版本收敛，不扩大本轮范围 | 后续版本关闭并补测试 | **OPEN（非阻断）** |
| R-010 | 文档表述小问题：`15` 文档“15 份 Markdown”笔误（当时 16 份）；`10` 文档演练 SHA 为 `cb96625`（代码相同） | **低** | 审计可读性 | `17`、`27` 报告 | 开源执行方（已记录） | 无 | 已在 `17`、`27` 记录说明，不改写历史 | 审计可追溯 | **已记录（不阻断）** |
| R-011 | 本地环境无 PHP 8.5/MySQL 8.4、无 Docker MySQL/MariaDB 镜像；本地回归仅 PHP 8.4 + MariaDB 11 | **低** | 本地矩阵覆盖 | `19`、`27` 报告 | 开源执行方 | 远程 CI（已有） | 依赖 CI 四矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）覆盖 | 远程 CI 四矩阵 success | **已由 CI 覆盖** |
| R-012 | 当前 HEAD（纯文档提交）无专属 CI run；`release_gate` 绑定的技术证据对应代码 SHA `3028060` 之后未变的代码，但最终文档 SHA 未逐一重跑 | **低** | 审计严谨性 | `26`、`27` 报告 | 开源执行方；负责人 | 如需可再触发一次 `workflow_dispatch` | 如需：对最终 SHA 再触发 `profile=full`（不循环追求每份报告） | 最终 SHA 有专属 run 且技术矩阵通过 | **已说明（非代码风险）** |
| R-013 | `release_gate` 单人确认路径（`--operator-confirm == release_tag`）把 4 项审批/演练/预检标记 PASS；该路径为流程确认而非真实生产演练证据 | **低-中（流程风险）** | 发布治理 | `07`、`21` 报告；`bin/release-gate.php` L468–477 | 负责人 | 仅负责人可确认 | 若使用该路径，应同时书面登记未执行生产演练的风险；技术要求项仍必须真实 PASS | 发布决策留痕 | **设计内行为，未使用** |

## Phase 1 增补（2026-12-19 晚）

- **R-003 环境事实更正（增补，不改写原文）**：本机实测已安装并运行 Nginx master 与 php-fpm 8.4 master（系统服务），但未配置本项目 vhost/HTTPS，`.env` 仍为 `APP_ENV=local`/`APP_DEBUG=true`/`APP_URL=http://127.0.0.1:8099`，未以生产模式接入应用；故 R-003 仍为 **BLOCKED**，详情见 `45` 报告 §2。
- **新增 R-014（中，阻断 G4 推进）**：对象存储 Provider 选型未定且无真实测试桶/凭据；S3/COS/R2/MinIO 仅复用 AWS SigV4 的协议仿真，OSS4 未实现。需负责人按 `38` 报告 §8 完成 Provider 决策并提供测试桶最小权限凭据；解决前 G4 保持 BLOCKED。
- **新增 R-015（中，G1 演练能力差距）**：`tools/g1_real_snapshot_drill.sh` 仅处理数据库 SQL，缺附件/验证文件副本校验、升级前后逐表结构化对账、业务抽样与回滚编排；需在 Phase 2 补充后，方可用于真实快照演练（`42` 报告 §3）。
- **新增 R-016（低，文档口径）**：`32` 历史报告“本机未安装 nginx/php-fpm”与实际不符，已在 `45` 报告 §2 更正并保留历史原文不改写。
