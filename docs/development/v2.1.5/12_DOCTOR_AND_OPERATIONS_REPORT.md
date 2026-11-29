# Doctor 巡检与生产运维报告（12）

## 1. 实测结果

| 目标 | 命令 | 退出码 | 结论 |
| --- | --- | --- | --- |
| 完整迁移库 | `APP_ENV=local DB_DATABASE=jidian_test php -d upload_max_filesize=20M -d post_max_size=25M bin/doctor.php` | 0 | 无阻断，4 条环境警告 |
| 缺迁移库 | 同上，`DB_DATABASE=jidian` | 1 | 3 项阻断 |

完整迁移库警告：APP_DEBUG=true、APP_ENV 非 production、存在未完成 AI 工作流、未配置 BACKUP_ENCRYPTION_KEY。

缺迁移库阻断：缺表 `ai_workflow_step_transitions`/`ai_workflow_status_history`；缺迁移 `20261128_006`/`20261128_007`/`20261129_001`；缺字段 `ai_workflows.deadline_at`、`ai_workflow_steps.execution_id`/`step_attempt`。

## 2. 新增巡检项

Doctor 现覆盖：数据库连接、必需表（含两张工作流历史表）、必需迁移版本、必需字段、管理员账号、公开纪念馆数、上传限制、AI/ffmpeg 配置、备份目录与最近备份、Worker 日志、磁盘空间、队列积压、Redis（若配置）。输出沿用 `通过/警告/阻断项`，退出码 1 表示存在阻断，CI 以此阻止放行。

## 3. 运维闭环

- 告警状态与投递日志：`ALERT_STATE_FILE`、`ALERT_LOG_FILE`（`.env.example` 已文档化）。
- 文件资产巡检：`bin/file-asset-audit.php --scan --readonly`，报告写入 `storage/logs/v215/file-asset-audit.json`。
- 备份：`bin/backup.php`；校验：`bin/restore-check.php`；演练：`bin/restore-drill.php`。
- 新工作流启动前由 `assertWorkflowSchemaReady()` 阻断缺迁移环境。

## 4. 待办

生产环境 BLOCKED 项须在发布检查单中由负责人确认：真实 Webhook、备份加密密钥、异地同步、容量验证。
