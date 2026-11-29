# v2.1.2 回滚方案

## 1. 回滚原则

- 先停止新版本 Worker 与 Web 流量，再回滚代码，最后评估数据库是否需要回退。
- 数据库迁移 `20261129_001` 是 **纯追加**（只 `CREATE TABLE IF NOT EXISTS ai_workflow_status_history`），不修改历史表、不删除列，因此回退到 v2.1.1 代码**无需删除该表**：旧代码不会访问它，数据兼容。
- 禁止删除生产数据、禁止重建数据库、禁止用备份覆盖生产库（除非在隔离环境演练确认后）。

## 2. 回滚触发条件

满足任一条件即启动回滚：

- 4 组合数据库矩阵或任一质量门禁失败且无法在发布窗口内修复；
- AI 工作流出现大量非法终态或任务丢失；
- 备份恢复验证失败或认证加密实现异常；
- 订单账务出现不一致；
- 文件上传失败率显著上升或原始档案损坏。

## 3. 分步回滚

### 3.1 应用代码

```bash
# 1) 停止 Worker（SIGTERM 优雅退出，等待当前任务提交）
systemctl stop yunxutai-worker     # 或对应进程管理方式
# 2) 停止/切换 Web 流量到维护页或旧版本
# 3) 回滚代码
git checkout v2.1.1                # 或 git revert <v2.1.2 发布 commit>
# 4) 恢复配置（版本号、APP_ENV、APP_DEBUG、备份密钥等）
cp config/config.php.v2.1.1 config/config.php
# 5) 重启服务并跑 Doctor
php bin/doctor.php
```

代码回滚后，v2.1.1 不引用 `ai_workflow_status_history` 表，也不依赖 v2.1.2 的 manifest v2 格式（旧 `restore-check.php` 只读 CBC manifest；**v2.1.2 期间产生的新备份需用 v2.1.2 的 restore-check 或保留一份 v2.1.2 工具副本**）。

### 3.2 数据库

- `20261129_001` 无需显式 down：表为空表或只读历史，不影响 v2.1.1 业务。
- `schema_migrations` 中该版本记录保留即可；v2.1.1 的 `migrate-v2.php` 会跳过已 applied 版本。
- 若确实需要清理（仅在隔离/测试环境、且确认无审计需求）：删除 `ai_workflow_status_history` 表与对应 `schema_migrations` 记录；**生产环境不建议执行**。
- v2.1.2 写入工作流的状态历史只增不改写业务表；回滚后业务表结构与 v2.1.1 完全一致。

### 3.3 配置与密钥

- `APP_VERSION` 回到 v2.1.1 值（由代码回滚携带）。
- `BACKUP_ENCRYPTION_KEY`：v2.1.2 未改变密钥来源，仅改变派生方式；回滚后旧备份（CBC）仍用原密钥可读。保留同一密钥，不要删除。
- `BACKUP_KEY_VERSION`：可保留；旧工具忽略该字段。
- 备份 manifest：v2.1.2 新旧并存；回滚后新备份不可被旧工具读取，需保留 v2.1.2 的 `bin/restore-check.php` 副本用于恢复这些备份。

### 3.4 文件存储

- v2.1.2 未改变 storage_key 语义或目录结构；只增加了原始副本 fail-closed 校验。回滚后无需移动文件。
- 回滚前已成功上传的档案（含原始副本）在 v2.1.1 可正常读取（字段 `original_*` 为追加列，旧代码忽略或已支持）。
- 巡检发现的孤儿文件不做批量删除；人工确认后再处理。

### 3.5 Worker

- 先停 Worker 再回滚代码；确认当前 processing 任务已正常提交或超时回收。
- v2.1.1 Worker 默认 `--limit=5`；回滚后如担心租约问题，可在启动参数显式 `--limit=1`。
- 回滚后运行 `php bin/ai-workflow-reconcile.php`（v2.1.2 工具副本）检查一致性；若 v2.1.1 代码环境，可用 SQL 直接检查终态与步骤状态。

### 3.6 备份恢复

- 灾难恢复只在隔离环境执行，不直接覆盖生产库。
- 选择与应用版本匹配的备份：v2.1.2 备份用 v2.1.2 `restore-check.php`（GCM/manifest v2）；v2.1.1 及更早备份用旧工具（CBC）。
- 完整导入流程见 `07_BACKUP_RESTORE_DRILL.md` 第 6 节待执行项。

## 4. 回滚后一致性验证

1. `php bin/doctor.php` 无阻断项。
2. `php bin/migrate-v2.php --status` 所有业务迁移 applied。
3. 抽查 AI 工作流：无 `completed` 但步骤未完成；无 `cancelled` 仍持租约。
4. 抽查档案：原始副本与处理文件存在且哈希与数据库一致。
5. 订单对账：paid ↔ paid_at ↔ task_id 一致。
6. 备份：用正确版本工具成功执行一次 restore-check。
7. 监控快照：`bin/monitor-snapshot.php` 队列无异常积压。

## 5. 回滚决策记录

回滚执行时间、操作人、验证结果、遗留问题必须写入运维日志；不得仅记录“已用 Git 回滚”。
