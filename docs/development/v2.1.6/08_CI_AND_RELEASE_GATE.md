# 阶段 8：CI、发布门禁与生产运维闭环（专项 H）

## 状态：门禁代码已完成；真实 CI Run ID 与生产窗口证据待回填

### 已实施
- `.github/workflows/ci.yml`：
  - 保留 PHP 8.4/8.5 × MySQL 8.4/MariaDB 11 四矩阵，所有既有检查（Gitleaks、Secret Scan、PHP/JS 语法、PHPStan L5、集成测试、迁移状态/重复执行、Doctor、凭据 grep）逐项执行。
  - `bin/test.sh` 输出真实日志并在同一步记录退出码；Doctor 退出码写入证据文件；Gitleaks Run ID 写入证据文件。
  - `load-matrix`：PR 仅 1 Worker/100 任务轻量回归；main 定时（每周一）与 `workflow_dispatch`/RC 运行 2/4/8 Worker 档位；完整档位附加 30 分钟长跑与 Worker 崩溃注入。
  - 新增 `release_gate` job：依赖 tests + load-matrix，下载真实证据后调用 `bin/release-gate.php`；skipped 不会标记为 PASS。
- `bin/ci-evidence.php`：采集本次 `GITHUB_RUN_ID`/attempt/SHA/ref、PHP 与数据库版本、集成测试日志中的真实通过/失败数、执行命令清单，`skipped_marked_as_pass=false`。
- `bin/release-gate.php`：校验版本一致性、干净工作区、配置模板、安装/升级/灾备脚本语法、迁移状态、回滚策略、Secret Scan/Gitleaks 证据、四矩阵证据、恢复演练 RPO/RTO、容量 1000/8/1800s、生产窗口变更单；任一缺失即 `NO-GO`；**绝不创建 Tag/Release**。

### 本地实测（提交后复跑）
- `DB_DATABASE=jidian_test ... php bin/release-gate.php --out=storage/logs/v216/release-gate-final.json` → `NO-GO`。
- 12 项检查中 9 项 PASS：版本一致性、干净工作区、配置模板、安装/升级脚本、迁移状态、回滚策略、Secret Scan、恢复演练（RPO 1 秒 / RTO 2 秒）、容量（46656 任务 / 1801 秒 / 1000 任务每轮 / 8 Worker / 不变量全通过）。
- 3 项 FAIL，全部为外部证据缺失：`gitleaks_evidence`（无本次 Run ID）、`four_matrix_ci`（无本次四矩阵证据文件）、`production_window`（无生产/预发演练时间与变更单号）。没有用历史报告或 skipped 冒充本次通过，脚本不会创建 Tag/Release。
- YAML 已通过 `yaml.safe_load` 解析（jobs：tests、load-matrix、release_gate）；新增 PHP 脚本 `php -l` 通过。

### 待真实环境回填
- 四矩阵 GitHub Actions Run ID、各矩阵测试命令退出码与真实数据库版本（MySQL 8.4 与 MariaDB 11）。
- RC 完整容量报告产物、生产/预发联合恢复演练时间、变更单号。

**判定：本地门禁 9/12 PASS、3 项外部证据阻断；未取得真实 CI 与生产证据前，RC 维持 NO-GO。**
