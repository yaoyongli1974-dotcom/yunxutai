# 32 · G5 生产等价环境 E2E 报告

- 执行时间：2026-12-19（+08:00）
- 基线 SHA：`096f140194407dc5a496e1acb0b3a849e47339a5`（代码与 `06d688c`/`7d8e01a` 相同，仅 `docs/` 变更）
- 执行工具：OpenCode（环境只读核对 + 历史本地自动化测试证据引用；未在生产等价环境执行）

---

## 1. 结论

```text
RESULT=BLOCKED
REASON=NO_PRODUCTION_EQUIVALENT_ENVIRONMENT
```

当前环境没有生产等价主机、独立 HTTPS 测试域名、真实测试账号与变更窗口；按任务书 §2.3 / §6，**未执行**生产等价环境部署与 E2E。本地/CI 测试环境下的业务旅程 A–F 已由自动化集成套件覆盖（592 通过 / 0 失败，代码与当前 HEAD 相同），可作为功能正确性证据，但**不能替代生产等价环境 E2E**；G5 保持 **BLOCKED**。

## 2. 生产环境 vs 当前测试环境差异矩阵（T04.1）

| 维度 | 期望生产（`docs/deployment.md` / `deploy/*`） | 当前本机/CI | 差异/状态 |
|---|---|---|---|
| PHP | PHP 8.4+（推荐 8.5） | PHP 8.4.29 CLI；CI 矩阵覆盖 8.4/8.5 | 本机无 PHP 8.5 / PHP-FPM |
| 数据库 | MySQL 8.0+/8.4 LTS 或 MariaDB 11+ | MariaDB 11.8.9 本地；CI 覆盖 MySQL 8.4 与 MariaDB 11 | 本机无 MySQL 8.4 |
| Web 运行方式 | Nginx + PHP-FPM（或 Apache） | `php -S` 内置服务器（`bin/test.sh`）；**本机未安装 nginx/php-fpm** | 不一致 |
| 反向代理 / TLS | HTTPS（`APP_URL=https://...`），`deploy/nginx.conf` | 本机 `APP_URL=http://127.0.0.1:8099`，无 HTTPS 证书 | 不一致 |
| 环境配置 | `APP_ENV=production`、`APP_DEBUG=false` | `APP_ENV=local`、`APP_DEBUG=true` | 不一致 |
| 会话/Cookie | `session.cookie_secure=1`、`SameSite=Lax`（`deploy/php.ini`） | 本地 HTTP 未启用 secure cookie | 未验证 |
| 数据库连接 | 独立库账号；连接数受实例配置约束 | 本地 root 连接；无连接池/实例指标 | UNKNOWN |
| 文件存储 | 本地存储（`storage/`）或真实对象存储（G4 BLOCKED） | 本地存储 + fake S3 仿真 | 真实云未验证 |
| 队列/Worker | `bin/ai-workflow-worker.php`（systemd 或 cron 每分钟兜底） | 本地按需启动/CI load-matrix | 生产常驻未验证 |
| Cron / timer | systemd timer 或 `deploy/crontab.example`（9 个任务） | 本机无 cron 运行记录（doctor 警告 9 项无执行记录） | 未验证 |
| AI Provider | 真实 AI 服务（生产禁用 demo 绕过审核门禁） | `AI_PROVIDER=demo` | 不一致 |
| Redis | 可选多实例会话/限流 | `REDIS_URL=`（未启用） | 未验证 |
| 邮件（SMTP） | `MAIL_DRIVER=smtp` + 真实凭据 | `MAIL_DRIVER=log` | 未验证 |
| 监控告警 | `ALERT_CHANNEL=webhook` + 真实接收端 | 默认 `log`；本地演练用 127.0.0.1 sink | 未接入生产通道 |
| 备份 | `bin/backup.php --keep=14` + `BACKUP_ENCRYPTION_KEY` | 本地 `BACKUP_ENCRYPTION_KEY` 未设置（doctor 警告） | 生产配置未验证 |
| 日志权限 | 0600（生产加固） | 本机日志存在 | 未在生产主机验证 |
| 测试账号/变更窗口 | 需独立测试账号与批准窗口 | 无 | 缺失 |

未能确认的配置标记为 **UNKNOWN**，不默认与生产一致。

## 3. 核心业务旅程 E2E 覆盖矩阵（T04.2）

本地证据：`bash bin/test.sh`（`TEST_DB=jidian_test_v320_regress TEST_PORT=8190 FAKE_S3_PORT=8191`）→ exit 0，通过 592 / 失败 0（`19_FINAL_HEAD_REGRESSION_REPORT.md`）；CI Run `50470162022` 四测试矩阵 success（`26_FINAL_HEAD_CI_VERIFICATION.md`）。以下均为**本地/CI 自动化**结果，生产等价环境列为 BLOCKED。

### A. 身份与家族

| 检查项 | 本地自动化覆盖 | 生产等价环境 |
|---|---|---|
| 注册/登录/身份验证 | `tests/run.php` 登录/认证、鉴权、管理员权限相关用例（592 套件） | BLOCKED |
| 创建家族/成员管理/权限变更/跨家族隔离 | `v320_stage1_test.php`、`v320_release_audit_test.php`、`tests/run.php` 家族隔离用例 | BLOCKED |

### B. 人物与纪念馆

| 检查项 | 本地自动化覆盖 | 生产等价环境 |
|---|---|---|
| 创建/编辑人物、同人物跨家族关联 | `v320_stage1_test.php`（`FamilyPersonService` 同步 persons；共享人物 transfer 保留 person_id） | BLOCKED |
| 创建纪念馆、人物-纪念馆关联 | `v320_stage1_test.php`、`app/Services/FamilyPersonService::linkMemorial`、`tests/run.php` 纪念馆用例 | BLOCKED |
| 人物删除/恢复 | `v320_stage1_test.php`（共享人物删除/恢复规则） | BLOCKED |
| 人物合并/撤销 | `v320_stage1_test.php`（合并快照、完整撤销、数据变更拒绝自动撤销、候选审核） | BLOCKED |
| 隐私权限 | `v320_stage1_test.php`（搜索角色矩阵、禁用/退出即时失效）、`v320_release_audit_test.php` | BLOCKED |

### C. 个人数字记忆

| 检查项 | 本地自动化覆盖 | 生产等价环境 |
|---|---|---|
| 工作台/个人记忆/待办 | `v320_workbench_test.php`（overview/myMemory/todos、权限隔离、Web 入口） | BLOCKED |
| 记忆资料/详情/贡献记录 | `v320_cross_domain_test.php`、`v320_ai_collab_test.php`（贡献记录可见性） | BLOCKED |

### D. 档案与文件

| 检查项 | 本地自动化覆盖 | 生产等价环境 |
|---|---|---|
| 上传/下载/校验/授权/删除/恢复 | `v320_consistency_test.php`、`v280_storage_*`（fake S3 仿真）、`v320_cross_domain_test.php` | BLOCKED（真实云见 `30`/`31`） |
| 存储迁移/失败恢复 | `v280_storage_reliability_test.php`、`v280_storage_p1_test.php`、`v280_storage_p2_test.php`、`v280-storage-pool.php`（fake S3） | BLOCKED |

### E. 搜索与问答

| 检查项 | 本地自动化覆盖 | 生产等价环境 |
|---|---|---|
| 家族/人物/记忆搜索、隐私过滤、越权 | `v320_stage1_test.php`、`v320_cross_domain_test.php`（统一搜索扩展纪念馆/展馆）、`v320_release_audit_test.php` | BLOCKED |
| Family QA 权限 | `v320_stage1_test.php`（问答语料仅使用已授权口述内容） | BLOCKED |

### F. 小程序 / API

| 检查项 | 本地自动化覆盖 | 生产等价环境 |
|---|---|---|
| Bearer Token 鉴权、上传接口鉴权、跨用户拒绝、错误响应、审计 | `tests/run.php` API 鉴权/限流/越权用例、`v230-twelve-features-e2e.php`、`v300_*` 小程序 API 用例；小程序 JS `node --check` 全部通过 | BLOCKED |

- 以上用例均验证业务数据与权限结果（非仅 HTTP 200）。

## 4. 生产等价环境到位后的执行计划（T04.2 待执行）

1. 建隔离生产等价环境：独立数据库实例（与生产同版本）、独立测试域名 + HTTPS、`APP_ENV=production`、`APP_DEBUG=false`、独立 `APP_KEY`/`BACKUP_ENCRYPTION_KEY`、真实对象存储测试桶（或先使用本地存储并标注）、测试 SMTP 接收端、禁用支付、独立 Worker + 9 个 cron/systemd 任务、真实告警 webhook 测试接收端。
2. 使用仓库现有部署入口（`docs/deployment.md`、`deploy/*`）部署当前验收分支 SHA。
3. 执行 `php bin/doctor.php`（应无阻断）、`php bin/migrate-v2.php --status`、`php bin/production-preflight.php --expected-sha=<SHA> --cron-file=<crontab 快照> --cron-check ...`。
4. 使用独立测试账号跑旅程 A–F（真实 HTTP/HTTPS + 真实对象存储 + 真实 SMTP/告警接收端），记录：请求/响应、业务数据变化、权限拒绝结果、日志与审计、耗时。
5. 执行故障演练与告警验证（见 `33` 报告）。
6. 把结果写入本报告并更新 G5 状态。

## 5. 未验证项

| 项 | 状态 |
|---|---|
| 生产等价环境部署与 Web/HTTPS 可用性 | BLOCKED |
| 真实 SMTP/短信/微信/Redis 链路 | 未验证（无真实凭据/环境） |
| 真实对象存储下的文件 E2E | BLOCKED（G4） |
| 真实 AI Provider 与人工审核闭环（生产） | 未验证（本地为 demo provider） |
| 真实生产告警接收端与值班流程 | BLOCKED（见 `33`） |

## 6. 是否影响生产发布

**是**。G5 保持 **BLOCKED**；本地自动化测试通过不等于生产等价环境 E2E 通过。
