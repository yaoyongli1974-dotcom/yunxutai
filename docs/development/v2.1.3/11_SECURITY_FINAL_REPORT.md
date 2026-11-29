# Phase 7/9 · 安全、权限、隐私与兼容性回归

## 门禁结果

| 检查 | 结果 |
|---|---|
| PHPStan Level 5 | `vendor/bin/phpstan analyse --no-progress`：EXIT=0，[OK] No errors |
| Gitleaks / Secret Scan | `bash bin/secret-scan.sh`：EXIT=0，未发现疑似凭据 |
| PHP 语法检查 | 全部新增/修改文件 `php -l` 通过 |
| Doctor | `DB_DATABASE=jidian_test php bin/doctor.php`：退出 0，无阻断项（6 条环境警告：APP_DEBUG/APP_ENV/upload 限制/未完成工作流/未配置备份密钥） |
| 数据库迁移 | `20261129_001_workflow_status_history.php` 为最新；本轮未新增迁移；install 重复执行通过 |
| 兼容性 | 未修改 API 路径、用户数据、档案文件、备份格式；v2.1.2 GCM 备份 `min_app_version=v2.1.2` 保留 |

## 权限与隐私回归

基线测试含家庭成员/纪念人物/档案/AI 事实审核/口述会话/订单退款/导出/公开空间等权限场景；本轮未删除或弱化任何测试。`bash bin/test.sh` 194 通过 / 0 失败，包含 Phase 5 资源级权限验证。

## 变更安全审查

- 告警事件仅白名单字段；错误摘要仅允许列表；Webhook 密钥只作为 HMAC 输入，不记录。
- 恢复演练禁止生产写入、禁止修改备份、禁止落盘明文到持久目录（结束清理）。
- 数据治理默认只读，未删除真实用户档案、未修改历史订单/支付/退款记录。
