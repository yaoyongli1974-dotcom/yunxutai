# 安全扫描报告（16）

## 1. 实测

- `bash bin/secret-scan.sh` → 退出 0，输出"受控文件中未发现疑似凭据"（`storage/logs/v215_secret_scan.log`）。扫描范围为 `git ls-files` 且排除 `docs/`、`tests/`，模式为 `scheme://user:pass@`。
- `git grep` 拒绝模式（CI 步骤）：未在本次本地执行；`.env.example` 已确认为占位值，无真实密钥。
- Gitleaks：本地 `command -v gitleaks` 未安装，标记 **NOT_RUN**；CI 使用 `gitleaks/gitleaks-action@v3` 全量执行。不得据此宣称本地通过。

## 2. 敏感信息检查

- Provider 异常消息为静态模板，测试断言 API Key 与请求正文不出现。
- 告警事件经 `sanitize()` 白名单；错误经 `sanitizeError()` 允许列表；注入 `user_email`/`api_token`/`oral_transcript` 的既有测试通过。
- Webhook 测试密钥为显式假值；HMAC 签名与请求体匹配且请求体不含密钥。
- 隔离审计记录只保存审批令牌的 SHA-256，不保存令牌本身。
- `.env.example` 新增 `ALERT_*` 均为空占位；生产地址/密钥必须通过环境变量注入。

## 3. 未解决

Gitleaks 需 CI 实跑；生产凭据扫描需发布检查单确认。
