# 37 · 生产准入操作手册（Operator Runbook）

- 版本：v3.2.0 生产准入 / 发布门禁闭环
- 编写时间：2026-12-19（+08:00）
- 基线 SHA：`096f140194407dc5a496e1acb0b3a849e47339a5` 及之后纯文档提交
- 适用对象：项目负责人、授权运维、发布执行人
- 总原则：**先核实环境、资源、凭证、备份、授权与回滚条件；真实生产数据/真实云破坏性操作/生产部署必须获得负责人明确授权。** 本手册中的命令均在隔离或生产等价环境执行，禁止在未授权情况下指向生产。

> 通用约定
> - `ROOT` = 仓库根目录；`DB_DATABASE` 通过环境变量指定目标库（配置文件默认 `jidian`，**不要直接对生产开发库运行迁移/恢复**）。
> - 所有凭据只通过受控环境变量 / Secret 注入，禁止写入命令历史、报告、Git、`.env.example`、CI 日志。
> - 涉及生产前先检查：`git rev-parse HEAD`、`php bin/doctor.php`、`php bin/migrate-v2.php --status`。

---

## 1. 历史快照升级操作（G1）

- **适用环境**：隔离演练环境（独立库 `jidian_v320_prod_drill`、独立附件目录、关闭外部通知/支付/邮件/生产定时任务；禁止访问生产库）。
- **授权要求**：负责人明确批准真实 v3.1.0 脱敏快照使用与隔离演练。
- **回滚条件**：升级前已执行 `bin/backup.php` 且 `bin/restore-check.php` 通过；整库恢复策略。
- **前置资料**：快照来源证明、数据库版本/字符集、`schema_migrations` 记录、生成时间、SHA-256、脱敏操作记录、附件/验证文件脱敏副本。

```sh
# 1) 校验快照与元数据（只读）
sha256sum /path/v310_prod_sanitized.sql
# 2) 准备隔离环境变量（示例；不要指向生产）
export DB_HOST=127.0.0.1 DB_PORT=3306 DB_USERNAME=... DB_PASSWORD=...
export DRILL_DB=jidian_v320_prod_drill
# 3) 先 dry-run 校验
SNAPSHOT_SQL=/path/v310_prod_sanitized.sql SNAPSHOT_SHA256=<sha256> DRY_RUN=1 \
  sh docs/releases/v3.2.0/tools/g1_real_snapshot_drill.sh
# 4) 经负责人确认后执行隔离演练（脚本内部会：导入→备份→status/doctor→两次 migrate-v2→integrity）
SNAPSHOT_SQL=/path/v310_prod_sanitized.sql SNAPSHOT_SHA256=<sha256> DRY_RUN=0 CONFIRM=YES \
  sh docs/releases/v3.2.0/tools/g1_real_snapshot_drill.sh
```

- **升级前手工基线（必须留档）**：表数量/DDL、`schema_migrations`、逐表行数（`persons/family_persons/families/memorials/deceased/archives/archive_files/person_relationships/person_branch_members/person_memorial_links/archive_person_links/archive_photo_tags/family_event_persons/memory_facts/oral_history_sessions/person_merge_candidates/person_merge_log`）、软删/待审/待绑定/争议数量、外键与逻辑关联完整性、`family_persons.person_id` 空值数量。
- **升级后检查**：
  - `DB_DATABASE=jidian_v320_prod_drill php bin/migrate-v2.php --status`（确认全 applied）；
  - `DB_DATABASE=jidian_v320_prod_drill php bin/check-person-integrity.php --json`（exit 0，failures=0）；
  - 逐表前后对账（差异原因逐项说明）；业务抽样（普通人物、多家族共享人物、已合并/已撤销、软删可恢复、纪念馆/档案/口述历史关联、争议事实）；
  - 记录每个迁移版本耗时与结果，回填 `28`、`29` 报告。

---

## 2. 数据库恢复操作

- **适用环境**：隔离恢复演练环境；真实生产恢复仅在负责人批准的灾难恢复演练/窗口执行。
- **授权要求**：生产库恢复需负责人书面批准与灾难恢复窗口；演练库不得等于当前配置库。
- **回滚条件**：恢复只写隔离目标库或经批准的生产恢复目标；保留原始备份不改动。

```sh
# 1) 备份（生产/预发）
BACKUP_ENCRYPTION_KEY=*** DB_DATABASE=<target_db> php bin/backup.php --keep=14
# 2) 校验备份产物（只读）
BACKUP_ENCRYPTION_KEY=*** php bin/restore-check.php storage/backups/<stamp>
# 3) 隔离恢复演练（目标库必须含 restore_drill）
BACKUP_ENCRYPTION_KEY=*** php bin/restore-drill.php \
  --backup=storage/backups/<stamp> --database=jidian_restore_drill_<date> \
  --restore-dir=/tmp/yunxutai-restore-drill-<date>
# 4) 故障注入验证（仅隔离副本）：HASH_MISMATCH / CORRUPT_BACKUP / MISSING_KEY 等
```

- 要求：`restore-drill` 报告 9/9 阶段 ok；恢复后关键表行数、文件 SHA-256、`doctor`、`migration_status`、业务抽查均通过；记录真实 RTO/RPO。**真实生产恢复操作前必须离线再备份并确认可回退。**

---

## 3. 云对象存储验证操作（G4）

- **适用环境**：独立测试 Bucket 的独立测试前缀（默认 `__g4_drill__/`）；禁止使用生产桶做删除/覆盖测试。
- **授权要求**：负责人提供测试凭据并批准探针操作；凭据经环境变量/Secret 注入。
- **回滚条件**：仅创建/删除本次随机探针对象，不触碰其他对象；异常时保留探针并人工清理（探针前缀可识别）。
- **前置限制**：阿里云 OSS（OSS4 签名）未实现，会被拒绝；不得关闭签名校验绕过。

```sh
php -l docs/releases/v3.2.0/tools/g4_real_object_storage_check.php
# 正向链路：PUT → HEAD → GET(sha256) → verifyObject → 预签名URL(离线) → DELETE → 确认 missing
G4_PROVIDER=s3 G4_ENDPOINT=https://<endpoint> G4_BUCKET=<test-bucket> G4_REGION=<region> \
G4_ACCESS_KEY=*** G4_SECRET_KEY=*** G4_PREFIX=__g4_drill__/ G4_CONFIRM=YES \
php docs/releases/v3.2.0/tools/g4_real_object_storage_check.php
```

- 其他只读工具：`storage-backend-health.php`、`storage-reconcile.php`、`storage-migrate-backends.php --status`、`storage-migrate-backends.php --from=X --to=Y --verify-only`。
- 管理端可在 `/admin/storage-backends` 配置后端并执行探针（`StorageBackendService::test`：写入→HEAD→GET SHA-256→删除）。
- 故障矩阵见 `31_G4_STORAGE_FAILURE_RECOVERY_EVIDENCE.md` §5；结果回填 `30`、`31`。

---

## 4. 文件迁移失败恢复

- **适用环境**：已配置存储池（`storage_backends` 非空）的隔离/生产等价环境；真实生产需负责人批准。
- **授权要求**：`--apply`、删除源对象（`--delete-source --confirm-source-delete`）、`--allow-over-capacity` 均需明确授权。
- **回滚条件**：默认保留源对象；`--cancel` 仅终止未提交归属的任务；归属提交前不删源。

```sh
php bin/storage-migrate-backends.php --status --json                 # 只读汇总
php bin/storage-migrate-backends.php --from=1 --to=2 --verify-only   # 只读校验源/目标内容
php bin/storage-migrate-backends.php --from=1 --to=2 --apply --limit=50          # 推进（默认 dry-run 需 --apply）
php bin/storage-migrate-backends.php --from=1 --to=2 --resume --apply            # 继续未完成任务
php bin/storage-migrate-backends.php --from=1 --to=2 --retry --apply             # 重置 retryable_failed 后重试
php bin/storage-migrate-backends.php --from=1 --to=2 --failed-only --apply
php bin/storage-migrate-backends.php --task=123 --apply --resolve-manual-review=requeue --confirm-manual-review
php bin/storage-migrate-backends.php --task=123 --apply --cancel                 # 安全终止未提交归属任务
```

- 状态机：`pending → source_verified → target_uploaded → target_verified → metadata_committed → [source_cleanup_pending] → completed`；失败态 `retryable_failed` / `manual_review_required` / `skipped`；源清理独立 `source_cleanup_status`。目标未读回校验通过前绝不更新归属、绝不删源。

---

## 5. Worker 故障处理

- **适用环境**：生产/生产等价环境；授权按操作级别（重启/查日志无需破坏性操作；修改配置需运维授权）。
- **授权要求**：生产重启/停止 Worker 需运维按变更流程操作。
- **回滚条件**：Worker 租约过期可被其他 Worker 回收（`lease_expired`），重启无重复执行副作用（幂等键/租约 fencing）。

```sh
sh deploy/ai-workflow-worker.sh status
sh deploy/ai-workflow-worker.sh start
sh deploy/ai-workflow-worker.sh stop
tail -n 100 storage/logs/ai-workflow-worker.log storage/logs/ai-workflow-worker-daemon.log
php bin/ai-workflow-reconcile.php          # 收敛租约过期/悬挂工作流
php bin/doctor.php                          # 检查 AI 队列与 worker 日志
```

- 告警规则：`worker_heartbeat_stale`、`lease_expired`、`ai_queue_backlog`、`ai_failure_rate`、`provider_timeout_rate`、`processing_stalled`；`alert-dispatcher` 默认数据库状态机 + Outbox。定时任务检查见 `deploy/systemd/*.timer` / `deploy/crontab.example`。

---

## 6. 备份失败处理

- **适用环境**：生产/生产等价环境；授权按变更流程。
- **授权要求**：手工触发 `.bin/backup.php` 为只读源+写备份目录；清理旧备份需运维授权。
- **回滚条件**：已有可用更早备份；`--keep` 保留策略防止全部清除。

```sh
tail -n 50 storage/logs/cron-backup.log
cat storage/logs/cron-backup.last
BACKUP_ENCRYPTION_KEY=*** php bin/backup.php --keep=14
BACKUP_ENCRYPTION_KEY=*** php bin/restore-check.php storage/backups/<latest>
php bin/doctor.php
```

- 检查：磁盘空间、`storage/backups` 可写、`BACKUP_ENCRYPTION_KEY` 已配置、`cron-backup.log` 中 FAIL 行（失败时 `cron-run.sh` 调 `alert-dispatcher` 触发 `backup_stale`）。**不得删除最近一次可用备份。**

---

## 7. 监控告警处理

- **适用环境**：生产/生产等价环境；真实接收端需配置 `ALERT_CHANNEL=webhook` + URL/secret（Secret 注入）。
- **授权要求**：重投/关闭告警需带 `--actor`/`--reason`；生产通道配置需运维授权。
- **回滚条件**：清空/改回通道不影响业务；告警状态机在 DB（`alert_states`/`alert_outbox`/`alert_deliveries`），积压可见。

```sh
php bin/alert-dispatcher.php                    # 采集→评估→投递（定时任务每 5 分钟）
php bin/alert-dispatcher.php --backlog          # 未投递/死信积压
php bin/alert-dispatcher.php --redeliver=<EVENT_ID> --actor=ops --reason="..."
php bin/alert-dispatcher.php --close=<DEDUP_KEY> --actor=ops --reason="..."
php bin/monitor-snapshot.php                    # 只读指标快照
php bin/doctor.php                              # 定时任务超期/缺失警告
```

- 内置规则（12 项中的 6 项 + 其他）：`database_connection_failure`、`backup_stale`、`disk_low`、`restore_drill_failed`、`ai_queue_backlog`、`lease_expired`、`worker_heartbeat_stale`、`ai_failure_rate`、`provider_consecutive_failures`、`provider_timeout_rate`、`processing_stalled`、`database_deadlock`、`workflow_consistency`、`accounting_reconciliation`。
- **无内置规则**（需外部探针/调度失败告警兜底，见 `33` 报告）：API 5xx、文件存储异常、迁移任务卡住、SHA-256 校验失败、Cron 未执行、登录异常激增；数据库连接数/容量阈值。
- 本次本地演练证据见 `docs/releases/v3.2.0/evidence/alert-drill-*`（本地 sink，不代表生产）。

---

## 8. 发布前预检

- **适用环境**：受控生产/生产等价主机（只读探测，除临时文件外不改业务数据）。
- **授权要求**：生产预检需运维与负责人授权窗口。
- **回滚条件**：预检只读；报告输出到受控路径。

```sh
php bin/doctor.php
php bin/migrate-v2.php --status
php bin/check-person-integrity.php --json
crontab -l > /tmp/crontab.snapshot   # 或由运维提供只读快照
php bin/production-preflight.php --out=storage/logs/preflight-<sha>.json \
  --expected-sha=<HEAD_SHA> --app-env=production \
  --worker-pid-file=storage/runtime/ai-workflow-worker.pid \
  --cron-file=/tmp/crontab.snapshot --cron-check --provider-probe
# 发布门禁（只输出结论，不创建 Tag/Release）：
php bin/release-gate.php --expect-version=v3.2.0 --evidence-dir=storage/logs/v218/ci \
  --load-report-dir=storage/logs/v218/ci-load-evidence \
  --restore-report=<restore-drill-report.json> --out=storage/logs/release-gate.json \
  [--drill-evidence=<signed.json> --preflight-report=<preflight.json>]
```

- 要求：`production-preflight` status=PASS（检查项：configuration、php_runtime、queue_worker、cron、provider、database、migration、storage、uploads、version_sha、https、admin、backup、logs_alerts）。`release_gate` 技术阻断项必须全部 PASS；发布授权证据（change_request / production_window / drill_evidence / production_preflight）未齐备时保持 `CONDITIONAL_GO`（exit 2），**不得改写为 GO**。单人项目确认路径（`--operator-confirm=<tag>` 精确等于 `release_tag`）须由负责人明确选择并记录风险。

---

## 9. 回滚操作

- **适用环境**：生产/生产等价环境；需负责人批准。
- **授权要求**：生产回滚（代码/数据库/文件）需灾难恢复授权与窗口。
- **回滚条件**：按造成故障的变更层级选择，优先最小影响。

| 场景 | 操作 | 注意 |
|---|---|---|
| 应用代码回退 | 部署上一个已验证版本 SHA（不改变数据库结构，除非配套迁移支持） | 若新版本已做不可逆 DDL，需同时按数据库恢复处理；禁止 `git reset --hard` / force push 远端 |
| 数据库回退 | 使用升级/变更前备份执行恢复（见 §2 工具；生产恢复需授权窗口；先停写或切换维护页） | 整库恢复策略，不逐条反向执行迁移；恢复前保留当前库现场备份 |
| 文件/存储迁移回退 | 迁移未提交归属可用 `storage-migrate-backends.php --task=<id> --apply --cancel`；目标校验失败不删源；`--verify-only` 核对 | 已提交归属的迁移按备份/对账处理，不得盲目删除源/目标 |
| 档案版本回滚 | 应用内档案版本回滚功能（`/api/v1/archives/{id}/rollback`）与审计记录 | 需权限与版本记录 |
| 人物合并回退 | 应用内撤销合并（保留快照；数据变更后拒绝自动撤销） | 不使用 DB 手工回改 |
| 告警/定时任务关闭 | 停用 systemd timer 或 crontab 对应行（经运维授权） | 仅降噪应急，需记录恢复时间 |

---

## 10. 禁止执行的危险操作

- 未获负责人明确授权：合并/修改 `main`、创建 Tag/Release、部署生产、连接/修改生产数据库、操作生产对象存储、生产配置修改、真实生产文件删除/覆盖/迁移、生产回滚。
- `git push --force` / `--force-with-lease` / 历史改写；未经审核删除/清空数据库（`DROP DATABASE`、`TRUNCATE`）。
- 对生产库执行 `bin/migrate-persons.php` 回填/合并候选自动合并；对生产文件执行 `storage-migrate-backends.php --delete-source` 未经双重确认与目标校验。
- 把本地 fake S3 / 合成种子库 / 本地 webhook sink / 既往 CI 结果冒充真实环境或当前 SHA 证据。
- 修改 `bin/release-gate.php` / `app/Release/*` 判定逻辑、伪造 `ProductionDrillEvidence` 签名/时间/窗口、跳过或关闭必需测试/安全检查。
- 将密钥、`BACKUP_ENCRYPTION_KEY`、生产快照、真实用户隐私写入报告、Git、CI 日志。
- 使用本手册中的命令直接对生产操作而未二次核对环境变量与授权。
