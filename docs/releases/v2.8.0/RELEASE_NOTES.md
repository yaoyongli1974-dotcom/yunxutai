# 云叙台 v2.8.0 发布说明

## 1. 版本定位

v2.8.0 为**存储可靠性与迁移安全专项**，全部改动已合入 `main`。

| 项 | 值 |
| --- | --- |
| 代码版本 | `v2.8.0`（`app/bootstrap.php` `APP_VERSION`、`config.php`、`.env.example` 一致） |
| 最新已发布正式版 | `v2.7.1` |
| 发布状态 | 尚未发布（未创建 `v2.8.0` tag / Release） |
| 生产部署 | 已部署到 `yunxutai.cn`（仅本地存储；跨后端迁移未启用） |

## 2. 交付内容

### 2.1 跨后端迁移状态机
- 持久迁移任务 `storage_object_migrations`：`pending → source_verified → target_uploaded → target_verified → metadata_committed → [source_cleanup_pending] → completed`，失败进入 `retryable_failed`／`manual_review_required`，人工处置后可 `skipped`。
- 目标对象 SHA-256 流式回读校验，不依赖 ETag；原始副本独立校验。
- 归属提交使用行锁 + `id=? AND storage_backend_id=?` + 影响行数校验，并发归属变化进人工核验。
- 源删除需 `--delete-source --confirm-source-delete` 双重确认，且目标 SHA-256 复核通过后才删除。
- 安全终止：未提交任务在安全检查点停止；已提交归属的任务必须继续清理或人工处理，取消请求不得导致源对象泄漏。
- 人工核验处置：后台「重新排队 / 标记跳过」与 CLI `--resolve-manual-review=requeue|skip --confirm-manual-review`。

### 2.2 存储池运维
- 健康探针 PUT → HEAD → GET(SHA-256) → DELETE 全链路；删除失败进 `cleanup_pending`，探针残留仅清理 `__storage_pool_probe__/` 前缀。
- `draining` 表示停止新写入、需手动迁移；容量口径拆分与只读对账 `bin/storage-reconcile.php`。
- 私有档案下载始终经源站 SigV4，不经过 CDN。
- Provider 能力矩阵区分「协议仿真」与「真实云验证／生产批准」，当前所有厂商真实云验证与生产批准均为否。
- 上传失败归属修正：所有后端均失败时释放预留、回滚本地文件并返回 413，不再向空桶计入容量。

### 2.3 发版门禁加固
- 阻断项只接受 `PASS`，`SKIPPED`／`NOT_VERIFIED` 一律不得放行。
- 迁移状态检查拒绝空库／「尚无迁移记录」。
- Gitleaks 证据绑定 `run_id` 与 `outcome=success`。
- 授权工作流补 `actions: read`，创建与审计均校验「同一 commit + workflow_dispatch + ci.yml + GO 报告 + 版本与 tag 一致」。
- 签名密钥收敛到受保护 environment `production-gate`。

### 2.4 生产可运维性
- 新增 `deploy/ai-workflow-worker.sh`，在容器内以与预检相同的 PID 命名空间启动常驻 Worker，使预检 `queue_worker` 可被真实自证。
- 生产预检 14 项全 PASS（configuration / database / migration_status / storage / upload_probe / 扩展 / queue_worker / cron / provider 等）。

## 3. 未验证项与已知限制

- **真实云对象存储未验证**：COS／S3／MinIO／R2／custom 仅有本地 S3 协议仿真，无真实云凭据验证，生产未启用跨后端迁移。
- **远端桶备份缺失**：`bin/backup.php` 只打包本地 `storage/`；若将来启用对象存储并执行 `--delete-source`，必须由桶侧版本控制／跨区复制承担可恢复性，这是启用前的前置条件。
- **阿里云 OSS4 未实现**：`provider=oss` 选择即拒绝。
- **`public_cdn_base` 仅保存未生效**：后台字段当前不驱动预签名链接。
- 迁移进度条、媒体远端删除重试等体验项仍为后续工作。

## 4. 发版路径

取得 `v2.8.0` 正式 Release 需要：

1. 在受保护分支 `workflow_dispatch(profile=full)`，提供已批准变更单、审批与演练窗口、生产预检报告 JSON、`release_tag=v2.8.0`，并批准 `production-gate` environment。
2. 该 run 产出四矩阵、容量长跑（≥2 份 1000 任务 / 8 worker）、崩溃恢复、备份恢复证据，并签发 HMAC 签名演练证据，门禁输出 `GO`。
3. 创建 `v2.8.0` tag 指向该 run 的 SHA，再 `workflow_dispatch` `release-authorization.yml` 并传入 `tag` 与 `gate_run_id`。

本仓库不提供、也不接受任何伪造或代签的审批／演练证据。
