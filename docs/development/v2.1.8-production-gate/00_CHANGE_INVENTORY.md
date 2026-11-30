# v2.1.8 后续专项：修改文件与核心变更清单

基准：分支 `fix/v2.1.8-release-reliability`，文档提交 `1852190`，验证 SHA `046e6b07a856894220b854fbecdfaf9875fa7c8a`，Tag `v2.1.8` 未修改。
新分支：`fix/v2.1.8-production-gate-hardening`。本轮不合并 main、不创建 Release、不部署生产。

## 新增文件

| 文件 | 核心内容 |
| --- | --- |
| `app/Release/ProductionDrillEvidence.php` | 变更审批与生产演练证据验证器。严格必填字段/类型/带时区 ISO8601；变更单格式、审批状态与时效；窗口顺序与演练落窗；结果必须为 success；环境隔离；`evidence_hash` 重算匹配；HMAC-SHA256 签名校验（密钥仅从受控环境读取，缺失即 NOT_VERIFIED）；`evidence_id` UUID v4 与登记簿查重；仓库/版本/SHA 绑定；Tag 上下文禁止生产放行。 |
| `app/Release/ProductionPreflight.php` | 只读生产发布前预检：配置、数据库连通、迁移状态、存储权限与空间、隔离临时上传探针、PHP 版本/扩展、Worker PID、cron、Provider、HTTPS、管理员、备份清单、日志、部署 SHA。无法真实验证项返回 NOT_VERIFIED，不写业务数据。 |
| `bin/production-evidence.php` | 受控证据签发工具：有密钥才签发；字段全量校验、哈希/签名生成、审计登记簿查重与写入；缺密钥/非法字段/重复证据非零退出。 |
| `bin/production-preflight.php` | 受控只读预检工具：生成绑定 SHA 的预检报告，非 PASS 非零退出。 |
| `tests/integration/v218-production-gate.php` | 24 项新增测试：审批/窗口/演练/签名/哈希/SHA/版本/重复 ID/环境混淆/Tag 上下文/时区边界/落盘篡改/三态判定/SIGKILL 后真实回收与重新领取/数据库不可用/磁盘不可写/受控签发工具正负向。 |
| `docs/development/v2.1.8-production-gate/*.md` | 本轮交付报告。 |

## 修改文件

| 文件 | 核心变更 |
| --- | --- |
| `app/Release/ReleaseIdentity.php` | `verdict()` 保留原三态模型，新增独立 `change_request`/`production_window`/`drill_evidence`/`production_preflight` 状态聚合；任一 FAIL → NO_GO，未验证 → CONDITIONAL_GO；`production_ready` 仅由完整 GO 决定；新增 `authorizesProduction()` 作为下游唯一放行判定入口；旧调用方仅传 `production_window` 时语义不变。 |
| `app/Release/EvidenceReport.php` | 状态四态新增 `NOT_APPLICABLE`；PASS/NOT_APPLICABLE 才允许空 `failure_reasons`，FAIL/NOT_VERIFIED 必须有原因。 |
| `bin/release-gate.php` | 移除“变更单号/时间非空即 PASS”逻辑；新增 `change_request`、`production_window`、`drill_evidence`、`production_preflight` 检查；演练 SHA/版本/仓库绑定失败升级 `release_sha_binding=FAIL`；报告新增 `ci_run_id`/`tag`/四矩阵/容量/崩溃/备份/审批/演练/预检/未验证项/`release_authorized`；新增 `--require-go`（非 GO 退出码 2）供下游阻断；NO_GO 退出码 1；不创建 Tag/Release。 |
| `tests/run.php` | 新增 `[v2.1.8 生产门禁专项测试]` 区块并引入新测试文件；原有测试全部保留。 |
| `.github/workflows/ci.yml` | workflow_dispatch 输入改为受控签名证据/预检报告路径（旧非空字符串输入移除）；gate 步骤注入受控密钥 `PRODUCTION_EVIDENCE_HMAC_KEY`（普通 PR 无密钥 → NOT_VERIFIED）；保留四矩阵、容量、备份恢复与所有原门禁。 |
| `app/Release/ProductionPreflight.php` | Provider 连通性改为仅在显式探针授权时做真实 TCP 探测；未授权保持 NOT_VERIFIED，避免配置存在即 PASS。 |

## 明确未改范围

- v2.1.8 已验证的轮次 UUID、Worker 崩溃注入、四矩阵证据、容量长跑、备份恢复逻辑未重写。
- `v2.1.8` Tag、main 分支、GitHub Release、生产数据与生产环境未触碰。

## 数据库与并发一致性影响

- 本轮不新增数据库迁移、不改变表结构、不增加业务写入。
- 新增 SIGKILL 测试在 `jidian_test` 隔离库创建临时家族/工作流，退出时清理；Worker 领取与租约回收仍走既有 `claimStrict()`/`recoverExpired()` 事务逻辑。
- 审批证据登记簿只读（`storage/logs/v218/production-evidence-registry.jsonl`），不写业务数据；签名密钥只存在于进程环境。
