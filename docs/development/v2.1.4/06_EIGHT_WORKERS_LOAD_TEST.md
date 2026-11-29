# v2.1.4 八 Worker 并发容量测试（实测）

## 执行命令

```bash
DB_DATABASE=jidian_test_v214_load_8 php bin/install.php --fresh --demo
DB_DATABASE=jidian_test_v214_load_8 php tests/concurrency/workflow-load-matrix.php \
  --tasks=1000 --workers=8 --tag=8w-1000
```

- 隔离库：`jidian_test_v214_load_8`（每档 `--fresh --demo` 重建）
- Provider：`demo`（本地 Mock；未调用任何真实付费接口）
- Worker：8 个独立 CLI 进程，各自 `claimStrict()` + `process()`，无共享内存
- 机器：i7-1260P / 16 vCPU / 15 GiB（可用约 4.3 GiB）；PHP 8.4.28；MariaDB 11.8.9

## 实测结果

| 指标 | 实测值 |
|---|---:|
| 任务总数 | 1000 |
| 完成 | 1000 |
| 失败 | 0 |
| 重试 | 0 |
| 平均耗时 | 15 ms |
| P50 / P95 / P99 | 14 / 18 / 37 ms |
| 最大耗时 | 56 ms |
| 吞吐 | 68.78 任务/秒 |
| 数据库连接峰值 | 9 |
| 系统 load 峰值 | 2.53 |
| 单 Worker RSS 峰值 | 约 31.5 MB |
| 种子数据写入 | 0.634 s |
| 同时 processing 步骤峰值（100ms 采样） | 0 |
| 非法状态转换 | 0 |
| 重复领取 | 0 |
| 旧 Worker 覆盖 | 0 |
| 状态历史丢失 | 0 |
| 死锁 | 0 |
| 租约过期 | 0 |
| Worker 退出码非 0 | 0 |

证据：`storage/logs/v214/load-8w-1000.json` 及 `storage/logs/v214/load-8w-1000/worker-*.jsonl`。

## 结论

8 Worker / 1000 任务全部完成，未出现多 processing、重复领取、旧 Worker 覆盖或历史丢失。吞吐随 Worker 数增加从 121.80/s（1W）降至 68.78/s（8W），主要受测试机上数据库写入与进程调度开销影响；该数据为本机实测，不外推生产容量。CI 中该档位按计划仅 `workflow_dispatch` 手动触发（`.github/workflows/ci.yml`），PR/main 门禁不降低。
