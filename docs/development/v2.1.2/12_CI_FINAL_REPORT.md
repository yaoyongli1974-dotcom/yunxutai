# v2.1.2 CI 与质量门禁最终报告

## 1. 本地执行结果（真实命令与退出码）

| 门禁 | 命令 | 结果 |
|---|---|---|
| PHP 语法 | `git ls-files '*.php' \| xargs -n1 -P4 php -l` | rc=0，271 个文件全部 `No syntax errors` |
| PHPStan Level 5 | `vendor/bin/phpstan analyse --no-progress` | rc=0，`[OK] No errors`；未降级、未改 phpstan.neon/baseline |
| JavaScript 语法 | `find miniprogram public -name '*.js' -print0 \| xargs -0 -n1 node --check` | rc=0 |
| 本地密钥扫描 | `bash bin/secret-scan.sh` | rc=0，`受控文件中未发现疑似凭据` |
| Gitleaks | `command -v gitleaks` | 本地未安装，**未执行**；需由 CI 执行 |
| 集成测试 | `bash bin/test.sh` | rc=0，`通过：169，失败：0` |
| 迁移可重复 | `bin/test.sh` 中二次执行 `bin/migrate-v2.php` | rc=0（脚本整体成功） |
| 迁移状态 | `php bin/migrate-v2.php --status` | rc=0；`20261129_001 workflow_status_history applied` |
| Doctor | `php -d upload_max_filesize=20M -d post_max_size=25M bin/doctor.php` | rc=0，`自检完成，无阻断项`；3 条环境警告 |
| 备份安全 | P7 + 手工 smoke | 正确密钥 rc=0；错误密钥/篡改/截断 rc=1 |
| 只读运维工具 | reconcile / order / file / monitor | 均可执行；详见对应报告 |

测试计数：基线 167 个 `test()`、838 处 `check()`/`assert()`；本轮新增 2 个测试（P1 CAS/幂等/一致性、P4 原始副本失败中止），共 169 个测试、855 处检查。未删除或跳过任何既有测试。

## 2. 数据库矩阵

CI 配置（`.github/workflows/ci.yml`）要求：

- PHP 8.4 + MySQL 8.4
- PHP 8.5 + MySQL 8.4
- PHP 8.4 + MariaDB 11
- PHP 8.5 + MariaDB 11

本地环境只有 PHP 8.4.28 + MariaDB 11.8.9：**本地实际验证 1/4 组合**。其余 3 组合未在本地执行，不可声称通过。发布前必须在远端 CI 确认四组合全绿，否则维持 CONDITIONAL GO。

## 3. Doctor 警告（非阻断，生产必须处理）

1. `APP_DEBUG=true` → 生产设 `false`。
2. `APP_ENV=local` → 生产设 `production`。
3. 未配置 `BACKUP_ENCRYPTION_KEY` → 生产必须注入（≥16 字节）并按 `BACKUP_KEY_VERSION` 管理。

## 4. 备份 smoke 详情

`DB_DATABASE=jidian_test BACKUP_ENCRYPTION_KEY=<key> php bin/backup.php --keep=2` 生成 manifest v2；`restore-check.php`：

- 正确密钥：rc=0，CREATE TABLE=60，INSERT INTO=57；
- 错误密钥：rc=1；
- manifest 字段篡改：rc=1；
- 密文篡改：rc=1；
- 密文截断：rc=1；
- 明文 `.sql.gz` 已删除，`.enc` chmod 0600。

## 5. 并发数据

见 `08_PERFORMANCE_REPORT.md`：4 Worker 并发领取 20 个任务，`unique=20, duplicates=0`；P6 既有 10 子进程幂等测试通过。

## 6. 结论

本地可执行的全部门禁均通过；远端矩阵与 Gitleaks 需在 CI 侧确认。按任务书要求，不把未运行项写成已通过。
