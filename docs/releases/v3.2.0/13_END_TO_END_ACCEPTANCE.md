# 13 · 端到端业务验收

- 执行时间：2026-12-19（+08:00；测试证据来自 2026-12-18 本地/CI 运行）
- 基线 SHA：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`（代码与 `7d8e01a` 相同，差异仅文档）
- 执行工具：`bash bin/test.sh`（本地集成套件）+ GitHub Actions CI run `50230847660`

## 1. 结论

**CONDITIONAL PASS（本地/CI 测试环境）**：任务书 §7.3 六条业务旅程均已在集成套件与 CI 矩阵中覆盖并通过；**生产等价环境**下的端到端验证仍为 **BLOCKED**（见 12 报告）。

## 2. 测试证据

| 项 | 值 |
|---|---|
| 本地全量集成套件 | 两轮各 **592 通过 / 0 失败**（`TEST_DB=jidian_test_v320 TEST_PORT=8150 FAKE_S3_PORT=8151 bash bin/test.sh`），摘要 `docs/reviews/evidence/v3.2.0/php-test-suite-summary.txt` |
| 远程 CI run `50230847660` | 4 个 tests 矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）全部 success（含全量集成套件、迁移、doctor、安全扫描）；2 个 load-matrix success |
| 静态分析 | PHPStan level 5 `[OK] No errors`（CI 各矩阵步骤 success） |
| 缺陷 | 本轮未发现 P0/P1 新缺陷 |

## 3. 旅程覆盖矩阵（任务书 §7.3）

| 旅程 | 覆盖测试（`tests/integration/`） | 结果 |
|---|---|---|
| A 个人记忆：登录 / 工作台 / 记忆 / 档案 / AI 任务 / 贡献 | `v320_workbench_test.php`（工作台 API 聚合与权限隔离、待办扩展与 Web 入口） | PASS |
| B 家族人物：创建 / 共享身份 / 详情 / 档案 / 纪念馆 / 关系 | `v320_stage1_test.php`（人物创建更新同步 persons、共享人物删除恢复、关系）、`v320_cross_domain_test.php`（人物详情聚合关系/口述/事实/争议、档案关联纪念馆/事件、统一搜索扩展） | PASS |
| C 人物合并与撤销 | `v320_stage1_test.php`（合并快照与完整撤销、数据变更拒绝自动撤销、重复候选审核合并/忽略） | PASS |
| D 档案与对象存储 | `v320_consistency_test.php`（小程序接口上传档案后 Web 展示）、`v280_storage_reliability_test.php`（fake S3 仿真：迁移/校验/删除门/对账） | PASS（仿真；真实云见 11 报告 BLOCKED） |
| E AI Worker：任务 / 获取 / 处理 / 待审核 / 人工审核 / 不覆盖正式资料 | `v320_ai_collab_test.php`（AI 工作流事实候选、人工确认、幂等写入时间轴、来源追溯、异议与修订历史）、CI `load-matrix` 1/2/4/8 worker + 30 分钟长跑含崩溃注入 | PASS |
| F 权限与隐私：owner/admin/genealogy_editor/archive_editor/member/guest/非成员/停用/退出 | `v320_stage1_test.php`（统一搜索权限角色矩阵、禁用账号与退出成员即时失效）、`v320_release_audit_test.php`（世谱/迁徙图不泄露、访客不能读 AI 工坊与草稿展馆、工作台统计按可见范围计数） | PASS |

## 4. 其他已覆盖的验收点

- 人物主数据与 `person_directory` 完整性：`bin/check-person-integrity.php --json` 在升级库 `jidian_upgrade_v320` 上 `ok=true, failures=0`（合成库；真实快照见 02 报告 BLOCKED）。
- 小程序/Web/API 跨端一致性：`v320_consistency_test.php`（Web 创建人物 → API 更新 → 跨端展示；Web 审核 AI → API 状态同步；Web 接受邀请/退出家族 → 两端权限同步）PASS。
- 迁移幂等：CI `Migration repeatability` 步骤 success。

## 5. 与生产等价环境的差距

- 所有旅程均在本地/CI（PHP 内置服务器 / CI 容器、fake S3、demo AI provider、log 邮件驱动）执行。
- SMTP / 短信 / 微信 / Redis / 真实对象存储 / HTTPS / 真实 cron 未在生产等价环境验证。

## 6. 是否影响发布

不影响技术质量结论（P0=0、P1=0）；**生产等价环境 E2E 属于门禁 G5，状态 BLOCKED**。
