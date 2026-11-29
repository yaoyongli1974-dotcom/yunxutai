# 文件资产只读审计报告（07）

## 1. 重新扫描结论

任务书中的 411 是 v2.1.4 历史值，**不得作为当前数量**。本轮重新扫描：

- 旧工具 `DB_DATABASE=jidian_test php bin/file-integrity-check.php --all`：checked_files=5，orphan_count=**453**（`archives/2026/*` 415 + `archives/original/*` 38）。
- 新工具 `php bin/file-asset-audit.php --scan --readonly`：scanned_files=**1337**，db_references=14，orphan_count=**415**（A=415、B=1、D=909、OK=13），total_bytes=71,546,658，hash 异常 0，不可读 0。

两者口径不同：新工具纳入 `storage/verifications`、`storage/backups` 与 `media` 引用，并将备份/原始副本单列为 D 类，不计入"孤儿"。报告中同时保留两个实测数字，避免口径混淆。

## 2. 新工具约束

- 必须显式 `--scan --readonly`；缺少 `--readonly` 退出码 2，不执行扫描。
- 流式 `hash_file('sha256', ...)`，大视频不整文件入内存；哈希失败记录为 G 类，不删除。
- 只读：不 unlink、不 rename、不写业务库；测试对 `storage/uploads/archives` 做前后哈希快照，字节完全一致。
- 报告：`storage/logs/v215/file-asset-audit.json`。

## 3. 权限与越权

既有机制：档案下载经 `ArchiveService::getFileVisible()` + `Policy::can('file.download', resource)`，跨家族 404；软删除档案禁止下载；核验材料仅管理员且位于 Web 根目录外；nginx 拒绝 `/storage/`、`/app/`、`/bin/`、`/docs/` 与敏感扩展名。残留注意点：签名媒体 URL 仅绑定 `media.visibility` 与 300 秒 TTL，不重新校验纪念馆后续状态变化（v2.1.4 已知限制，本轮未改）。

## 4. 交付原则

本轮**零删除**。任何隔离/永久删除需人工审批，永久删除不在本轮自动化范围。
