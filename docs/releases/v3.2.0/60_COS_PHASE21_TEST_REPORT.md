# 60 · Phase 2.1 测试报告（T07）

- 执行时间：2026-12-20（+08:00）
- 分支：`audit/v3.2.0-release-readiness`
- 执行工具：OpenCode（本地 PHP 8.4.29 + MariaDB 11.8.9 + Fake S3；无真实 COS 凭据）

## 1. 测试分层与结果统计

| 类别 | 结果 | 说明 |
|---|---|---|
| Local Unit / 配置测试 | PASS | `v320_cos_provider_test.php`（COS_* 映射、driver 归一、fail-closed、Provider 状态保护） |
| Local 集成（Fake S3） | PASS | 全量套件 603 通过 / 0 失败 |
| Multipart 测试 | PASS（7 新用例中 3 个） | Init/上传/复用/完成/校验/幂等/Abort/过期清理/条件竞争 |
| 条件写入并发测试 | PASS（Fake S3 服务端条件头） | `If-None-Match: *` PUT 与 Complete 竞争 |
| 故障注入/重试测试 | PASS（Fake S3 瞬态故障/403/响应丢失） | HEAD/GET/DELETE/PUT 重试次数、上限、不重试分类 |
| Database Consistency Tests | PASS（本地） | `storage_multipart_uploads` 状态/分片 JSON/SHA-256；既有存储池/删除 fail-closed 回归 |
| Migration Regression | PASS（本地 Fake S3） | 状态机未改；全量既有迁移/存储池用例通过 |
| 监控测试 | PASS（本地） | 结构化日志脱敏、指标聚合、告警规则/恢复 |
| Real COS Tests | **NOT_RUN** | 无独立测试 Bucket/凭据；不得计入 PASS |

## 2. 执行证据

| 命令 | 结果 |
|---|---|
| `TEST_DB=jidian_test_v320_phase21 TEST_PORT=8170 FAKE_S3_PORT=8171 bash bin/test.sh` | exit 0，**通过：603，失败：0**（Phase 2 基线 596 + 新增 7）；日志 `/tmp/opencode/phase21-tests3.log` |
| `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | `[OK] No errors` |
| `php -l` 修改/新增 PHP 文件 | 全部 No syntax errors |
| `bash bin/secret-scan.sh` | 通过（无凭据） |
| `python3 yaml.safe_load(.github/workflows/ci.yml)`（Phase 2 后未改 YAML） | YAML_OK |
| `DB_DATABASE=jidian_test_v320_phase21 php bin/migrate-v2.php --status` | `20261219_001 cos_multipart_uploads applied` |
| `DB_DATABASE=... php bin/cos-diagnose.php --json` | exit 1（无 COS 配置，输出缺失字段名，不泄露密钥）；`real_provider_verified=false`/`production_approved=false` |
| `DB_DATABASE=... php bin/storage-multipart-cleanup.php --json` | exit 0，`scanned=0 expired=0 failed=0` |
| `php docs/releases/v3.2.0/tools/cos_real_provider_test.php` | `status=NOT_RUN`（无凭据，Phase 2 脚本保留） |

## 3. 新增测试用例（7 个，`tests/integration/v320_cos_phase21_test.php`）

1. Multipart：初始化/重复创建幂等/分片上传与重复分片复用/列表/Complete+SHA-256/重复 Complete 幂等；
2. Multipart：缺分片拒绝、Abort 幂等、过期清理 EXPIRED；
3. Multipart：条件写入竞争不覆盖已有对象；
4. 条件写入：PUT create-only 拒绝覆盖、默认 replace 允许覆盖；
5. 重试：HEAD/GET/DELETE 瞬态 5xx 重试成功、403 不重试、达到上限停止；
6. 重试：PUT 瞬态 5xx 重试成功、超限失败；
7. 监控：结构化日志脱敏、指标聚合、告警规则（P0/P1）与恢复。

## 4. 原有测试回归

- 原有 596 用例全部通过（含 `v280_storage_pool`、`v280_storage_reliability`、`v280_storage_p1`、`v271-storage-lifecycle`、`tests/monitoring/alert-closure.php`、v3.2 阶段 1–5 等）；无既有断言被删除或弱化。
- Fake S3 扩展仅增加故障注入标记、403、瞬态失败计数、条件写入与 Multipart 路由；既有行为保持（DELETE 不存在对象改为返回 404，为更准确 S3 语义；既有测试未依赖 204 空删）。

## 5. 真实 COS 边界

`real_cos_test_status = NOT_RUN`；无真实 COS 测试通过计数。真实 COS 需在 Phase 2.2 提供独立测试 Bucket 与最小权限凭据后执行（Multipart、If-None-Match、重试/超时、一致性、迁移）。


## 6. 远程 CI

Run `50508982108` @ `fbc4c969030308747dde05f25ef66db837ef5463`（`workflow_dispatch`，`profile=full`）：4 tests 矩阵 + 2 load-matrix success；`release_gate` exit 2 = `CONDITIONAL_GO`（仅发布授权证据缺失）；矩阵中的真实 COS 步骤输出 `NOT_RUN`（无 Secrets）。详见 `61` §6。
