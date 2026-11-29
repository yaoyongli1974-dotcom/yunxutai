# Phase 5 · 历史数据治理与文件完整性报告

## 只读扫描结果（未删除任何文件/数据）

`DB_DATABASE=jidian_test php bin/file-integrity-check.php --json --all`：

| 类别 | 数量/结论 |
|---|---|
| 数据库有记录、文件不存在 | 0（errors=0） |
| 文件存在、数据库无记录（孤儿） | 357（截断展示；按目录：archives/2026=335、archives/original=22） |
| 文件哈希不匹配 | 0 |
| 文件大小不匹配 | 0 |
| 文件版本关联异常 | 0 |
| 家庭归属不一致 | 0（扫描器无此类错误输出） |
| 软删除记录对应文件 | 未发现 |
| 测试夹具 / 临时文件 | 孤儿文件主要来自历史测试与性能种子，未自动认定、未删除 |
| 无法判定归属的文件 | 同上，列入人工处理清单 |

`DB_DATABASE=jidian_test php bin/ai-workflow-reconcile.php`：`checked=50 issues=4`，均为 v2.1.2 已知历史测试数据：workflow 8（cancelled_with_active_steps + status_history_missing）、workflow 14（step_transition_missing）、workflow 27（step_processing_without_lease）。本轮**未修改**这些历史记录。

## 干净验收环境

新建 `jidian_accept_v213`（`bin/install.php` + 全部迁移，未导入历史夹具）：
- `ai-workflow-reconcile.php`：`checked=0 issues=0`，退出 0。
- `file-integrity-check.php`：`checked_files=0 errors=0`；共享 uploads 目录仍有历史孤儿文件 363 个（跨库共享，非该库产生），仅分类不删除。

## 清理原则与审批状态

默认只读；输出清单+SHA-256+原始路径+关联 ID 的清理计划后方可人工审批。本轮未获得生产清理授权，故**未执行任何删除/归属修改/工作流状态修改**，状态：BLOCKED（需人工审批）。生产数据无未经批准修改。
