# v2.1.2 备份认证加密报告

## 1. 结论

v2.1.1 的备份使用 AES-256-CBC + SHA-256 校验，但密文没有认证标签，manifest 也未认证：同时修改密文与 manifest 哈希无法被检测。v2.1.2 将新备份升级为 **AES-256-GCM 认证加密 + PBKDF2-HMAC-SHA256 密钥派生 + manifest HMAC 认证**，并保留旧 CBC 备份的只读恢复能力。

## 2. 密钥派生与加密参数

`bin/backup.php`（新备份）：

| 项目 | 值 |
|---|---|
| 密钥材料 | 环境变量 `BACKUP_ENCRYPTION_KEY`（长度 ≥ 16）；生产应从密钥管理服务注入 |
| KDF | PBKDF2-HMAC-SHA256 |
| Salt | `random_bytes(16)`，每次备份随机，写入 manifest |
| 迭代次数 | 120000（写入 manifest，可随版本升级调整） |
| 加密密钥 | PBKDF2 派生 32 字节 `encKey` |
| manifest 认证密钥 | `hash_hmac('sha256', 'manifest-auth:v2|' . base64($salt), $encKey, true)` |
| 算法 | AES-256-GCM |
| Nonce | 每个备份文件 `random_bytes(12)`，写入 manifest；不重复使用 |
| Tag | 16 字节 GCM 认证标签，写入 manifest |
| AAD | 文件名（artifact name），防止文件条目互换 |
| 明文处理 | 加密成功后 `unlink` 明文；`.enc` 文件 chmod 0600 |
| 密钥版本 | `BACKUP_KEY_VERSION`（默认 v1），写入 manifest，支持轮换 |

密钥指纹：`substr(hash_hmac('sha256', 'fingerprint', $encKey), 0, 16)`；密钥本身、派生密钥与认证密钥都不写入 manifest 或日志。

## 3. manifest v2 字段

`manifest_version=2`、`backup_id`、`created_at`、`app_version`（现在为 v2.1.2）、`database`、`db_version`（`SELECT VERSION()`）、`php`、`encryption='aes-256-gcm'`、`key_version`、`kdf`、`salt`、`iterations`、`key_fingerprint`、`restore_compatibility`、`files[{name,sha256,bytes,enc_sha256,enc_bytes,nonce,tag}]`、`manifest_auth`。

`manifest_auth` 是对 **规范化排序后的 manifest（排除自身）** 计算的 HMAC-SHA256。攻击者即使同时修改 manifest 中的哈希、文件大小、算法字段，也会因不知道认证密钥而无法生成有效 `manifest_auth`。

## 4. 恢复端校验顺序（`bin/restore-check.php`）

1. 解析 manifest，识别 v2（GCM）或旧版（CBC）。
2. v2：校验 KDF 参数范围、salt、迭代次数；用密钥派生 `encKey` 与认证密钥。
3. **先验 `manifest_auth`**，失败立即拒绝（早于任何解密与临时文件写入）。
4. 校验 `key_fingerprint`。
5. 逐文件：校验 nonce 12 字节、tag 16 字节、AAD=文件名；`openssl_decrypt(..., 'aes-256-gcm', ..., $iv, $tag, $aad)`；GCM 认证失败即拒绝。
6. 明文 SHA-256/字节数与 manifest 一致；SQL 可 gzip 解压；统计 CREATE TABLE / INSERT INTO。
7. 旧版 CBC：保留原 sha256-key 派生与 SHA-256 校验路径，用于历史备份；明确标注为遗留格式，不建议长期依赖。

## 5. 测试证据

P7（更新后）断言：

- `encryption === 'aes-256-gcm'`、`manifest_version === 2`、`manifest_auth` 存在；
- `kdf === 'pbkdf2-hmac-sha256'`，tag 为 16 字节；
- 指纹按 PBKDF2 + HMAC 重算一致；
- 明文 `.sql.gz` 不存在、密文存在、manifest 不含密钥；
- 正确密钥核验 rc=0；
- 错误密钥 rc=1；
- 密文首字节篡改 rc=1；
- **新增** manifest 字段篡改 rc=1、`tag` 字段篡改 rc=1、密文截断 rc=1。

手工烟雾测试（`DB_DATABASE=jidian_test`，key=`smoke-key-0123456789`）：正确密钥 rc=0（tables=60，inserts=57），错误密钥/manifest 篡改/密文篡改/截断均 rc=1。

## 6. 技术决策记录

- 选择 GCM 而非 CBC+HMAC 组合：单算法同时提供机密性与完整性，减少实现错误面；PHP/OpenSSL 在 8.4/8.5 与 MySQL/MariaDB 矩阵中均支持。
- 保留 CBC 读取路径：不破坏历史备份可用性；新备份不再产生 CBC。
- 未使用外部 KMS：保持与现有 `BACKUP_ENCRYPTION_KEY` 配置兼容；生产部署应通过密钥管理服务注入，并配置 `BACKUP_KEY_VERSION` 以便轮换。轮换策略见 `15_PRODUCTION_RUNBOOK.md` 与 `14_ROLLBACK_PLAN.md`。
- PHPStan 对 `openssl_decrypt` 的 stub 最多接受 7 个参数，因此 GCM 调用使用 7 参数形式（不传 `$tag_length`），功能等价。
