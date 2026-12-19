# 19 · 当前 HEAD 本地回归报告

- 执行时间：2026-12-19（+08:00）
- 执行对象：HEAD `71c5a9cc25c7fe5938e5ece21e09184e98c17969`（=`origin/audit/v3.2.0-release-readiness`；本轮确认 `8101598..HEAD` 仅文档变更）
- 执行环境：本机 PHP 8.4.29 CLI、MariaDB 11.8.9（16 核/15 GiB）；**无 PHP 8.5、无 MySQL 8.4、无 Docker MySQL/MariaDB 本地实例**
- 执行工具：OpenCode（`bin/test.sh`、`phpstan`、`migrate-v2 --status`、`doctor`、`check-person-integrity`、`node --check`、SQL 只读核查）

## 1. 结论

**PASS（本地 PHP 8.4 + MariaDB 11）**：当前 HEAD 全量集成测试 **592 通过 / 0 失败**，PHPStan level 5 `[OK] No errors`，迁移状态一致，全新安装+迁移+完整性 `failures=0`，doctor 无阻断项，小程序 JS 语法全通过。**PHP 8.5 与 MySQL 8.4 本地不可用**，该两项由 CI 矩阵覆盖（上一 run `50230847660` @ `7d8e01a` 6/7 success；**当前 HEAD 尚无专属 CI run**，见 20 报告）。

## 2. 执行矩阵与结果

| # | 检查 | 命令 | 结果 |
|---|---|---|---|
| 1 | PHP 8.4 全量测试 | `TEST_DB=jidian_test_v320_regress TEST_PORT=8190 FAKE_S3_PORT=8191 bash bin/test.sh` | **exit 0，通过 592，失败 0**（日志 `/tmp/opencode/regress-head-71c5a9c.log`） |
| 2 | PHP 8.5 测试 | 本机无 PHP 8.5（`which php8.5` 空）；仅 PHP 8.4 | **NOT_EXECUTED（本地）** → CI 矩阵覆盖 |
| 3 | MySQL 8.4 测试 | 本机无 MySQL 8.4（仅 MariaDB 11.8.9） | **NOT_EXECUTED（本地）** → CI 矩阵覆盖 |
| 4 | MariaDB 11 测试 | 同 #1 测试库即 MariaDB 11.8.9 | 通过（592/0） |
| 5 | PHPStan | `php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress` | **`[OK] No errors`，exit 0** |
| 6 | 数据库迁移检查 | `php bin/migrate-v2.php --status`（开发库）+ 全新库 `jidian_test_v320_finalcheck` `install --fresh --demo` + `--status` | 74 条迁移全部 applied，无 pending/missing（exit 0）；fresh install exit 0，fresh 库 `--status` exit 0 |
| 7 | `bin/doctor.php` | `DB_DATABASE=jidian_test_v320_finalcheck php bin/doctor.php` | **无阻断项，exit 0**；警告 6（APP_DEBUG/APP_ENV/上传上限/缺 BACKUP_ENCRYPTION_KEY/无 cron 记录） |
| 8 | `bin/check-person-integrity.php` | `DB_DATABASE=jidian_test_v320_finalcheck … --json` | `ok=true, failures=0`，exit 0（另：`jidian_test_v320`、`jidian_upgrade_v320` 均 `ok=true`；`jidian_test_perf_v320` 见 18 报告） |
| 9 | 人物创建/修改/删除/恢复 | `v320_stage1_test.php`（「人物创建/更新同步 persons 主表」「共享人物删除/恢复规则与转移保留 person_id」） | PASS |
| 10 | 人物跨家族引用 | `v320_stage1_test.php`、`v320_cross_domain_test.php`（人物详情聚合、关联纪念馆/事件） | PASS |
| 11 | 人物合并与撤销 | `v320_stage1_test.php`（合并保存快照并支持完整撤销、合并后数据变更拒绝撤销、重复候选审核合并/忽略） | PASS |
| 12 | 家族人物转移 | `v320_stage1_test.php`（transfer 保留 person_id、清理旧家族遗留关联） | PASS |
| 13 | 隐私权限矩阵 | `v320_stage1_test.php`（统一搜索权限角色矩阵）、`v320_release_audit_test.php`、`v320_consistency_test.php` | PASS |
| 14 | Web/API/小程序关键业务旅程 | 集成套件（`v320_workbench_test.php`、`v320_cross_domain_test.php`、`v320_ai_collab_test.php`、`v320_consistency_test.php`；v3.0 A–E 小程序移动端） | PASS |
| 15 | 备份与恢复相关测试 | 套件内 v2.8 存储可靠性/恢复相关用例（`tests/integration/v280_storage_reliability_test.php`、`restore-drill-faults.php` 等） | PASS（本地 fake S3 仿真；真实恢复见 10 报告合成规模 PASS） |
| 16 | 小程序 JS 语法 | `find miniprogram -name '*.js' -print0 \| xargs -0 -n1 node --check` | 全部通过（exit 0） |

## 3. 既有修复点复核（在当前 HEAD 仍有效）

| 修复点 | 验证方式 | 结果 |
|---|---|---|
| `person_directory` 重复行问题 | 迁移 `20261218_001_v320_person_directory_dedup.php` 存在；`jidian_test_v320_finalcheck` `check-person-integrity` `same_family_duplicate_person_links=0`；测试 `v320_stage1_test` 通过 | 有效 |
| 合并时关联表迁移完整性 | `GenealogyService::mergePersons`（`snapshot_json` 快照）；`v320_stage1_test`「合并保存快照并支持完整撤销」PASS | 有效 |
| 合并撤销锁和事务原子性 | `GenealogyService::restoreMerge` 含 `SELECT … FOR UPDATE` 行锁 + `Db::transaction` + 快照比对（L599–L606）；测试 PASS | 有效 |
| 已合并人物恢复限制 | 测试「合并后数据变更时拒绝自动撤销」PASS；`v320_stage1_test` 相关断言 | 有效 |
| transfer 遗留关联清理 | `FamilyPersonService::transfer` L521–L530 清理 `person_branch_members` / `person_memorial_links` / `family_event_persons` / `person_relationships`；测试 PASS | 有效 |
| 历史 `created_by` 特权权限 | `git show 7654812` 已移除 `FamilySearchService` 中 `Auth::isAdmin()` 与 `created_by` 特权分支（当前文件 `created_by` 出现次数 = 0）；`v320_release_audit_test` 通过 | 有效 |
| 公开家族访客权限 | `v320_release_audit_test`「公开家族访客不能读取 AI 工坊与草稿展馆…」PASS | 有效 |
| SSRF 防护 | `StorageBackendService` 非 local 拒绝私网/回环（代码存在）；套件安全测试 PASS | 有效 |
| webhook 空密钥防护 | `WebhookChannel::send()` 仅在 `secret !== ''` 时加签名；`tests/integration/provider-ssrf-policy.php` / webhook 测试 PASS | 有效 |
| 日志权限 0600 | `app/Core/Notify.php` 含 `0600`；`v310_search_payment_test` 等 PASS | 有效 |
| cron 兼容性（dash） | `deploy/cron-run.sh` 不用 `pipefail`（改为显式退出码判断）；`v310_doctor_schedule_test` PASS | 有效 |
| doctor 缺表和缺迁移阻断 | 本地对 v3.1 结构开发库 `jidian`：`php bin/doctor.php` exit 1，阻断 5（缺 4 表 + 4 迁移） | 有效 |
| PHP 8.5 `$argv` 兼容性 | `bin/check-person-integrity.php` 使用 `$argv ?? []`；PHPStan 0 error | 有效（本地仅 PHP 8.4 运行；8.5 由 CI 覆盖） |

## 4. 本轮新增/清理的测试库

| 库 | 用途 | 说明 |
|---|---|---|
| `jidian_test_v320_regress` | 本轮 `bin/test.sh` 测试库（`TEST_DB`） | 新建并保留（9.20 MB）；未删除 |
| `jidian_test_v320_finalcheck` | 本轮 `install --fresh --demo` 全新库验证 | 新建并保留（5.98 MB）；未删除 |
| 其它历史库 | 未触碰 | 见 `docs/reviews/V3.2.0_TEST_DATABASE_INVENTORY.md` |

## 5. 未执行 / 限制

- PHP 8.5 × MySQL 8.4 四矩阵仅能由 GitHub Actions 执行（本机缺 PHP 8.5、MySQL 8.4）；当前 HEAD 尚无专属 CI run。
- 备份/恢复真实云、生产等价环境未测（见 10/11/12 报告）。
- 无新增 P0/P1。

## 6. 是否影响发布

不影响技术质量（本机入口全绿、PHPStan 0、完整性 0 失败）；**缺少当前 HEAD 专属远程 CI（G2 NOT_VERIFIED）**与 PHP 8.5/MySQL 8.4 矩阵结果，需授权后触发（见 20 报告）。
