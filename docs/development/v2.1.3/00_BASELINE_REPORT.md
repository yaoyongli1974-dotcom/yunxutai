# v2.1.3 生产放行 · 真实代码基线报告

## Git 基线（Phase 0 实测）

| 项目 | 实际值 |
|---|---|
| 工作区 | 干净（无未提交修改） |
| 分支 | `main` |
| HEAD | `b13c5697779e8ab77c75e5ac35e804188f1bac59` |
| 标签 / describe | `v2.1.2` / `v2.1.2` |
| 上游 | `origin/main`（与 HEAD 一致） |
| 核心整改提交 | `682e14c2178e85e49862948b115bc8e29d838a96`（存在） |
| 版本号 | v2.1.2（bootstrap/config/README/.env.example） |

结论：以 `b13c569` 为唯一基线，无其他开发者新增修复，未发现未提交改动。

## 重点文件审查结论

| 文件/方法 | 基线实际情况 | 判定 |
|---|---|---|
| `AiWorkflowService::STEP_TRANSITIONS` | 已定义合法转换表 | 已有 |
| `AiWorkflowService::claimStrict()` | FOR UPDATE + CAS + lock_version + fencing，limit 最大 50 | 已有 |
| `AiWorkflowService::claim()` | 批量封装，`claim($workerId,1000)` | 缺陷源 |
| `AiWorkflowService::process()`:423 | Web 请求路径调用 `claim($workerId,1000)` | NEW（缺陷） |
| `AiWorkflowService::process()` 步骤执行 | 步骤内存写 `$stepWrites`，最终一次事务直接 queued→completed/awaiting_review | PARTIAL（processing 未持久化） |
| `AiWorkflowService::heartbeat()/owns()/cancel()/recoverExpired()` | 行锁、CAS、租约、fencing 均存在 | 已有 |
| `AiWorkflowService::reconcileWorkflowStatus()` | 仅检查 7 类问题，缺少 processing 步骤租约/历史等检查 | PARTIAL |
| `bin/backup.php` + `bin/restore-check.php` | AES-256-GCM + HMAC manifest + 密文校验，但 restore-check 不做真实导入 | PARTIAL |
| `bin/monitor-snapshot.php` | 只读指标快照 | 已有；无发送/恢复闭环 |
| `tests/concurrency/*` | 订单/通知/领取/速率 4 个真实并发测试 | 已有；缺工作流步骤与 Web 单领取 |
| `database/migrations/` | 最新 `20261129_001_workflow_status_history.php` | 已有；本轮无需新增迁移 |
| `.github/workflows/ci.yml` | PHP 8.4/8.5 × MySQL 8.4/MariaDB 11 四矩阵，PHPStan L5，gitleaks 等 | 已有；不得降级 |

## 基线测试

`bash bin/test.sh` → 退出码 0，通过 169，失败 0（未新增 v2.1.3 测试前）。

## 进入后续阶段的前置条件

本报告与 `01_REMEDIATION_MATRIX.md` 已完成；基线真实代码已逐项核对，不以 v2.1.2 文档声明代替代码证据。
