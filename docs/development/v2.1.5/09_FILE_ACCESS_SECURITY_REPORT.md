# 文件访问权限安全报告（09）

## 1. 审查结论

ALREADY_FIXED（沿用 v2.1.4 能力）+ 新增只读审计与隔离工具。未改动现有授权链路。

## 2. 现有防护（实测代码路径）

- 档案下载：`app/routes.php:211` → `ArchiveController::download()` → `ArchiveService::getFileVisible()` → `Policy::can('file.download', 带 resource)`；跨家族返回 404；`Policy.php:208-211` 禁止仅凭角色下载全部文件。
- 软删除：`getVisible()` 限制 `status IN ('active','archived') AND deleted_at IS NULL`。
- 纪念馆媒体：Web 路由服务端鉴权；签名 URL 绑定 `media.visibility`、TTL 300 秒，失败统一 404；`Cache-Control: no-store`。
- 核验材料：`Admin\VerificationController` 要求 `role === 'admin'`，文件位于 Web 根目录外。
- 上传：finfo 真实 MIME 白名单、服务端随机文件名、大小上限 20/50 MB、档案上传 GD 解码 + 双哈希 + 原始副本校验；Web 上传/删除有 CSRF 与限流。
- Web 根隔离：nginx 拒绝 `/storage/`、`/app/`、`/bin/`、`/docs/`、点文件及 `.env|.sql|.log|.md|.sh`。

## 3. 本轮新增验证

`tests/integration/file-asset-audit.php` 3 项：只读模式强制、报告结构含 A–H、审计前后文件哈希快照一致。`tests/integration/file-quarantine.php` 3 项：计划只读且含 SHA-256、无审批令牌拒绝执行且文件不动、审批后隔离哈希保持一致并可回滚（仅使用自建临时文件）。

## 4. 残留风险

路径穿越防护仍为 `..`/前导 `/` 子串判断 + `realpath` 包含校验（隔离工具），既有下载/删除路径未全面改为 realpath 包含；`MediaSign` 不绑定纪念馆后续状态变化。均列入 `18_KNOWN_LIMITATIONS.md`。
