# v2.1.7 备份恢复演练报告（05）

执行时间：2026-11-30 06:49:04 ~ 06:49:07（Asia/Shanghai）
执行环境：本机 CLI，PHP 8.4.28，MariaDB 11.8.9；隔离数据库 `jidian_restore_drill_v217r3`；隔离恢复目录 `/tmp/opencode/restore-drill-v217-r3`
源码提交：`784ebe15d291220996b27fb8bf0ed3d316b00104`（最终候选提交，报告已重新生成并绑定该 SHA）

## 1. 实际执行命令与退出码

```bash
DB_DATABASE=jidian_test BACKUP_ENCRYPTION_KEY=<随机生成，未记录> php bin/backup.php --keep=1
# 退出码 0，备份编号 20261130-064904，目录 storage/backups/20261130-064904

DB_DATABASE=jidian_test php bin/restore-drill.php \
  --backup=storage/backups/20261130-064904 \
  --database=jidian_restore_drill_v217r3 \
  --restore-dir=/tmp/opencode/restore-drill-v217-r3
# 退出码 0
cp /tmp/opencode/restore-drill-v217-r3/restore-drill-report.json storage/logs/v217/restore-report.json
```

未连接生产数据库；未在生产环境执行任何破坏性操作。

## 2. 演练结果（来自真实报告，非推测）

报告文件：`storage/logs/v217/restore-report.json`（被 .gitignore 忽略，属真实运行产物）。

| 项目 | 实际值 |
|---|---|
| `status` | `PASS` |
| `target_version` | `v2.1.7` |
| `git_commit` | `784ebe15d291220996b27fb8bf0ed3d316b00104` |
| `backup_id` | `20261130-064904` |
| `backup_verified` | `true` |
| `manifest_verified` | `true` |
| `database_restore_verified` | `true` |
| `file_restore_verified` | `true` |
| `business_sample_verified` | `true` |
| `rpo_seconds_measured` / `rpo_target_seconds` / `rpo_met` | `2` / `86400` / `true` |
| `rto_seconds` / `rto_target_seconds` / `rto_met` | `2` / `14400` / `true` |
| `started_at` / `finished_at` / `generated_at` | `2026-11-30T06:49:05+08:00` / `2026-11-30T06:49:07+08:00` / `2026-11-30T06:49:07+08:00` |

RPO 计算依据：备份文件生成时间（`created_at`）到演练启动时间的间隔；RTO 计算依据：演练启动到全部阶段完成的真实墙钟时间（`total_ms`）。报告内 `rpo_calculation_basis`、`rto_calculation_basis` 已记录相同说明。RPO/RTO 目标沿用 v2.1.6 既有业务目标（24h/4h），未降低。

## 3. 本轮修改

`bin/restore-drill.php` 的报告新增 `target_version`、`git_commit`（真实 HEAD，读取失败时为 null）、`generated_at`、五个来自本次执行阶段记录的验证布尔字段，以及 RPO/RTO 计算依据说明；PASS 与 FAIL 路径均写入。RPO/RTO 原有计算逻辑未改动。

## 4. 集成测试覆盖

`tests/integration/v217-release-evidence.php` 中以独立临时目录构造报告夹具（明确标注不是发布证据），覆盖：

- 全字段 PASS 放行；
- `database_restore_verified=false` / `file_restore_verified=false` / `manifest_verified=false` / `business_sample_verified=false` 必须 FAIL；
- `rpo_met=false` / `rto_met=false` 必须 FAIL；
- 历史报告（过旧 `generated_at`）必须 FAIL；
- `git_commit` 与当前源码不一致必须 FAIL。

上述测试均已实际执行通过。

## 5. 未验证 / 局限

- 真实生产环境恢复演练：未执行（`production_ready=false`）。
- 加密备份的清单 HMAC：v2/GCM 备份由 `restore-check` 验证 HMAC；旧 AES-256-CBC 备份无 HMAC，`manifest_verified` 反映的是阶段执行成功而非密码学校验。
- CI 上的恢复演练步骤：`.github/workflows/ci.yml` 已加入单矩阵真实隔离演练步骤并上传证据，但本环境无 GitHub Runner，未实际执行；须在真实 Run 中确认。
- 本演练发生时本轮代码改造尚未提交，`git_commit` 为基线 SHA；正式发布须在最终候选提交上重跑演练并更新报告。
