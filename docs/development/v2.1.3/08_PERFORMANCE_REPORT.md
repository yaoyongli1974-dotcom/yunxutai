# Phase 8 · 性能与并发专项报告

## 状态：BLOCKED（未编造数据）

当前容器无独立压测环境、无生产等量硬件与隔离网络；无法可信执行 8 Worker / 1000 条工作流的压力测试，也未进行数据库短暂中断与 Provider 延迟注入的完整矩阵。因此本项按任务书要求标记 BLOCKED，不填写推测数字。

## 已完成的真实并发验证（非性能测试）

通过 `bash bin/test.sh`（真实 MariaDB + HTTP 服务 + 多子进程）验证：双 Worker 步骤竞争、租约接管、Web/Worker 并发领取、完成与取消竞争、事务回滚、幂等重放；总通过 194 / 失败 0。测试细节见 `04_WORKER_CONCURRENCY_REPORT.md`。

## 尚未采集的指标

成功/失败/重复执行/丢失任务数、P50/P95/P99、DB 连接数、Worker CPU/内存、平均租约持有时间——均 UNMEASURED（不是 0）。

## 解阻条件

提供独立压测库与固定规格主机后，使用 `bin/seed-performance.php` 生成 100/1000 条工作流，分别以 1/2/4/8 Worker 运行 `bin/ai-workflow-worker.php`，采集日志与系统指标后补录本报告。
