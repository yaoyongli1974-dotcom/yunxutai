# 12 · 生产等价环境端到端部署演练

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 执行工具：OpenCode

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_PRODUCTION_EQUIVALENT_HOST
```

本轮没有独立的生产等价主机、测试域名、HTTPS 证书、生产数据库实例、真实对象存储测试桶或生产部署访问权；按任务书 §1.2/§7，不得直接部署到真实生产环境。因此本阶段 **BLOCKED**，未执行生产环境部署与端到端业务旅程。

## 2. 已完成的生产等价性静态核查（只读）

| 项 | 结论 | 证据 |
|---|---|---|
| 部署配置模板 | 齐备：`deploy/nginx.conf`、`deploy/php.ini`（upload_max_filesize 20M / post_max_size 24M）、`deploy/ai-workflow-worker.sh`、`deploy/systemd/*.service|.timer`、`deploy/crontab.example`、`deploy/cron-run.sh`、`docs/deployment.md`、`docs/OPERATIONS.md` | 仓库文件 |
| 生产配置要求 | `APP_ENV=production`、`APP_DEBUG=false`、`APP_URL=https://`、`APP_ADMIN_EMAIL` 非占位符、Session `secure`；`PaymentGatewayService` 生产禁用 demo 支付；`doctor` 生产态校验 `SMS_DRIVER=log` 判 fail、日志 0600 | `app/Core/…`、`config/config.php`、`bin/doctor.php` |
| 本地 doctor（开发库 `jidian`） | 阻断项 5：缺 4 张 v3.2 表 + 4 条 v3.2 迁移（开发库为 v3.1 结构，未升级；**并非缺陷**，doctor 正确阻断）；警告 6（APP_DEBUG、APP_ENV、上传上限、BACKUP_ENCRYPTION_KEY、定时任务无记录）。`php bin/doctor.php` exit 1 | 实测 2026-12-19 |
| 本地 doctor（`jidian_test_v320`） | 无阻断项（exit 0）；警告 7（含未完成 AI 工作流 119/217，系本地未跑 Worker） | 实测 2026-12-19 |
| 定时任务 | 9 个任务均有 systemd timer 与 crotab 模板；`doctor` 对 `storage/logs/cron-<job>.last` 超期告警（本地无 cron 运行记录 → 警告） | 实测 |
| Worker 脚本 | `deploy/ai-workflow-worker.sh` start/status/stop，PID 文件与预检同命名空间 | 文件 |
| HTTPS / Secure Cookie | 仅配置模板与代码分支，**未在真实 HTTPS 下验证** | — |
| 备份计划 | `deploy/systemd/yunxutai-backup.timer`（每日 03:00）；本地备份实体存在 | — |
| 真实外部链路 | SMTP / 短信 / 微信 / Redis / 对象存储均未在实际生产等价环境验证 | — |

## 3. 任务书 §7.2 部署流程状态

| 步骤 | 状态 |
|---|---|
| 1–5 依赖/扩展/DB 版本/目录权限/Secret 注入 | 本地已核（doctor 扩展与目录检查通过）；生产主机未执行 |
| 6 部署代码 | 未执行（无生产主机） |
| 7 doctor | 本地执行，见 §2 |
| 8 迁移状态 | `jidian_test_v320` `migrate-v2 --status` 无 pending |
| 9–11 Web 服务 / Worker / 定时任务 | 未在生产等价环境启动 |
| 12–15 HTTPS / Secure Cookie / 日志权限 / 备份计划 | 未实测 |
| 16 端到端业务验证 | 见 13 报告（本地开发环境 E2E，非生产等价） |

## 4. 任务书 §7.3 端到端业务旅程状态

| 旅程 | 状态 | 说明 |
|---|---|---|
| A 个人记忆（登录/工作台/记忆/档案/AI 任务/贡献） | 本地测试覆盖（集成套件 `v320_workbench_test.php` 等），**非生产等价环境** | 见 13 报告 |
| B 家族人物（创建/共享身份/详情/档案/纪念馆/关系） | 本地测试覆盖 | 同上 |
| C 人物合并与撤销 | 本地测试覆盖（`v320_consistency_test.php` 等） | 同上 |
| D 档案与对象存储（上传/下载/SHA-256/权限/私有访问） | 本地 fake S3 仿真覆盖 | 真实云见 11 报告 BLOCKED |
| E AI Worker（任务/获取/处理/待审核/人工审核/不覆盖正式资料） | 本地/CI 覆盖（30 分钟长跑 + 崩溃注入） | 生产环境未测 |
| F 权限与隐私（owner/admin/genealogy_editor/archive_editor/member/guest/非成员/停用/退出） | 本地测试覆盖（`v320_release_audit_test.php` 及权限矩阵审计） | 生产环境未测 |

## 5. 解除阻断所需输入

- 隔离的生产等价主机（或预发环境）：独立数据库实例、独立测试域名 + HTTPS 证书、真实对象存储测试桶（见 11）、测试邮件接收端、禁用支付、独立 Worker 与 cron/systemd timer、`APP_ENV=production`、`APP_DEBUG=false`、`SESSION_SECURE=true`、独立 `APP_KEY` 与 `BACKUP_ENCRYPTION_KEY`。
- 使用仓库现有部署入口（`docs/deployment.md`、`deploy/*`），不新建替代方案。

## 6. 是否影响发布

**是**（门禁 G5 BLOCKED）。
