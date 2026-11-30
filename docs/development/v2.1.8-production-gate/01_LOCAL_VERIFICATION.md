# 本地验证结果（v2.1.8 后续专项）

## 语法、静态检查与差异

| 检查 | 命令 | 结果 |
| --- | --- | --- |
| PHP 语法 | 对全部新增/修改 PHP 执行 `php -l` | 全部 `No syntax errors detected` |
| PHPStan | `./vendor/bin/phpstan analyse --no-progress` | `[OK] No errors`（level 5，无新增 baseline） |
| 差异格式 | `git diff --check` | 无输出（通过） |

## 完整回归

- 命令：`bash bin/test.sh`（含原有 v2.1.3/5/6/7/8 全部专项与新增生产门禁专项）。
- 结果：`REG_EXIT=0`，`通过：346，失败：0`。
- 新增区块标记：`[v2.1.8 生产门禁专项测试]`，24 项全部通过（含受控签发工具正负向测试）。
- 说明：一次中间运行曾命中既有 `V216：20 进程同时触发同一告警只产生一个有效投递` 的偶发竞态（本轮未改动该模块），重跑后为 346/0，未跳过、未降级。

## 新增负向测试（全部真实执行）

- 变更单号为空/格式错误、审批状态未通过、审批过期、窗口未开始/已结束、演练早于审批、演练失败、证据缺失、哈希错误、SHA/版本不一致、重复 evidence_id、登记簿损坏、签名缺失/错误密钥、环境混淆、无密钥 NOT_VERIFIED、Tag 上下文拒绝、时区边界与无时区拒绝、落盘证据篡改、三态不可降级、`production_ready` 只在 GO 为 true、报告四态校验、预检未验证项、真实 SIGKILL + 租约回收 + 存活 Worker 重新领取 + 终态一致性、数据库端口不可用与不可写目录。
- SIGKILL 测试核对真实 PID 文件与 `/proc` 退出状态；租约字段到期通过数据库真实更新加速等待，回收/领取/执行均由服务端真实代码完成，无模拟返回值。
- 磁盘空间不足与系统重启后的状态恢复在 CI/本地容器中无法安全真实触发，报告标记 NOT_VERIFIED，未伪造 PASS。

## 本地门禁预检

- 未提交代码且无云端证据时：`bin/release-gate.php --expect-version=v2.1.8 --expected-run-id=<none> ...` 返回 NO_GO，报告 `production_ready=false`、`release_authorized=false`，未创建任何 Tag/Release。
- `--require-go` 路径在缺少完整 GO 时返回非零，供下游发布脚本阻断。
