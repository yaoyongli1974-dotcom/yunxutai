# v2.1.2 最终安全报告

## 1. 门禁结果（真实执行）

| 门禁 | 命令 | 结果 |
|---|---|---|
| PHP 语法 | `git ls-files '*.php' \| xargs -n1 -P4 php -l` | PASS，271 个文件无语法错误，rc=0 |
| PHPStan Level 5 | `vendor/bin/phpstan analyse --no-progress` | PASS，无错误，rc=0（未降级、未改 baseline） |
| JavaScript 语法 | `find miniprogram public -name '*.js' -print0 \| xargs -0 -n1 node --check` | PASS，rc=0 |
| 本地密钥扫描 | `bash bin/secret-scan.sh` | PASS，“受控文件中未发现疑似凭据”，rc=0 |
| Gitleaks | `gitleaks detect --no-git --redact -p .` | **未安装，本地未执行**；需在 CI 中确认 |
| 集成测试 | `bash bin/test.sh` | PASS，169 通过 / 0 失败，rc=0 |
| 迁移可重复 | `bin/test.sh` 内二次执行 `bin/migrate-v2.php` | PASS |
| 迁移状态 | `php bin/migrate-v2.php --status` | 全部 applied，含 `20261129_001 workflow_status_history` |
| Doctor | `php -d upload_max_filesize=20M -d post_max_size=25M bin/doctor.php` | PASS，无阻断项；3 条环境警告 |
| 备份安全 | P7 + 手工烟雾 | PASS，篡改/错误密钥/截断均被拒绝 |
| 并发/幂等 | P6、C2、P1 新增测试 | PASS |

Doctor 警告（非本轮代码缺陷，生产部署必须处理）：`APP_DEBUG=true`、`APP_ENV=local`、未配置 `BACKUP_ENCRYPTION_KEY`。

## 2. 本轮安全相关修改

1. **备份认证加密**：CBC+SHA-256 → AES-256-GCM + PBKDF2 + manifest HMAC；认证失败拒绝恢复，错误密钥/篡改/截断均无法恢复。详见 `06_BACKUP_ENCRYPTION_REPORT.md`。
2. **文件原始副本 fail-closed**：修复复制失败仍上传成功、原始字节被覆盖的缺陷；故障注入测试验证不落库、不留孤儿。详见 `05_ARCHIVE_STORAGE_INTEGRITY_REPORT.md`。
3. **并发写入 fencing**：完成/取消/失败路径 CAS + lock_version + 影响行数断言，旧 Worker 无法写入。详见 `03_AI_WORKFLOW_CONCURRENCY_REPORT.md`。
4. **状态历史审计**：新增 `ai_workflow_status_history`，操作主体、前后状态、错误码、Worker 均有记录；与业务更新同事务。
5. **只读巡检工具**：工作流一致性、订单对账、文件完整性巡检均不修改生产数据，不自动删除文件或修正账务。

## 3. 未降低的既有防护

- 未删除或跳过任何安全测试（P4 双哈希、P4 伪造 GIF、P5 口述权限、P6 幂等、P7 备份、C2 fencing 均保留并通过）。
- 未修改历史迁移，未删除迁移，新增迁移可重复执行。
- 未降低 PHPStan 级别（保持 Level 5），未修改 baseline 以绕过问题。
- 未改变既有 API 语义、权限模型或数据结构含义。
- 未将真实用户数据复制到测试环境；测试使用 `install --fresh --demo` 生成的演示数据。

## 4. 敏感数据保护

- 密钥不写入 manifest、日志或审计报告；manifest 只含指纹、salt、KDF 参数。
- 日志脱敏：AI 错误只记 `error_hash` 与分类；通知失败只记消息哈希；备份输出不含密钥。
- 资源级权限：口述会话、档案导出、AI 工作流取消均通过 `Policy::require` 且核对家族归属/创建者。
- 路径穿越防护：`Storage::absolute()`/`delete()` 与巡检工具拒绝含 `..` 的存储路径。

## 5. 风险清单（CONDITIONAL GO 依据）

| 风险 | 等级 | 控制措施 |
|---|---|---|
| PHP 8.5 + MySQL 8.4 / MariaDB 11 矩阵本地未运行 | 中 | 由 CI 远端矩阵验证；发布前必须确认 4 组合全绿 |
| Gitleaks 本地未安装 | 低 | CI 中执行；本地 secret-scan 已通过 |
| 完整备份导入演练未执行（仅 restore-check） | 中 | 按 `07_BACKUP_RESTORE_DRILL.md` 待执行项，每季度一次隔离演练 |
| 测试库存在 315 个历史孤儿上传文件 | 低 | 巡检工具列为人工处理，未自动删除；生产环境需复核 |
| 演示/故障注入数据存在 2 条一致性告警（workflow 8/14） | 低 | 非运行缺陷；验收环境使用干净数据集复核 |
| Doctor 三项环境配置警告 | 中 | 生产部署前设置 `APP_DEBUG=false`、`APP_ENV=production`、注入 `BACKUP_ENCRYPTION_KEY` |
