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

## CI Run 链接

状态：BLOCKED（未提供可用的远端 CI Run 链接）。仓库存在 `origin` GitHub remote，但本会话未执行 push，也没有远端 workflow run 的可核验证据；不伪造 Run ID。解阻：维护者推送 `v2.1.3` 分支/tag 后，从 GitHub Actions 页面回填 Run URL。
