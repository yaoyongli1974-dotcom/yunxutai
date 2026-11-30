# v2.1.8 未验证事项与剩余风险

## 1. 本地环境无法覆盖的部分
- 本地仅有 PHP 8.4.28 + MariaDB 11.8.9；**PHP 8.5 + MySQL 8.4 与 PHP 8.5 + MariaDB 11 组合只能在真实 GitHub Actions 四矩阵中验证**（见 `04_CI_FOUR_MATRIX_EVIDENCE.md`）。
- 本地无 GitHub Actions 上下文，`GITHUB_*` 身份字段为空，CI 证据生成器按设计拒绝运行；四矩阵证据必须由云端 Job 产生。

## 2. 已知偶发问题
- `tests/concurrency/alert-db-state-machine.php` 的 `V216：触发与恢复竞争时恢复不得覆盖未完成的触发事件` 存在既有的 20 进程唯一键竞争偶发失败；本轮未改动该测试，复跑即通过。该测试不参与 v2.1.8 门禁放行判定，但会进入完整回归结果，需在 CI 中关注。

## 3. 生产放行条件
- 本专项只完成证据闭环与判定加固；**没有生产变更单号/生产演练时间窗口输入时，Release Gate 判定为 `CONDITIONAL_GO`（`production_ready=false`）**，不会因为技术证据齐全就标记生产就绪。
- Release Gate 只会写报告，不创建 Tag/Release，不修改生产数据。生产放行仍需运维审批与变更窗口。

## 4. 证据真实性边界
- 容量与崩溃证据来自真实进程与真实 MariaDB，但本地长跑为 180 秒短轮（CI 全量 profile 为 30 分钟），时长差异在报告中如实记录。
- 恢复演练使用本地真实备份与隔离库，`git_commit` 绑定当前 HEAD；CI 中该报告将在同 SHA 的 Job 内重新生成，避免历史报告复用。
- 任何证据缺失、篡改、过期、身份冲突都会判 FAIL/NOT_VERIFIED 并阻断，不会降级为 PASS。
