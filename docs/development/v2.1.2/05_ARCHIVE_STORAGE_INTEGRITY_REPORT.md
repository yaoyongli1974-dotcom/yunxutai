# v2.1.2 原始档案与文件存储完整性报告

## 1. 结论

修复了 JPEG 重编码场景下“原始副本复制失败仍继续上传、原始字节被覆盖”的真实缺陷；现在原始副本保存或校验失败会 **中断整个上传流程**、清理已写文件、不落库。双哈希与真实文件内容一致，文件存储与数据库记录之间提供只读巡检与补偿式清理。

## 2. 原始缺陷与修复

原实现（`app/Core/Storage.php::storeArchiveUpload()`，v2.1.1）：

```php
if (mkdir($originalDir, 0775, true) || is_dir($originalDir)) {
    if (copy($target, $originalPath)) {
        // 记录 original_*
    }
}
// 无论复制是否成功，继续执行 imagejpeg($image, $target, 88) 覆盖目标文件
```

问题触发条件：GD 可用、MIME=image/jpeg、原始目录创建失败或 `copy()` 失败（权限/磁盘/路径竞争）。结果：原始文件未保存，但处理文件覆盖了上传字节，数据库仍记录上传成功，`original_kept=0` 且不可追溯。

v2.1.2 修复：

- 原始目录创建失败 → 删除临时目标文件并 `RuntimeException`（上传中止）。
- `copy()` 失败 → 删除临时目标文件与可能产生的部分原始副本并抛出异常。
- 复制后立即 `hash_equals($originalSha256, hash_file('sha256', $originalPath))` 校验；不一致则清理两文件并中止。
- `imagejpeg()` 返回 false → 删除目标与原始副本并中止。
- 只有复制与校验都成功后才设置 `original_storage_key` / `original_kept`。
- 其他格式与非重编码路径保留原有行为；GIF 伪造等既有安全测试未改动。

## 3. 上传流程（当前）

1. `move_uploaded_file` 到临时目标路径。
2. 校验 MIME/大小，计算原始 SHA-256 与大小。
3. JPEG + GD：保存并校验原始副本（失败即中止）。
4. 生成处理文件，计算 `processed_sha256`。
5. `ArchiveService::create()` 在数据库事务中写入档案与文件记录（含双哈希）。
6. 成功后由调用方清理临时路径；异常路径在 Storage 内清理已写文件。

> 文件系统与数据库无法共享同一事务：本轮采用“先落文件、校验、后落库；失败时删除未提交文件”的补偿策略，并提供只读巡检工具发现残留孤儿文件（不自动删除）。

## 4. 哈希与巡检

- `archive_files` 字段：`sha256`（可下载处理文件）、`original_sha256`、`original_size`、`original_storage_key`、`processed_sha256`、`processing_*`、`original_kept`、`verified`（由 `20261128_009_archive_file_hashes` 引入，本轮未修改）。
- `bin/file-integrity-check.php`（新增，只读）：
  - 逐条核对数据库中 `storage_key` / `original_storage_key` 对应文件是否存在、SHA-256 与字节大小是否一致；
  - 路径含 `..` 视为错误；
  - 扫描 `storage/uploads/archives` 下未被数据库引用的文件，列为“待人工处理孤儿文件”，**不删除**；
  - 默认仅显示前 20 条孤儿，`--all` 输出完整清单；退出码 1 表示存在缺失/篡改，0 表示已登记记录完整（孤儿单独计数）。
- 真实运行（测试库）：检查 5 个已登记文件，0 个错误；发现 309 个历史遗留孤儿文件（此前会话的上传测试产物，`install --fresh` 只重置数据库不清理 uploads），已列为人工处理项。

## 5. 测试证据

- 既有 P4：JPEG 双哈希与真实文件一致、原始副本保留、伪造 GIF 拒绝、清理删除两份文件。
- 新增 P4：`原始副本无法保存时上传中止，不落库且不留孤儿文件` — 将原始目录替换为普通文件制造 `copy()` 失败，断言 HTTP 上传失败、无 `archive_files` 记录、无新处理文件残留，`finally` 恢复目录。
- 覆盖的故障注入：目录创建失败（同类分支）、复制失败、哈希校验失败、`imagejpeg` 失败（代码路径均 fail-closed）。未模拟磁盘满/临时目录不可写的底层 errno，但这两类错误同样走上述 fail-closed 分支。

## 6. 限制

- 数据库提交后、调用方清理临时文件前的进程崩溃可能留下孤儿文件；巡检工具负责发现，人工确认后处理，不做自动删除。
- 未实现文件系统级原子替换（rename 在同一文件系统内已由上传流程使用），跨分区部署需确保 uploads 目录与临时目录同分区。
