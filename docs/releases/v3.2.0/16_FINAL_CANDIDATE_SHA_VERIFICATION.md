# 16 · 最终候选提交核验

- 核验时间：2026-12-19（+08:00）
- 核验工具：OpenCode（只读 Git 命令，本地 + `git ls-remote`）

## 1. 结论

| 项 | 结果 |
|---|---|
| 当前分支 | `audit/v3.2.0-release-readiness` |
| 当前 HEAD | `71c5a9cc25c7fe5938e5ece21e09184e98c17969`（与任务书给定一致） |
| `origin/audit/v3.2.0-release-readiness` | `71c5a9cc25c7fe5938e5ece21e09184e98c17969`（本地 = 远程） |
| `origin/main`（原始 v3.1.0 基线） | `64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`（未变更） |
| v3.2.0 原始交付提交 | `22942d9eaf9c5990fcc14639ee3e5fbff10d7b0d`（在分支祖先中） |
| 上一轮最终验收候选 | `81015988cc7173ea633d4e4d92ef644ba726d3ad`（在分支祖先中） |
| 暂存区 | 空（`git diff --cached --stat` 无输出） |
| 工作区状态 | 仅有未跟踪的 `docs/releases/v3.2.0/`（上轮写入，本轮未提交）；无修改的已跟踪文件 |
| 未跟踪文件 | 16 份 Markdown + `evidence/`（本轮新增 1 份 JSON，见 §4） |
| Tag `*3.2.0*` | 无 |
| GitHub Release | 无 v3.2.0（最新 v3.1.0） |

## 2. 最近 20 条提交（`git log --oneline --decorate -20`）

```
71c5a9c (HEAD -> audit/v3.2.0-release-readiness, origin/audit/v3.2.0-release-readiness) docs(v3.2.0-audit): 最终提交 CI 复验、测试库清单与发布准备最终报告
ec27e01 docs(v3.2.0-audit): 归档恢复演练/故障注入/恢复校验/测试与 CI 证据
7d8e01a docs(v3.2.0-audit): 发布门禁闭环专项报告（CI 50225567744、生产规模容量/RPO/RTO 实测，其余门禁 BLOCKED 待输入）
cb96625 docs(release): 记录 v3.2.0 最终 HEAD 的 CI 运行 50212981273
8101598 docs(v3.2.0-audit): 校准备份恢复实测数据与未验证边界
3028060 chore(release): 统一 v3.2.0 版本常量并补齐发布验收文档
a1ada52 fix(doctor): v3.2 必需表与迁移版本缺失时阻断
9029a49 fix(v3.2.0-audit): 完整性检查区分待人工绑定候选、测试夹具同步 persons 主表
0f5cd8b fix(v3.2.0-audit): 人物主业数据事务/合并撤销/目录视图去重与跨族关联约束
91c3b74 fix(v3.2.0-audit): 生产环境加固（demo 支付硬拦截、日志权限、SSRF、cron 兼容 dash）
7654812 fix(v3.2.0-audit): 收敛历史 created_by 特权、公开家族访客 AI/展馆/促迁权限与统计泄露
73e4e92 fix(v3.2.0-audit): check-person-integrity 兼容 PHP 8.5 未定义 $argv
22942d9 (origin/feature/v3.2.0-personal-memory-center) docs(v3.2.0): 最终验收报告
d97b4f0 feat(v3.2.0-stage5): 小程序个人记忆中心页面、跨端回归与性能/完整性报告
84f561b feat(v3.2.0-stage4): AI 整理闭环、事实异议与家族贡献记录
08dc762 feat(v3.2.0-stage3): 跨领域数据关联、人物记忆详情与统一检索扩展
7de2526 feat(v3.2.0-stage2): 个人数字记忆中心与统一工作台聚合
85a5235 feat(v3.2.0-stage1): 人物主数据闭环、搜索权限与年份过滤修复、合并撤销
6687ce7 docs(v3.2.0): 阶段 0 基线审查、缺陷清单与实施计划
64df267 (origin/main, main) ci: 区分代码验证失败与发布授权未完成
```

## 3. 与 `origin/main`、`8101598` 的差异

| 比较 | 结果 |
|---|---|
| `git diff --stat origin/main..HEAD` | 120 files changed, +8315/−329（v3.2.0 全部交付 + 复审修复，符合预期） |
| `git diff --name-status 8101598..HEAD` | 18 个文件，全部位于 `docs/reviews/`（9 项新增/修改的审查报告 + `docs/reviews/evidence/v3.2.0/` 9 个证据文件） |
| `git diff --name-only 8101598..HEAD \| grep -v '^docs/'` | **无输出**（`8101598..HEAD` 仍为纯文档变更） |
| `git merge-base --is-ancestor 3028060 8101598` | 真（`8101598` 是 `3028060` 的直接子提交） |
| 是否存在未申报的代码/配置/迁移/测试变化 | **否**（`8101598..HEAD` 无 `app/`、`bin/`、`config/`、`database/`、`tests/`、`miniprogram/`、`deploy/` 变更） |

## 4. 本轮新增未跟踪文件

- `docs/releases/v3.2.0/16…24`（9 份 Markdown，见 23/24 报告）。
- `docs/releases/v3.2.0/evidence/integrity-perf-v320-4750-raw.json`（本次复核 `check-person-integrity --json` 原始输出）。

`git status --short` 当前输出为 `?? docs/releases/v3.2.0/`（整个目录未跟踪）。

## 5. 是否具备进入正式发布审批阶段的技术前提

Git 层面：HEAD 身份明确、工作区无未申报变更、纯文档差异已核验。**本轮未提交、未推送**（等待负责人授权，见 24 报告）。
