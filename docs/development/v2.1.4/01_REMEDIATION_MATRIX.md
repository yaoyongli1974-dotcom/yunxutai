# v2.1.4 · 整改矩阵（任务状态标记）

状态定义：`ALREADY_FIXED`（基线已完成，附证据）、`NEW`（本轮开发）、`PARTIAL`（已有实现但有缺陷）、`BLOCKED`（环境/权限限制）、`NOT_APPLICABLE`（代码确认后不适用）。

| # | 任务项 | 状态 | 依据 / 本轮动作 |
|---|---|---|---|
| 1 | `claimOneById()` Web 单任务领取 | ALREADY_FIXED | `AiWorkflowService.php:224`；`tests/concurrency/web-claim-single.php` 6/6，基线 194/194 |
| 2 | `claimStrict()` 批量领取 | ALREADY_FIXED | `AiWorkflowService.php:167`，FOR UPDATE SKIP LOCKED + CAS + lock_version |
| 3 | Worker 所有权 / fencing | ALREADY_FIXED | `owns()` L376、`heartbeat()` L361、`process()` L553/L654；补 8 Worker 验证（本轮新增测试） |
| 4 | `STEP_TRANSITIONS` 统一入口 | PARTIAL | 入口存在（L301），但 5 处直接 `Db::update('ai_workflow_steps')` 绕过（G-02）；本轮全部收敛 |
| 5 | 工作流/步骤状态历史 | ALREADY_FIXED | `recordStepTransition()` L894、`recordWorkflowStatusTransition()` L923，与业务同事务；迁移 `20261128_006`/`20261129_001` |
| 6 | 任务取消（事务 + CAS + 权限） | PARTIAL | `cancel()` L815 正确，但步骤取消绕过状态机；本轮改用 `applyStepTransition()` |
| 7 | `recoverExpired()` 租约恢复 | PARTIAL | 主线正确（L387），但 `cancelOpenSteps()` 与遗留 processing 回退绕过状态机；本轮收敛 |
| 8 | 步骤级原子提交 | NEW | `process()` L592–707 批量提交终态 → P0；本轮拆分为 start/execute/commit/advance 四阶段，逐步提交 |
| 9 | 单活动步骤约束 `assertSingleActiveStep()` | NEW | 基线无此函数；本轮新增并接入领取与提交，含顺序、awaiting_review 冲突、审计 |
| 10 | `execution_id` 防旧执行覆盖 | PARTIAL | processing 已写 execution_id，但终态提交未校验；本轮提交时强制校验步骤 execution_id + lock_version |
| 11 | 取消/失败/超时/重试/审核无冲突 | PARTIAL | 取消与超时已有 CAS；失败路径绕过状态机、审核绕过状态机；本轮统一 |
| 12 | 异常处理分类 | PARTIAL | `ProcessingException::category` 已区分 429/5xx/认证等，但 `process()` catch 中非 ProcessingException 一律 `provider_error`；本轮细化网络/超时/文件/OCR/DB 分类并明确不可重试边界 |
| 13 | Provider 连接/读取/总超时统一 | PARTIAL | `config.php` 只有单一 `ai.timeout`；`OpenAiClient` 无连接超时；`ProcessingClient` 硬编码 10s 连接；本轮统一配置并实现、记录 curl 限制 |
| 14 | Provider 幂等与重复收费控制 | PARTIAL | 工作流幂等键存在；Provider 层无幂等键，本轮明确"不盲目重试"并写入报告，禁止伪装成功 |
| 15 | 真实 8 Worker / 1000 任务并发 | NEW | 基线无；本轮新增真实数据库测试（Mock Provider、隔离库） |
| 16 | 崩溃恢复 7 场景 | PARTIAL | 基线覆盖 A/B/C/E/G 部分；本轮补齐 D/F 与旧 execution_id 回写竞争 |
| 17 | API/前端状态兼容 | ALREADY_FIXED | `AiWorkshopController` + `views/ai/show.php` 已映射全部状态；本轮做回归验证，不重写前端 |
| 18 | 数据库迁移 | NOT_APPLICABLE | 代码级修复即可满足，`ai_workflow_steps.status` 已含所需状态，唯一索引已覆盖查询；不创建空迁移、不重建表 |
| 19 | 备份加密 / 恢复演练 | ALREADY_FIXED | `bin/backup.php`、`bin/restore-drill.php` 已有 AES-256-GCM 与隔离演练；本轮复用并补验报告 |
| 20 | 监控告警 | ALREADY_FIXED | `AlertDispatcher` + 可配置阈值；本轮补验 processing 长期运行/租约过期/死锁等阈值覆盖 |
| 21 | 历史孤儿文件 | ALREADY_FIXED（只读巡检） | v2.1.3 记录 357 个；本轮只读复核数量与分类，禁止自动删除 |
| 22 | CI 四矩阵与门禁 | ALREADY_FIXED | `.github/workflows/ci.yml` 四矩阵 + 手动压测作业；Run 46229043623 四档 success，无门禁降级 |
| 23 | v2.1.3 验收证据不一致 | PARTIAL（文档） | 报告称 SHA 370c1efd 与 Tag v2.1.3 同指，实际 Tag 指向 518b5831；CI Run 46223786003 真实存在（head_sha=370c1efd）。本轮在 00 号报告与 16 号报告中纠正口径 |
| 24 | 版本号发布 v2.1.4 | NEW | 已更新 `app/bootstrap.php`、`config/config.php`、`.env.example`、`README.md`、`SECURITY.md`、测试断言与 20 号 CHANGELOG |
| 25 | MySQL 8.4 / PHP 8.5 本地实测 | BLOCKED（本地）/ 通过（CI） | 本机仅 MariaDB 11.8.9 / PHP 8.4.28；CI Run 46229043623 四档（8.4/8.5 × MySQL 8.4/MariaDB 11）全绿 |
| 26 | GitHub Actions 本轮 Run ID | NEW→已回填 | push Run `46229043623` success；手动压测 Run `46229280301`（结果见 15 号报告） |
| 27 | 真实生产环境验证 | BLOCKED | 无生产访问权限，按数据约束禁止连接生产库；运维手册提供上线步骤 |

## 本轮修改优先级

P0：#8 #9 #10 #11 #4（步骤原子性与统一状态机）
P1：#12 #13 #14 #15 #16
P2：#23 #24 + 文档与 CI 分层
