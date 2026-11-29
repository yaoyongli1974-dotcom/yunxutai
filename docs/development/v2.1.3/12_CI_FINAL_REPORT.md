# Phase 10/12 · CI 与质量门禁报告

## 本地复现（真实执行结果）

| 门禁 | 命令 | 结果 |
|---|---|---|
| 集成 + 并发 + 工作流 + 监控告警 | `bash bin/test.sh` | EXIT=0，通过 194，失败 0 |
| PHPStan Level 5 | `vendor/bin/phpstan analyse --no-progress` | EXIT=0，[OK] No errors |
| Secret Scan | `bash bin/secret-scan.sh` | EXIT=0 |
| PHP 语法 | `php -l`（全部新增/修改文件） | 全部通过 |
| Doctor | `php bin/doctor.php` | EXIT=0，无阻断项 |
| 迁移 | `bin/install.php` 于干净库 + 已存在库重复执行 | 全部就绪 |
| 备份认证 + 恢复 | `bin/restore-drill.php` | PASS，哈希 100% |

CI 配置 `.github/workflows/ci.yml` 保持四矩阵（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11），含 gitleaks、secret-scan、php -l、node --check、PHPStan L5、bin/test.sh、迁移状态/重复执行、Doctor。本轮**未删除测试、未降低 PHPStan 等级、未跳过核心门禁、未吞异常、未把失败退出码改成成功**。

## CI Run 链接（已回填）

- Run ID：`46223786003`
- URL：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46223786003
- 提交 SHA：`370c1efdfcae3084bcc50565555d7a82461bc713`
- 结论：`success`；四矩阵全部成功：`tests (8.4, mysql:8.4)`、`tests (8.5, mysql:8.4)`、`tests (8.4, mariadb:11)`、`tests (8.5, mariadb:11)`。
- 门禁步骤（gitleaks、本地 secret scan、PHP 语法、小程序 JS 语法、PHPStan L5、全量集成套件、迁移状态/重复执行、Doctor）全部通过。
