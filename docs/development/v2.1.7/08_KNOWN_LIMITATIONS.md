# v2.1.7 已知局限与未覆盖项（08）

更新时间：2026-11-30（Asia/Shanghai）
证据提交：`784ebe15d291220996b27fb8bf0ed3d316b00104`

## 1. 环境局限（NOT_VERIFIED）

| 项目 | 状态 | 说明 |
|---|---|---|
| PHP 8.5 | NOT_VERIFIED | 本机仅 PHP 8.4.28；四矩阵 workflow 已定义但无 Runner 执行 |
| MySQL 8.4 | NOT_VERIFIED | 本机仅 MariaDB 11.8.9；未在 MySQL 8.4 上执行迁移/测试 |
| GitHub Actions 四矩阵 | NOT_VERIFIED | 无 `GITHUB_RUN_ID`/Run 凭据；本地门禁明确输出 `four_matrix_ci=NOT_VERIFIED`，拒绝读取历史证据 |
| 真实生产窗口确认 | NOT_VERIFIED | 未记录变更单、生产/预发环境标识、值班人员；`production_ready=false` |
| 真实 Provider 网络验证 | NOT_VERIFIED | 容量与集成测试使用 Demo/Mock Provider，不触发外部收费请求 |

## 2. 测试边界

- Worker 故障注入使用 SIGTERM，不覆盖 SIGKILL、OOM killer、宿主机失联；不覆盖租约恢复失败后的告警升级与人工介入路径。
- 故障注入在测试数据库中执行；严禁对生产库执行破坏性恢复或终止操作。
- 为可观测在途租约，故障注入轮次中 3 号 Worker 的首个任务在 `claimStrict()` 之后人为持有 800ms（`AI_WORKER_SLOW_FIRST_TASK=1`），其余健康 Worker 通过 `AI_WORKER_KEEP_ALIVE=1` 保持存活至轮次 deadline。任务领取、执行、租约回收全部走现有 API，不直接改库、不伪造事件。
- 旧 AES-256-CBC 备份没有 HMAC；`manifest_verified` 在该类备份上反映阶段执行成功，不等同于密码学认证。v2/GCM 清单由 `restore-check` 验证 HMAC。
- 容量统计按本轮 `input_json` 中的 round tag 精确过滤；整库累计值单列 `workflow_counts_global`，不参与本轮对账。`stats_explanation.balanced` 校验「创建数 = 完成事件 + 失败事件 + 未终结数」。
- 不变量中「同流程多 Worker 领取」排除了具有 `ai.workflow.lease_expired` 审计的任务——这是崩溃恢复的合法路径；并发冲突仍由 `multiple_processing_steps`（同一时刻多个 processing 步骤）独立检测。

## 3. 发布决策边界

- 无真实四矩阵证据与生产窗口确认时，本地门禁只能给出 `NO_GO`（本环境实测）或在证据齐全但生产窗口未执行时给出 `CONDITIONAL_GO`；`code_quality`、`capacity_validation`、`ci_matrix_validation`、`backup_restore`、`production_ready` 分别独立记录，不相互替代。
- P2/P3（非关键体验、排版、非必要重构）不纳入本轮阻断，留待后续迭代。
- 本目录文档在证据生成后写入，未纳入证据提交，因此门禁的 `clean_worktree` 检查会在本地呈现 FAIL；正式发布须提交全部交付物并在干净工作区重跑门禁与 CI。
