# 部署与回滚指南（19）

## 1. 部署前检查

1. 确认 CI 四矩阵全绿、`bash bin/test.sh` 通过、PHPStan 0 错误。
2. `APP_VERSION=v2.1.5`，`APP_DEBUG=false`，`APP_ENV=production`，`APP_URL` 为 HTTPS，配置 `APP_KEY` 与 `BACKUP_ENCRYPTION_KEY`。
3. 执行 `php bin/migrate-v2.php --status` 与 `php bin/migrate-v2.php`（本轮无新增迁移，应全部 applied）。
4. `php -d upload_max_filesize=20M -d post_max_size=25M bin/doctor.php` 退出码必须为 0。
5. 告警：先保持 `ALERT_CHANNEL=log`；准备生产 `ALERT_WEBHOOK_URL`/`ALERT_WEBHOOK_SECRET` 后再切换 `webhook` 并做真实投递验证。
6. 文件治理：`bin/file-asset-audit.php --scan --readonly` 生成报告；不要启用自动删除。隔离需管理员人工写入 `storage/governance/approvals.json` 后显式执行。

## 2. 部署后验证

- 抽查新建 AI 工作流：若迁移缺失，应收到明确阻断异常而非静默执行。
- 抽查 Provider 请求超时：不得出现无限等待；读取超时不得触发自动重发。
- 抽查告警：触发一次测试告警，确认去重与恢复通知；Webhook 失败不得阻塞 Worker。
- 文件下载抽查：跨家族访问返回 404，软删除档案不可下载。

## 3. 回滚

- 代码回滚到 v2.1.4：本轮无 DDL、无字段语义变更、无 API 变更，v2.1.4 代码可直接读取现有数据。
- 不删除任何既有迁移记录、不回退 `schema_migrations`。
- 回滚后需重新运行 `bash bin/test.sh`（v2.1.4 版本测试）确认 215/215。
- 若已执行隔离且需撤销：使用 `php bin/file-quarantine.php --rollback --file=<相对路径> --operator=<姓名>`，工具会校验审计哈希并恢复原路径；不会覆盖已有文件。
- 禁止移动、覆盖、删除 v2.1.4 Tag。
