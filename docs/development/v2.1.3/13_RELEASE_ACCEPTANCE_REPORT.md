# v2.1.3 生产放行验收报告

## 逐项结论

| 验收项 | 结论 | 代码/函数 | 测试 | 实测结果 |
|---|---|---|---|---|
| 步骤 processing 真实持久化 | 通过 | `AiWorkflowService::applyStepTransition()/process()` | workflow-step-transition.php | 持久历史齐全 |
| 无 queued 直达终态 | 通过 | `STEP_TRANSITIONS` + CAS | 同上 | 非法转换全部拒绝 |
| Web 只领取指定任务 | 通过 | `claimOneById()` + `AiWorkshopController` | web-claim-single.php | 6/6 通过 |
| 旧 Worker 不覆盖新结果 | 通过 | fencing + execution_id | crash-recovery.php | 4/4 通过 |
| 完成与取消并发安全 | 通过 | 事务 + CAS + 权限 | workflow-step-transition.php | 通过 |
| AES-256-GCM 认证 | 通过 | `bin/backup.php`/`restore-check.php` | 故障注入 | 错误密钥/篡改均失败 |
| 隔离库真实恢复 | 通过 | `bin/restore-drill.php` | 06 号报告 | PASS，哈希 100% |
| Doctor 无阻断项 | 通过 | `bin/doctor.php` | 本地实测 | 无阻断项 |
| 告警送达 + 恢复通知 | 通过 | AlertDispatcher + LogChannel | alert-closure.php | JSONL 送达记录 |
| 四矩阵 CI | 通过 | `.github/workflows/ci.yml` | Run 46223786003 | 四矩阵 success |
| PHPStan L5 / Secret Scan | 通过 | – | 本地命令 | EXIT=0 |
| 历史数据治理 | 已分类/未清理 | file-integrity-check | 只读扫描 | 357 孤儿，未删除 |
| Provider 完整超时矩阵 | 部分限制 | AiClientFactory/ProcessingClient | Mock 测试 | 详见 10/16 |
| 8 Worker 压测 | BLOCKED | – | – | 无压测环境 |

## 环境与证据

- PHP 8.4.28；MariaDB 11.8.9（本地验收）；MySQL 8.4 由 CI 矩阵覆盖（本会话无远端 Run）。
- 恢复演练时间：2026-11-29 12:04:42 +08:00；实际恢复耗时 1631 ms；RPO/RTO 见 06 号报告（仅环境实测，不外推生产）。
- 告警送达：tests/monitoring/alert-closure.php 真实 CLI + 临时通道，已记录 firing 与 recovered 事件。
- 测试统计（统一口径）：总 194 / 通过 194 / 失败 0 / 跳过 0 / 不适用 0（BLOCKED 项单列于上表，未计入测试统计）。
- CI Run ID：`46223786003`；URL：https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46223786003；四矩阵全部 success。
- 发布提交 SHA：`370c1efdfcae3084bcc50565555d7a82461bc713`；Tag：`v2.1.3`。

## 发布结论：**CONDITIONAL GO**

条件：① P0 全部通过，四矩阵 CI 已绿并有真实 Run 证据；② 剩余风险为明确隔离的非核心项：8 Worker 压测环境缺失、OpenAI Client 独立连接超时未显式设置、历史孤儿文件需人工审批后处理。责任人：QA/后端/数据 owner；期限：放行后一个迭代内完成压测与数据审批。未发现 NO-GO 触发条件（无非法状态转换路径、无 Web 批量占用、旧 Worker 不能覆盖、备份可真实恢复、哈希 100%、迁移安全、权限测试通过、本地门禁全绿）。
