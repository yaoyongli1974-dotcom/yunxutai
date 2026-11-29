# 阶段 4：文件访问全链路安全（专项 D）

## 状态：核心路径安全已实施；资源授权沿用既有策略；审批令牌并发消费仍属专项 E

### 新增统一入口
- `app/Core/FilePathPolicy.php`：所有路径解析统一走 `normalizeRelative`（拒绝空、空字节、URL/双重 URL 编码、反斜杠、绝对路径、盘符、`.`/`..`/空段）→ `realpath` 根目录边界 → 逐段 `is_link` 检查 → 文件存在性与大小限制。
- `resolveTarget()` 先验证父目录真实路径，目标已存在时返回 409，避免覆盖既有纪念资料。
- `assertFileContent()` 用 finfo + 签名 + GD/`getimagesize` 实际解码校验图片/PDF，拒绝 SVG/HTML/JS 等可执行内容。

### 已接入的调用点（全仓清单见基线审查）
- `Storage::absolute()` / `delete()` / `verificationAbsolute()` / `deleteVerification()` 全部改为调用 FilePathPolicy；保留原有返回类型与静默失败语义，API 不变。
- `ArchiveService::absolutePath()`（档案馆下载）改为统一策略，不再自行用 `str_contains('..')` 判断。
- `Response::file()` 默认注入 `X-Content-Type-Options: nosniff`、`Cache-Control: private, no-store`；HTML/SVG/JS 等危险 MIME 强制降级为 `application/octet-stream` 并强制下载。
- `Storage::storeUpload()` 对图片追加真实签名/解码校验，防止扩展名伪装与脚本内容。
- 下载鉴权继续由既有控制器/服务执行：`MediaController`、`Api\MediaController`（HMAC 签名 + `Policy::canViewMedia`）、`ArchiveService::getFileVisible()`、管理员核验材料下载（`admin` 守卫）。未新增绕过渠道。

### 既有能力保留
- `ProcessingClient::validateFile()` 的 realpath 边界 + MIME/扩展名校验、`bin/file-quarantine.php` 的 realpath 边界与 `is_link` 拒绝、只读审计工具均未删除或弱化。

### 自动化测试（新增 10 项，`tests/integration/file-path-security.php`）
覆盖：路径穿越与单/双重编码、`..\\`、绝对路径、空字节、合法路径边界、符号链接逃逸、根目录类型校验、伪造 MIME/恶意 SVG/空文件、真实 PNG、文件响应安全头、删除越界、目标文件覆盖保护。全部为真实执行用例，无跳过。

### 仍未完成 / 不在本专项范围
- 文件审批令牌仍为文件存储（`storage/governance/approvals.json`），一次性并发消费、审批人/操作人/撤销与数据库事务化属于专项 E。
- 用户累计存储空间配额、管理员文件治理 API、Redis/CDN 缓存策略未新增；不修改既有权限默认值。
- ZIP/备份恢复相关路径安全属于专项 F。

### 额外修复（阶段 D 测试暴露的阶段 C 缺陷）
`AlertStateStore::evaluateAndTransition()` 与投递结果回写在文档中声称单事务，但原实现未调用 `Db::transaction()`，`SELECT ... FOR UPDATE` 锁在自动提交模式下立即释放。20 进程并发偶发产生 2 条恢复事件。现已将两处包入真实数据库事务，连续 3 次完整测试全通过，最终一次 276/276。

**判定：专项 D 路径与响应安全部分通过；整体发布仍受 B/E/F/G/H 阻断，见 `13_RC_MASTER_ACCEPTANCE_REPORT.md`。**
