# Phase 3 · 备份安全报告

## 既有能力（v2.1.2，已复核）

- `bin/backup.php`：AES-256-GCM 认证加密；PBKDF2 派生；manifest HMAC；密文 SHA-256；密钥指纹。
- `bin/restore-check.php`：密钥指纹、manifest HMAC、AES-GCM tag、密文/明文 SHA-256、表与行数统计。
- manifest 含 `restore_compatibility.min_app_version = v2.1.2`，保留旧版恢复兼容声明；本轮未改加密格式，v2.1.2 加密备份仍可恢复。
- 旧版 AES-256-CBC 备份的兼容策略：保留既有解密路径（未在本轮删除/改写）；新备份一律 GCM。

## 本轮新增

- `bin/restore-drill.php`：只读生产备份、隔离库/隔离目录恢复；禁止生产 DROP/TRUNCATE；禁止覆盖生产目录；恢复产物解密到临时目录并在结束后清理明文，仅保留审计报告。
- 安全保障：备份口令与密钥不写日志；报告只含摘要/哈希/耗时/统计。

## 证据

- 备份目录 `storage/backups/20261129-120441` 生成成功。
- 错误密钥、篡改 manifest、截断密文、缺少 `database.sql.gz.enc` 四类故障注入均返回非零退出码与明确错误码（E_AUTH）。
- `bash bin/secret-scan.sh` 退出 0，未发现疑似凭据。
