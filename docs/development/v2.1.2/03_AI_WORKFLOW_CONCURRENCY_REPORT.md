# v2.1.2 AI 工作流完成/取消并发安全报告

## 1. 结论

完成与取消的竞态通过 **数据库行锁 + 状态 CAS + lock_version fencing + 同事务历史** 解决。每个工作流只能产生一个合法最终状态；0 行更新一律视为冲突而非成功；旧 Worker 在完成/取消后无法写回。

## 2. 并发控制矩阵

| 场景 | 防护机制 | 结果 |
|---|---|---|
| 两个 Worker 同时领取 | `FOR UPDATE SKIP LOCKED` + CAS 状态条件 + lock_version 回读 | 每个任务仅一个所有者 |
| Worker A 长耗时，租约过期，Worker B 接手提交 | `owns()` 校验 `status=processing AND locked_by=? AND lock_version=? AND lease>NOW()`；最终 UPDATE 同样带这些条件并检查影响行数 | A 的旧结果被拒（0 行 → 异常） |
| 完成 vs 用户取消 | 取消事务 `SELECT ... FOR UPDATE` + CAS；完成事务提交前再次 `owns()`；两者均改变 lock_version | 先提交者胜，后者 CAS 失败 |
| 完成 vs 系统超时/租约回收 | `recoverExpired()` 的更新带 `lease_until < NOW()` 与 lock_version 条件；`process()` 每步重读 deadline 与 status | 超时取消后旧完成提交被拒 |
| 完成 vs 重试回队列 | 失败路径状态 UPDATE 带 lock_version；重试领取重新分配 lock_version | 旧版本无法写回 |
| 两个取消请求 | 首个 CAS 成功并递增 lock_version；第二个在 FOR UPDATE 后读到 cancelled → 幂等返回 | 不重复写历史、不重复递增版本 |
| 已完成用户取消 | 状态检查直接 422，且没有可成功的 CAS 条件 | 状态保持 completed |
| 数据库事务中断 | 步骤更新、步骤历史、工作流更新、工作流状态历史在同一事务 | 全部回滚，无半提交 |

## 3. 关键代码位置

- `app/Services/AiWorkflowService.php`
  - `claimStrict()`：行锁、CAS、`lock_version`、fencing token 回读、状态历史。
  - `owns()` / `heartbeat()`：租约有效性校验，处理 MySQL 同秒 UPDATE 0 行的情况。
  - `process()`：每步重读实时状态；成功与失败事务均带 CAS、影响行数断言、同事务历史。
  - `cancel()`：`FOR UPDATE` + CAS + 幂等 + 同事务步骤/历史取消。
  - `recoverExpired()`：条件 UPDATE + 版本递增 + 同事务步骤关闭 + 退避重排。
  - `reconcileWorkflowStatus()`：只读最终状态一致性核对。

## 4. 测试覆盖

- 既有：C2 `取消工作流后旧 fencing token 无法写回结果`；Worker 原子领取/租约/取消测试；P1 状态机测试。
- 新增 P1：`取消采用状态 CAS 且幂等；完成态拒绝取消；历史与一致性核对完整`，其中故障注入直接把工作流置为 `processing`、旧 token 7、未来 lease，然后调用 `cancel()`，再以 token 7 执行 `process()` 必须抛异常且状态保持 cancelled。
- `tests/concurrency/claim-once.php`、`order-idempotency.php`、`notification-dedup.php`、`rate.php` 保留并继续在主套件中执行。

## 5. 验收对照

- [x] 每个工作流仅一个合法最终状态。
- [x] 0 行更新不被当作成功。
- [x] 旧 Worker 被 fencing。
- [x] 取消幂等，完成态拒绝取消。
- [x] 事务失败整体回滚。
- [ ] 真实多进程“同时提交”压力场景：以代码级 CAS 条件与故障注入测试覆盖；独立 8 Worker 压力基准未执行（见 `08_PERFORMANCE_REPORT.md`）。
