# 安全测试报告（10）

## 本轮实际执行

| 检查 | 命令 | 结果 | 证据 |
|---|---|---|---|
| 集成测试（基线） | `bash bin/test.sh` | 247/247 | `storage/logs/v216_baseline_tests.log` |
| 集成测试（专项 A 后） | `bash bin/test.sh` | 258/258 | `storage/logs/v216_phase_a_tests.log` |
| 集成测试（专项 C 后） | `bash bin/test.sh` | 267/267 | `storage/logs/v216_phase_c_tests.log` |
| 集成测试（专项 D 后） | `bash bin/test.sh` | 276/276 | `storage/logs/v216_phase_d_final.log` |
| 并发稳定性复跑（事务修复后） | `bash bin/test.sh` ×3 | 全通过 ×3 | `storage/logs/v216_phase_d_fix{1,2,3}.log` |
| 集成测试（专项 B 后） | `bash bin/test.sh` | 284/284 | `storage/logs/v216_phase_b_final.log` |
| 集成测试（专项 E 后） | `bash bin/test.sh` | 292/292 | `storage/logs/v216_phase_e_tests.log` |
| 集成测试（专项 F 后） | `bash bin/test.sh` | 301/301 | `storage/logs/v216_phase_f_tests5.log` |
| 集成测试（专项 G/H 后，最终） | `bash bin/test.sh` | 301/301 | `storage/logs/v216_phase_gh_tests.log` |
| PHPStan level 5（最终） | `vendor/bin/phpstan analyse --no-progress` | `[OK] No errors` | `storage/logs/v216_phase_gh_phpstan.log` |
| Secret Scan（最终） | `bash bin/secret-scan.sh` | 通过 | 命令输出 |
| PHP 语法 | `php -l`（全部改动文件） | 全部通过 | 命令输出 |
| CI 工作流语法 | `python3 -c 'import yaml; yaml.safe_load(...)'` | 通过（3 个 job） | 命令输出 |
| 发布门禁本地复跑 | `php bin/release-gate.php` | NO-GO（9/12 PASS，3 项外部证据缺失） | `storage/logs/v216/release-gate-final.json` |
| 30 分钟容量长跑 | `php tests/concurrency/workflow-long-running.php --duration=1800 --tasks=1000 --workers=8` | PASS（46656 任务 / 0 失败 / 1801 秒 / 不变量全通过） | `storage/logs/v216/long-running-v216-long/long-running-report.json` |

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

## 专项 C 新增测试（`tests/concurrency/alert-db-state-machine.php`，9 项全部通过）

真实多进程 CLI 子进程共享数据库：20 进程触发/恢复/竞争、10 进程重复监控命令、死信积压与人工重投、人工关闭审计、脱敏、故障注入与租约过期恢复。详见 `03_ALERT_CONCURRENCY_AND_OUTBOX.md`。

## 专项 D 新增测试（`tests/integration/file-path-security.php`，9 项全部通过）

路径穿越/单双编码/绝对路径/空字节拒绝、合法路径 realpath 边界、符号链接逃逸、根目录类型、伪造 MIME 与恶意 SVG、真实 PNG、文件响应 nosniff/no-store/危险 MIME 强制下载、删除越界与目标覆盖保护。

## 专项 B 新增测试（`tests/integration/provider-idempotency.php`，8 项全部通过）

request_id 生成、成功同键重复预约拒绝、不确定结果禁止重发、RETRYABLE 才允许新 request_id、异常分类矩阵、人工对账幂等与积压列表、10 进程并发预约仅 1 个成功、对账 CLI 输出与脱敏。

## 专项 E 新增测试（`tests/integration/file-asset-lifecycle.php`，8 项全部通过）

令牌摘要存储、撤销/哈希不符/过期拒绝、隔离—回滚—一次性消费闭环、10 进程并发消费仅 1 成功、状态机拒绝 DELETED 与跳步、引用核对只读、v2.1.5 兼容令牌一次性消费。

## 专项 F 新增测试（`backup-archive-safety.php` 6 项 + `restore-drill-faults.php` 3 项全部通过）

tar 合法归档与真实 GNU tar 校验/解压、路径穿越/绝对路径/盘符/链接/设备/扩展头/重复条目/校验和/截断/超大声明拒绝；真实隔离库与文件联合恢复 PASS（RPO/RTO 实测字段齐全）；7 类故障注入均产生 FAIL 报告且源备份清单哈希未变。

## 未执行（禁止标记 PASS）

- Gitleaks：仅 CI 工作流配置，本地未执行；无本次 Run ID，门禁因此 FAIL。
- 四矩阵 CI（PHP 8.4/8.5 × MySQL 8.4/MariaDB 11）：本轮未在 GitHub Actions 实跑；本地仅 MariaDB 11.8.9 / PHP 8.4.28。
- 生产/预发联合演练窗口、真实 Provider 对账：无运维授权与凭证，门禁因此 FAIL。
- 长跑明确未覆盖项：真实 Provider 网络超时、生产 Webhook 不可用、存储卷故障、磁盘耗尽、系统时间异常、MySQL 8.4。

## 安全结论
本轮新增的出站安全控制均有自动化测试且正反用例齐备；**不代表全部安全验收项已完成**，见 14 章验收清单与 `13_RC_MASTER_ACCEPTANCE_REPORT.md`。
