# v2.1.2 数据治理与长期档案保护报告

## 1. 用户数据导出（已有实现，核验通过）

| 能力 | 实现位置 | 证据 |
|---|---|---|
| 档案数据包导出（JSON，含元数据与文件引用） | `ArchiveService::exportBundle()`，`app/Controllers/ArchiveController.php::export()`，路由 `/archives/{id}/export` | `Policy::require('data.export', ...)` 后生成 bundle，并 `Audit::log('archive.exported', ...)` |
| 口述会话转写导出 | `AiWorkflowService::exportSessionTranscript()`，`FamilyV2Controller::exportSession()`，`/api/v1/ai/sessions/{id}/export` | 资源级权限校验 + `Audit::log('oral.session.exported', ...)` |
| 账号数据导出请求 | `AccountController`（type=export）、`DataRequest` 表、管理端 `data-requests` 页面 | 用户提交请求，管理员复核处理 |
| 权限边界 | `app/Core/Policy.php` `'data.export' => ['owner','admin']` | 非授权用户无法导出 |
| 视图入口 | `app/Views/archive/show.php` 按 `canExport` 控制链接 | 前端不越权展示 |

结论：用户数据导出权限、审计、范围控制已在 v2.1.1 实现，本轮 **不重复开发**；导出内容不含密钥或系统内部数据，仅限授权家族范围。

## 2. 删除与保留策略（现有机制）

- `archives.status ENUM('active','archived','delete_requested','deleted')` + `deleted_at`：归档删除为状态化流程，不直接物理删除。
- `ArchiveService` 删除逻辑同步删除 `archive_files` 对应的原始副本与处理文件（既有 P4 测试 `归档清理同时删除原始副本与处理后文件` 通过）。
- `bin/archive-cleanup.php`：过期临时文件/清理任务入口（保留既有行为）。
- `bin/backup.php --keep=N`（默认 14）：备份保留窗口策略。
- `oral_history_sessions` 授权撤回后相关工作流任务由 `recoverExpired()` 取消，不再重试。
- 法律保留：当前由 `status=delete_requested` → 管理员复核 → `deleted` 的流程承载，不做自动物理删除。

本轮未扩大删除范围，未删除任何用户上传文件或历史数据。

## 3. 文件完整性巡检（新增）

`bin/file-integrity-check.php`（只读）：

- 核对每个 `archive_files` 记录的原始副本与处理文件：存在性、SHA-256、文件大小、路径合法性（拒绝 `..`）。
- 扫描 uploads 目录，识别未被数据库引用的孤儿文件，列为“待人工处理”，**不自动删除**。
- 真实测试库运行：5 个已登记文件全部一致，发现 309 个历史遗留孤儿文件（此前会话测试产物）；默认只显示前 20 条，`--all` 显示完整清单。
- 巡检不修改数据库、不修改文件；异常文件进入人工处理队列。

## 4. 敏感数据日志脱敏

- 备份日志只输出目录、大小、指纹，不输出密钥。
- `AiWorkflowService` 通知失败日志只记录 `hash('sha256', $message)` 与错误类名，不记录用户内容。
- AI 失败审计只记录 `error_hash` 与分类，不记录原文。
- `bin/secret-scan.sh` 与 Gitleaks 门禁检查仓库中的明文密钥（结果见 `11_SECURITY_FINAL_REPORT.md`）。

## 5. 未完成项 / 风险

- 309 个孤儿文件尚未人工复核删除；它们来自历史测试，不是本轮产生的新数据，也不属于任何生产用户。
- 账号级“一键导出全部数据并打包下载”尚未实现（当前为档案包 + 口述转写 + 管理员处理的数据请求）；不虚构完整性。
- 备份文件过期的自动清理已由 `--keep` 控制，但法律保留场景需在运维手册中人工确认后再清理。
