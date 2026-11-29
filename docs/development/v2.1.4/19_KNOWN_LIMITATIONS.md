# v2.1.4 已知限制与未通过项

> 本文件按“真实填写、不编造”原则记录。未执行的测试标记为 BLOCKED / NOT_RUN，不以预期值替代实测值。

## 1. 环境限制（BLOCKED，本机）

| 项 | 状态 | 说明 |
|---|---|---|
| MySQL 8.4 实测 | BLOCKED | 本机仅有 MariaDB 11.8.9；由 CI 矩阵覆盖，本机未执行 |
| PHP 8.5 实测 | BLOCKED | 本机仅有 PHP 8.4.28；由 CI 矩阵覆盖，本机未执行 |
| Provider 连接阶段超时事件 | BLOCKED | 本机存在透明 TCP 代理，保留地址端口立即“连接成功”，无法复现 SYN 挂起；代码路径已实现，用无监听本地端口验证 network_error 分类 |
| 生产环境验证 / 真实 Webhook | NOT_RUN | 无生产权限，按运维手册在部署后执行 |
| gitleaks GitHub Action | NOT_RUN（本机） | 本机执行 `bash bin/secret-scan.sh` 通过；Action 在 CI 侧运行 |

## 2. 功能限制

- Provider 不提供稳定幂等键：请求已发出但响应丢失时，结果保持“不确定”分类，不伪装成功，也不盲目重试。
- Provider 客户端没有在途取消信号：取消发生在工作流层，旧请求结果由 fencing 拒绝；Provider 层主动中断请求记为 PARTIAL。
- `workflow_consistency` 告警规则已存在且指标实时计算，但没有专门的 firing 注入测试（PARTIAL）。
- 告警 Webhook 通道未在本轮测试（测试使用 log channel）；生产接入需配置与验证。
- 死锁指标依赖 `SHOW GLOBAL STATUS` 权限；无权限时采集为 0，会漏报。
- 8 Worker / 1000 任务压测在 CI 中仅 `workflow_dispatch` 手动触发，不在每次 PR/main 自动运行；本机已有真实 MariaDB 11 + PHP 8.4 证据。
- `file-integrity-check.php` 首次未指定 `DB_DATABASE` 时因库结构不匹配失败；使用隔离测试库后通过。生产运行需显式指定正确的库。

## 3. 历史遗留

- 孤儿文件实测 411 个（v2.1.3 文档记录 357）。本轮严格只读巡检，未删除任何文件；清理需人工审批并先备份。
- v2.1.3 验收报告中“Tag SHA 与声明 commit 不一致”的历史证据问题：本轮在 `00_BASELINE_REPORT.md` 如实记录，不改写历史文档。
- v2.1.4 Tag 仅在全部放行条件满足、CI 核验完成后创建；本文件更新前不得创建。

## 4. 安全残余风险

- `revokeSessionConsent()` 已改为经统一状态机取消步骤，但“撤销授权 + 合法 fencing token 回写”的组合场景尚未在专门测试中覆盖（现由 `cancel` 类测试间接覆盖）；下一轮补强。
- Web 视图仍展示工作流级 `error_message`（经 `e()` 转义），未做更细粒度分类；无堆栈、密钥或路径泄露。

## 5. 性能口径

压测数据均来自 12th Gen i7-1260P / 16 vCPU / 15 GiB / MariaDB 11.8.9 / PHP 8.4.28 / demo Mock Provider 的本机环境，不代表生产容量。吞吐从 1 Worker 的 121.80/s 降至 8 Worker 的 68.78/s，说明本机写入/调度已成为瓶颈；生产容量需在目标环境重新压测。
