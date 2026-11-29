# Webhook 端到端送达报告（10）

## 1. 结论：真实本地 HTTP E2E 通过

本轮不再只依赖 Log Channel。新增 `tests/integration/webhook-echo-server.php`（原始 HTTP 接收端，记录请求体与 `X-Alert-Signature` 到 JSONL）与 `tests/integration/webhook-e2e.php`。

本地 PHP 无 curl 扩展，因此 `WebhookChannel` 增加**等价 stream 传输回退**（强制 `verify_peer`/`verify_peer_name`/`allow_self_signed=false`、`follow_location=0`、`max_redirects=0`、8 秒超时、有界解析 Retry-After、不附加任何凭证）。本地实测传输层为 `stream`；CI 四矩阵含 curl，将覆盖 curl 路径。

## 2. 实测用例（6 项全部通过）

1. 正常送达：HTTP 200，接收端记录到请求；HMAC 签名与请求体匹配；请求体不含密钥。
2. HTTP 500：识别为 `http_500`、`ok=false`。
3. HTTP 429：识别为失败并解析 `Retry-After: 1` 为 `retry_after_seconds=1`。
4. 无监听端口：发送失败且耗时 < 6 秒，不无限等待。
5. 重定向/TLS 策略：源码断言两条传输路径均显式关闭重定向跟随、开启证书与主机名校验。
6. 通道注入：自定义 `AlertChannelInterface` 可注入，调用后 `Db::value('SELECT 1')` 仍为 1，告警不阻塞业务。

## 3. 密钥安全

测试密钥为 `whsec-v215-DO-NOT-COMMIT-93bd` 之类的显式测试值；生产地址与密钥仅通过 `ALERT_WEBHOOK_URL` / `ALERT_WEBHOOK_SECRET` 注入，`.env.example` 已补充文档；仓库与 Git 历史无真实 Webhook Token。

## 4. 未执行

生产 Webhook 真实地址投递：NOT_RUN（无生产访问），列入 CONDITIONAL GO。
