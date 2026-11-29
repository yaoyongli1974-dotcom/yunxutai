# HTTP 响应解析安全报告（03）

## 1. 统一 8 MiB 限制

`OpenAiClient::MAX_RESPONSE_BYTES = 8388608`。`readBody()` 使用单一累计 `$total` 覆盖 chunked、Content-Length 与 connection-close/EOF 三条路径；超限抛出 `response_too_large` 并关闭连接。`ProcessingClient` 使用独立的 `$responseMaxBytes = 8388608`（与请求文件大小上限分离），WRITEFUNCTION 累计超限置标记并中止，归类 `response_too_large` 且不可重试。

## 2. 协议加固

| 场景 | 行为 | 实测 |
| --- | --- | --- |
| 重复且冲突 Content-Length | 拒绝（invalid_response） | 通过 |
| Content-Length > 8 MiB | 读取前拒绝（response_too_large） | 通过 |
| Content-Length 与实际不一致 | 拒绝 | 通过 |
| Content-Length + Transfer-Encoding | 拒绝 | 通过 |
| 非法 chunk 长度（严格十六进制） | 拒绝 | 通过 |
| chunked 累计 10 MB（100×100KB） | 拒绝 | 通过 |
| chunked 缺少终止块 | 拒绝 | 通过 |
| Connection-close 累计超限 | 拒绝 | 通过 |
| 响应头数量 > 100 | 拒绝 | 通过 |
| 单头 > 8192 字节 / 总头 > 64 KiB | 拒绝 | 通过 |
| 非法状态行 | 拒绝 | 通过 |
| HTTP 408 | unknown_result，不可重试 | 通过 |
| 读取中断 | 可识别异常 | 通过 |

## 3. 测试方式

新增原始 TCP Mock `tests/integration/http-protocol-server.php`，精确构造上述字节流；`tests/integration/provider-http-security.php` 共 17 项断言，全部通过。Mock 的 case 正则必须排除 `/`，因为客户端会在 base URL 后追加 `/chat/completions`。

## 4. 脱敏

异常消息为静态模板；API Key 与请求正文不写入异常、日志或监控标签，测试逐场景断言。
