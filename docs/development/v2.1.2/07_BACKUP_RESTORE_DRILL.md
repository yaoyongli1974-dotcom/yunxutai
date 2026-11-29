# v2.1.2 备份恢复演练报告

## 1. 演练范围与诚实声明

本次在隔离测试环境（MariaDB 11.8.9，数据库 `jidian_test`）执行的是 **备份完整性与解密恢复检查（restore-check）**，不是把备份真正导入空库并启动应用的完整灾难恢复演练。文中“恢复成功”仅指：认证通过、解密成功、明文结构与内容检查通过。完整导入演练列为待执行项，见第 6 节。

严禁在任何情况下用备份直接覆盖生产数据库。

## 2. 演练步骤

1. 使用 `BACKUP_ENCRYPTION_KEY` 运行 `php bin/backup.php --keep=2`，生成带 manifest v2 的备份目录。
2. `php bin/restore-check.php <备份目录>` 用正确密钥执行：先验 manifest HMAC，再验指纹、nonce/tag/AAD、解密、明文 SHA-256/字节数、gzip 解压、SQL 结构统计。
3. 错误密钥重复步骤 2，期望 rc=1。
4. 依次篡改 manifest 字段、密文首字节、GCM tag 字段、截断密文，每次重复步骤 2，期望 rc=1。
5. 验证明文 `.sql.gz` 已删除、`.enc` 权限 0600、manifest 不含密钥。

## 3. 真实结果

| 项目 | 结果 |
|---|---|
| 备份生成 | 成功（`storage/backups/20261129-012651` 烟雾备份） |
| manifest | v2，`manifest_auth` 存在，`app_version=v2.1.2` 于版本常量更新后生成 |
| 正确密钥恢复检查 | rc=0；CREATE TABLE=60，INSERT INTO=57 |
| 错误密钥 | rc=1 |
| manifest 字段篡改 | rc=1 |
| GCM tag 篡改 | rc=1 |
| 密文篡改 | rc=1 |
| 密文截断 | rc=1 |
| 明文清理 | `.sql.gz` 不存在，仅 `.enc` |
| 主套件 P7 | 通过（169/169，0 失败） |

## 4. 恢复检查覆盖项

- [x] 备份文件存在、manifest 可解析。
- [x] manifest 认证有效（HMAC）。
- [x] 认证标签有效（GCM tag + AAD）。
- [x] 文件完整（enc_sha256/enc_bytes）、解密后完整（sha256/bytes）。
- [x] 密钥正确（fingerprint + 解密成功）。
- [x] SQL 结构可 gzip 解压并统计表/记录。
- [x] 算法、KDF 参数、密钥版本、PHP/DB 版本记录在 manifest。
- [ ] 真正导入空库（隔离环境）并运行迁移与业务查询。
- [ ] 文件系统档案（uploads/verifications）解包后逐一哈希校验。
- [ ] 恢复后应用启动与健康检查（Doctor）。

## 5. RPO / RTO 目标与验证方法

| 指标 | 目标 | 验证方法 |
|---|---|---|
| RPO | ≤ 24 小时（每日备份；关键时段可缩短至 1 小时） | 检查最近成功备份的 `created_at` 与备份任务日志；对比故障时刻计算实际数据丢失窗口 |
| RTO | ≤ 4 小时（含空库导入、文件解包、迁移、健康检查） | 每季度在隔离环境执行完整导入演练，记录从开始到应用就绪的墙钟时间 |
| 备份成功率 | 连续 7 天 100%，失败 1 次即告警 | 监控 `backup_status`／备份任务退出码 |
| 恢复验证频率 | 每月一次 restore-check，每季度一次完整导入 | 保存演练报告与 rc/日志 |

> 上述是目标值与验证方法，不代表已经完成完整导入演练；本次只完成了 restore-check 级别验证。

## 6. 待执行项（不完整项）

1. 在隔离环境用空数据库导入备份 SQL，运行 `bin/migrate-v2.php`，启动应用并执行 `bin/doctor.php`。
2. 校验关键业务表记录数（users/families/memorials/archives/archive_files/ai_workflows/ai_orders）与导出前一致。
3. 解包 uploads/verifications tar 并按 manifest 哈希逐文件校验。
4. 演练后销毁隔离环境，保留报告，不触碰生产数据。

这些项目未完成前，本轮发布判断为 CONDITIONAL GO（见 `13_RELEASE_ACCEPTANCE_REPORT.md`）。
