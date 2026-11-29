# v2.1.2 发布验收报告

## 1. 决策

**CONDITIONAL GO**

核心整改（AI 工作流状态机与并发、文件原始副本、备份认证加密、幂等对账）已实现并通过本地门禁；但远端 4 组合数据库矩阵与 Gitleaks 未在本地执行、完整备份导入演练未完成、生产环境配置警告未消除。因此不给出 GO，也不判定 NO-GO。

条件与限制见第 5 节；负责人由发布经理/运维负责人指定。

## 2. 版本与基线

| 项目 | 值 |
|---|---|
| 目标版本 | v2.1.2 |
| 基线 | v2.1.1 / `f5360782e90ee1ba67bc03021648989b2a4e4bbb` |
| 前置验证 | `8cc12358f9cfa63bc66cb4ed93d88c683886422d` |
| 版本常量 | `app/bootstrap.php` `APP_VERSION=v2.1.2`；`config/config.php` 默认 v2.1.2；`.env.example`、`README.md`、`SECURITY.md` 同步 |
| 整改主体 Commit | `682e14c2178e85e49862948b115bc8e29d838a96`（最终 HEAD 见交付消息） |

## 3. 实际修改清单

### 3.1 修改文件

- `app/Services/AiWorkflowService.php`：状态历史、CAS/影响行数断言、取消幂等与原子化、系统取消关闭步骤、只读一致性核对。
- `app/Core/Storage.php`：原始副本 fail-closed 复制与哈希校验。
- `bin/ai-workflow-worker.php`：默认 `--limit=1`。
- `bin/backup.php`：AES-256-GCM + PBKDF2 + manifest HMAC v2。
- `bin/restore-check.php`：GCM/manifest v2 校验 + CBC 遗留兼容。
- `config/config.php`、`app/bootstrap.php`、`README.md`、`SECURITY.md`、`.env.example`、`tests/run.php`：版本与测试更新。

### 3.2 新增文件

- `database/migrations/20261129_001_workflow_status_history.php`（追加式，可重复执行）。
- `bin/ai-workflow-reconcile.php`、`bin/monitor-snapshot.php`、`bin/order-reconcile.php`、`bin/file-integrity-check.php`（全部只读）。
- `docs/development/v2.1.2/` 下 16 份报告。

### 3.3 新增函数/方法

- `AiWorkflowService::recordWorkflowStatusTransition()`（private）
- `AiWorkflowService::hasWorkflowStatusHistoryTable()`（private）
- `AiWorkflowService::cancelOpenSteps()`（private）
- `AiWorkflowService::reconcileWorkflowStatus()`（public，只读）
- `backup.php`：`sortManifestKeys()`、`manifestMacData()`
- `restore-check.php`：对应的 manifest 规范化与 MAC 校验辅助函数

### 3.4 API / 前端 / 小程序

- API：无删除、无字段语义变更；`cancelWorkflow` 行为保持（新增幂等与完成态拒绝，属于修正而非破坏）。
- 前端/小程序：无变更。
- 数据库：仅追加一张历史表；历史迁移未改动。

### 3.5 新增测试

- P1：`取消采用状态 CAS 且幂等；完成态拒绝取消；历史与一致性核对完整`。
- P4：`原始副本无法保存时上传中止，不落库且不留孤儿文件`。
- P7：在既有备份安全测试上扩展 manifest 认证、tag 篡改、截断检测（保留原有用例）。
- 测试总数 167 → 169，全部通过（169/0）。

## 4. 验收清单

### A. AI 工作流
- [x] 状态转换符合定义；非法跳转被拒（P1）。
- [x] 状态历史完整且与业务更新同事务（新历史表 + 步骤历史）。
- [x] 完成/取消 CAS、旧 Worker fencing（P1/C2）。
- [x] 租约与超时、重试上限（P2/Worker）。
- [x] 无重复业务结果、无永久丢失（recoverExpired + CAS）。

### B. 文件和档案
- [x] 原始副本失败中断上传（P4 故障注入）。
- [x] 原始/处理文件分离、双哈希与真实文件一致（P4）。
- [x] 文件异常可发现（file-integrity-check）。
- [x] 补偿清理：失败时删除未提交文件；孤儿不自动删除。

### C. 备份安全
- [x] AES-256-GCM + PBKDF2 + manifest HMAC。
- [x] 错误密钥、篡改、截断拒绝恢复（P7 + smoke）。
- [x] 隔离 restore-check 成功（非完整导入）。
- [ ] 完整导入演练（待执行，见 `07_BACKUP_RESTORE_DRILL.md`）。

### D. 订单与账务
- [x] 支付/通知幂等（P6）。
- [x] 只读对账工具，0 error / 0 warning（测试库）。
- [x] 无自动改账功能。

### E. 数据治理
- [x] 导出权限与审计（已有实现，核验）。
- [x] 删除/保留策略（已有状态化流程）。
- [x] 文件巡检与孤儿识别（新增，人工处理）。
- [x] 日志脱敏（备份/AI/通知）。

### F. CI
- [x] PHP 语法、JS 语法、PHPStan L5、Secret Scan、Integration、Security、Migration、Migration Repeatability、Doctor 本地 PASS。
- [ ] PHP 8.4/8.5 × MySQL 8.4/MariaDB 11 四组合远端矩阵：本地仅 1/4，待 CI 确认。
- [ ] Gitleaks：本地未安装，待 CI 确认。

### G. 发布文档
- [x] 00–15 共 16 份报告齐备。

## 5. 条件、限制与后续计划

| 项 | 负责人 | 限制/后续 |
|---|---|---|
| 远端矩阵 4 组合 | CI 维护者 | 发布前确认全绿；否则回滚 |
| Gitleaks | CI 维护者 | 本地未安装，CI 必须执行 |
| 完整备份导入演练 | 运维负责人 | 每季度隔离环境执行一次；记录 RPO/RTO 实测 |
| 生产配置 | 运维负责人 | 设 `APP_ENV=production`、`APP_DEBUG=false`、注入 `BACKUP_ENCRYPTION_KEY` |
| 历史孤儿文件（测试库 315 个） | 运维负责人 | 人工复核后清理，不自动删除 |
| 测试库 2 条一致性告警（workflow 8/14） | 测试负责人 | 演示/故障注入夹具；验收环境使用干净数据复核 |
| 账号级全量导出 | 产品负责人 | 当前为档案包 + 口述转写 + 数据请求流程，非一键全量 |

## 6. 发布建议

1. 在远端 CI 完成四组合矩阵与 Gitleaks 前，不标记为 GO。
2. 生产部署时按 `15_PRODUCTION_RUNBOOK.md` 配置健康检查、告警与巡检。
3. 保留回滚能力（v2.1.2 → v2.1.1），按 `14_ROLLBACK_PLAN.md` 执行；新增历史表无需删除即可兼容回退。
4. 完成完整备份导入演练后，可将下一版本状态提升为 GO。
