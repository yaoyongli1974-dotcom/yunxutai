# 安全测试报告（10）

## 本轮实际执行

| 检查 | 命令 | 结果 | 证据 |
|---|---|---|---|
| 集成测试（基线） | `bash bin/test.sh` | 247/247 | `storage/logs/v216_baseline_tests.log` |
| 集成测试（改动后） | `bash bin/test.sh` | 258/258 | `storage/logs/v216_phase_a_tests.log` |
| PHPStan level 5 | `vendor/bin/phpstan analyse --no-progress` | `[OK] No errors` | `storage/logs/v216_phpstan.log` |
| PHP 语法 | `php -l`（全部改动文件） | 全部通过 | 命令输出 |

## 新增安全测试（`tests/integration/provider-ssrf-policy.php`，11 项全部通过）

1. 受限 IPv4 与特殊用途地址全部拒绝（20 个地址）。
2. 公网 IPv4 不被误杀（6 个地址）。
3. 受限 IPv6、IPv4-mapped IPv6 全部拒绝（14 个地址）。
4. 公网 IPv6 不被误杀（3 个地址）。
5. 危险 URL 由统一策略拒绝（12 个用例）。
6. DNS A/AAAA 全量检查，混合公网/内网记录被拒绝。
7. DNS 解析空结果被拒绝且目标 IP 固定、原域名保留。
8. OpenAiClient 图片下载统一走出站策略（6 个恶意 URL）。
9. Webhook 管理员配置地址受策略约束且密钥不泄露。
10. 管理端模型拉取使用统一有界出站请求。
11. ProcessingClient 复用统一策略，无独立判定副本。

## 未执行（禁止标记 PASS）

- 文件审批并发消费、文件路径穿越/符号链接、ZIP 安全、20 进程告警并发、灾备联合恢复、1000 任务容量压测。
- Gitleaks / Secret Scan：本轮未执行（v2.1.5 有本地 Secret Scan 通过记录，但不作为本轮证据）。
- 四矩阵 CI：本轮未执行。

## 安全结论
本轮新增的出站安全控制均有自动化测试且正反用例齐备；**不代表全部安全验收项已完成**，见 14 章验收清单与 `13_RC_MASTER_ACCEPTANCE_REPORT.md`。
