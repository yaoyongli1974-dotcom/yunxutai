# v2.1.2 Phase 0 基线报告

> 生成方式：OpenCode 会话内实际执行 `git` / `php` / `mysql` / 文件统计命令。
> 所有数值均为本会话真实观测值；无法在本地观测的项目明确标注"未验证"，不以推测代替。

## 1. 代码基线

| 项目 | 实际值 |
|---|---|
| 当前 Commit | `f5360782e90ee1ba67bc03021648989b2a4e4bbb` |
| 当前分支 | `main` |
| 工作区状态 | 干净（`git status --porcelain` 输出为空） |
| 目标基线 Commit | `f5360782e90ee1ba67bc03021648989b2a4e4bbb`（与上一致） |
| 前置验证 Commit | `8cc12358f9cfa63bc66cb4ed93d88c683886422d`（在历史中，v2.1.1 CI 修复） |
| 已有标签 | `v2.1.1` |
| 当前版本常量 | `config/config.php` = `v2.1.0`（env 回退值）；`app/bootstrap.php` `APP_VERSION` = `0.1.0` |
| 版本状态 | **不一致**；本轮统一为 `v2.1.2`（见 Phase 11） |

## 2. 运行环境

| 项目 | 实际值 |
|---|---|
| PHP | `8.4.28`（CLI） |
| 数据库（本地可用） | MariaDB `11.8.9`，`127.0.0.1:3306` |
| 数据库（本地可用） | MySQL 8.4 **本地未安装**，仅通过 GitHub Actions 矩阵验证；本会话不伪造该结果 |
| 测试库 | `jidian_test`（隔离）；业务库 `jidian` 未被本轮改造写入 |
| 静态分析 | `vendor/bin/phpstan`，`phpstan.neon` 配置 level 5，含 baseline，分析 `app/ bin/ config/`，排除 `app/Views` |
| CI 配置 | `.github/workflows/ci.yml` 存在；本会话未触发 GitHub Actions，远程 CI 结果记为"未运行/以最终本地门禁为准" |

## 3. 代码与测试规模

| 项目 | 实际值 |
|---|---|
| `app/` 文件数 | 209 |
| `bin/` 脚本数 | 12 |
| `database/` | `schema.sql` + 33 个增量迁移（`20261127_001`–`027`、`20261128_001`–`011`） |
| 测试文件 | `tests/run.php`（167 个 `test()`、838 个 `check()`）、`tests/concurrency/*.php` ×4、`tests/Support/*.php` ×2 |
| 本地测试入口 | `bin/test.sh`：`install.php --fresh --demo` → `migrate-v2.php` ×2（重复执行验证）→ `php -S 127.0.0.1:8110 -t public` → `tests/run.php` |

## 4. 已具备能力（v2.1.1，复核后标记 ALREADY_FIXED）

- AI 工作流基础状态机与步骤转换历史表 `ai_workflow_step_transitions`。
- `claimStrict()` 使用 `FOR UPDATE SKIP LOCKED`、`lock_version` fencing、租约 `lease_until`、CAS 行校验。
- `heartbeat()` / `owns()` / `recoverExpired()` 租约恢复、撤回授权取消、指数退避重排。
- 候选事实版本化 + 审核历史 `ai_fact_revisions`；口述会话资源级权限与同意撤回。
- 档案原始/处理文件双哈希字段与 `archive_file_processing` 溯源表（迁移 `20261128_009`）。
- 订单/通知幂等键与并发子进程测试（`tests/concurrency/*`）。
- 追加式迁移执行器 `bin/migrate-v2.php`（checksum 校验 + 可重跑策略）。
- 备份加密/恢复检查基础功能（`bin/backup.php` / `bin/restore-check.php`）。
- `bin/doctor.php` 健康检查；`bin/secret-scan.sh` 密钥扫描。

详细逐项证据见 `01_REMEDIATION_MATRIX.md`。

## 5. 本轮确认的真实缺口

| 编号 | 缺口 | 证据位置 |
|---|---|---|
| G-01 | `process()` 最终工作流状态更新未检查影响行数，0 行更新会被当作成功 | `AiWorkflowService.php` 464–474 行 |
| G-02 | `cancel()` 先 SELECT 后无 CAS 的裸 UPDATE，可覆盖 `completed`、双取消竞争，工作流与步骤不在同一事务 | `AiWorkflowService.php` 578–620 行 |
| G-03 | 无工作流最终状态一致性检查（reconcile）函数 | 全类检索无 `reconcileWorkflowStatus` |
| G-04 | 工作流级状态历史缺失（仅步骤级历史 + 审计日志） | `ai_workflow_step_transitions` 结构 + 审计调用点 |
| G-05 | Worker 默认批量领取 `limit=5`，领取后串行执行导致未开始任务租约提前过期 | `bin/ai-workflow-worker.php` 约 9 行 |
| G-06 | 原始档案 JPEG 复制失败被静默忽略，随后覆盖目标文件导致原始字节丢失 | `app/Core/Storage.php` `storeArchiveUpload()` |
| G-07 | 备份使用 CBC、无认证标签、manifest 无认证，篡改检测仅依赖可同时改写的 SHA-256 | `bin/backup.php`、`bin/restore-check.php` |
| G-08 | 监控/对账/恢复演练/数据治理缺少可执行的只读工具与报告 | `bin/` 目录检索 |

## 6. 已知风险（基线时点）

1. 版本常量不一致（`v2.1.0` / `0.1.0`），影响前端缓存键与发布标识。
2. MySQL 8.4 无法本地验证，必须依赖远程 CI 矩阵；报告不得声称本地已验证。
3. 现有 P7 安全测试硬编码断言 `aes-256-cbc`；算法升级时需同步更新断言语义（改为新算法 + 增加篡改测试），不得删除或跳过该测试。
4. `process()` 的 Web 入口未携带 fencing token 时会自行领取任务（`claim(...,1000)`），需保留兼容但由版本回读 + CAS 围栏约束。

## 7. 基线结论

基线与目标 Commit 一致、工作区干净，满足"先审查后修改"前提。上述 8 项缺口为本轮真实整改范围；其余能力按 ALREADY_FIXED 记录，不重复开发。
