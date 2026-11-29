# v2.1.4 文件完整性只读巡检报告

## 1. 执行方式

```bash
DB_DATABASE=jidian_test php bin/file-integrity-check.php --all \
  > storage/logs/v214/file-integrity.json 2>&1
```

- 严格只读：脚本仅计算哈希、核对数据库引用并输出 JSON，不删除任何文件。
- 首次未指定 `DB_DATABASE` 时因连接到的库缺少 `archive_files.original_storage_key` 列而失败（EXIT=1）；按隔离测试库 `jidian_test` 重跑后成功（EXIT=0），失败记录保留在本文件以说明诊断过程。

## 2. 实测结果

| 项 | 实测 |
|---|---:|
| 校验文件数 | 5 |
| 哈希/大小错误 | 0 |
| 孤儿文件数 | **411** |
| 输出截断 | 否 |
| 退出码 | 0 |

## 3. 分类与对比

| 目录 | 数量 | 说明 |
|---|---:|---|
| `archives/2026/11` | 380 | 处理/转换产物，重复测试运行累积 |
| `archives/original/2026` | 31 | 原始副本残留 |

v2.1.3 文档记录孤儿数 357（另有一次共享 uploads 的干净验收库记录 363）。本轮实测 411，增加 54 个，来源为持续集成/本地测试反复生成档案产物；未发现数据库引用，也未发现哈希错误。**本轮未删除任何孤儿文件**，仅列入人工处理清单。

## 4. 核验内容

- 处理文件与原件的 sha256 / size 与 `archive_files` 记录比对：5/5 匹配。
- 孤儿发现范围为 `storage/uploads/archives`；完整清单已写入 `storage/logs/v214/file-integrity.json`（`orphans_pending_manual_review`）。
- 未自动清理；清理必须在独立任务中经人工审批后执行。

## 5. 处置建议

1. 由运维按 `archive_files.storage_key` / `original_storage_key` 白名单复核 411 个文件，确认无备份/恢复引用后再删除。
2. 清理前先执行 `bin/backup.php` 保留可恢复副本；清理后执行 `bin/doctor.php` 与 `bin/file-integrity-check.php` 复检。
3. 本项不影响 v2.1.4 放行（孤儿文件不参与工作流状态机，且未擅自删除）。
