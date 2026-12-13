# v2.1.7 生产放行检查清单（07）

更新时间：2026-11-30（Asia/Shanghai）
证据提交：`784ebe15d291220996b27fb8bf0ed3d316b00104`

## 1. 发布结论分离原则

发布门禁 JSON 同时给出：

- `verdict`：`GO` / `CONDITIONAL_GO` / `NO_GO`
- `code_quality`：代码与静态质量结论
- `capacity_validation`：长时间容量与故障注入结论
- `ci_matrix_validation`：四矩阵结论
- `backup_restore`：恢复演练结论
- `production_ready`：是否已具备生产放行条件（布尔）

代码测试通过不等于生产放行；生产窗口未执行时 `production_ready=false`，可为 `CONDITIONAL_GO`，但不得输出 `GO`。

## 2. 当前状态（本机实测）

| 检查项 | 状态 | 依据 |
|---|---|---|
| 版本身份 `version_identity` | PASS | `app/bootstrap.php`、`config/config.php`、`.env.example` 与显式 `--expect-version=v2.1.7` 一致 |
| 源码身份 `source_identity` | PASS | 真实 `git rev-parse HEAD`，完整 40 位 SHA，分支 `main` |
| 干净工作区 `clean_worktree` | FAIL | 本目录文档在证据提交后写入，尚未提交；正式发布须提交后重跑 |
| 配置完整性 / 安装升级脚本 / 迁移状态 / 安全扫描 | 见 `06_RELEASE_GATE_AUDIT.md` | 门禁逐项记录 |
| 四矩阵 `four_matrix_ci` | NOT_VERIFIED | 本机无 GitHub Run；不读取历史 JSON 冒充本次证据 |
| 长时间容量 `capacity_long_running` | 见 `03_LONG_RUNNING_CAPACITY_REPORT.md` | 30 分钟真实运行报告 |
| 故障注入 `worker_crash_recovery` | 见 `02_WORKER_CRASH_INJECTION_REPORT.md` | 进程退出与租约恢复证据 |
| 恢复演练 `backup_restore` | PASS | `storage/logs/v217/restore-report.json`，绑定候选 SHA，五项验证为 true |
| 生产窗口 `production_window` | NOT_VERIFIED | 未记录环境标识、变更单、值班人员、回滚方案与验证结果 |

## 3. 生产窗口必须补齐的材料

1. 生产或预发环境标识与变更单号 / 运维确认标识。
2. 演练时间、操作人员或责任角色。
3. 备份编号与回滚方案。
4. 生产验证结果（健康检查、关键业务抽样、告警检查）。
5. 与本次候选源码 SHA 一致的发布记录。

上述材料缺失时不得将 `production_ready` 记为 true。
