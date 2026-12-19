# 00 · Git 基线核验（v3.2.0 最终发布门禁闭环）

- 执行时间：2026-12-19（+08:00）
- 执行工具：OpenCode（只读 Git 命令、`gh` 只读查询）
- 仓库：`/mnt/data/project/jidian`，remote `origin` = https://github.com/yaoyongli1974-dotcom/yunxutai.git
- 任务指定候选基线：`81015988cc7173ea633d4e4d92ef644ba726d3ad`
- 当前 HEAD：`71c5a9cc25c7fe5938e5ece21e09184e98c17969`
- 当前分支：`audit/v3.2.0-release-readiness`

## 1. 只读检查结果

```
$ git status --short
（空，工作区干净）

$ git branch --show-current
audit/v3.2.0-release-readiness

$ git rev-parse HEAD
71c5a9cc25c7fe5938e5ece21e09184e98c17969

$ git rev-parse 81015988cc7173ea633d4e4d92ef644ba726d3ad
81015988cc7173ea633d4e4d92ef644ba726d3ad

$ git branch -avv
* audit/v3.2.0-release-readiness 71c5a9c docs(v3.2.0-audit): 最终提交 CI 复验、测试库清单与发布准备最终报告
  （该分支未设置 upstream；git rev-parse @{u} 报“尚未给分支设置上游”）

$ git ls-remote origin refs/heads/audit/v3.2.0-release-readiness refs/heads/main
71c5a9cc25c7fe5938e5ece21e09184e98c17969	refs/heads/audit/v3.2.0-release-readiness
64df267ef13a9b5cf26ca84f98d7c2f8ef22f019	refs/heads/main

$ git tag --list '*3.2.0*'
（空）
```

## 2. 提交父子关系（`git log --oneline --decorate -15`）

```
71c5a9c (HEAD -> audit/v3.2.0-release-readiness, origin/audit/v3.2.0-release-readiness) docs(v3.2.0-audit): 最终提交 CI 复验、测试库清单与发布准备最终报告
ec27e01 docs(v3.2.0-audit): 归档恢复演练/故障注入/恢复校验/测试与 CI 证据
7d8e01a docs(v3.2.0-audit): 发布门禁闭环专项报告（CI 50225567744、生产规模容量/RPO/RTO 实测，其余门禁 BLOCKED 待输入）
cb96625 docs(release): 记录 v3.2.0 最终 HEAD 的 CI 运行 50212981273
8101598 docs(v3.2.0-audit): 校准备份恢复实测数据与未验证边界
3028060 chore(release): 统一 v3.2.0 版本常量并补齐发布验收文档
a1ada52 fix(doctor): v3.2 必需表与迁移版本缺失时阻断
9029a49 fix(v3.2.0-audit): 完整性检查区分待人工绑定候选、测试夹具同步 persons 主表
...
```

核验：

| 项 | 结果 |
|---|---|
| `8101598` 是否为 `3028060` 的直接子提交 | 是（`git show -s --format='%P' 8101598` → `302806090d09c02fb8cead75c0ec258fbbd5d36b`） |
| 任务指定基线 `8101598` 之后是否还有提交 | 是，4 个纯文档提交（`cb96625`、`7d8e01a`、`ec27e01`、`71c5a9c`），均已推送到 `origin` |
| `71c5a9c` 的父提交 | `ec27e010962ebfe6097cba7227a55089746638dd` |
| 远程 `main` | `64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`（未变更，未合并） |
| Tag / GitHub Release | 均无 `v3.2.0`（`gh release list` 最新为 v3.1.0） |

## 3. 最终校准提交 `8101598` 与 `3028060` 的差异

```
$ git diff --stat 3028060..81015988cc7173ea633d4e4d92ef644ba726d3ad
 docs/reviews/V3.2.0_PRODUCTION_READINESS.md     | 4 ++--
 docs/reviews/V3.2.0_RELEASE_FINAL_ACCEPTANCE.md | 4 ++--
 2 files changed, 4 insertions(+), 4 deletions(-)

$ git diff --name-status 3028060..8101598
M	docs/reviews/V3.2.0_PRODUCTION_READINESS.md
M	docs/reviews/V3.2.0_RELEASE_FINAL_ACCEPTANCE.md
```

差异内容：把备份恢复实测数据由早期的 `20261218-102845` / “RTO 2 秒” 校准为 `20261218-103026` / `RTO 1839ms / RPO 28s`，并补记 checksum 路径未单独演练。**不含任何业务代码、迁移、配置、安全或测试行为变更**。

`8101598..HEAD` 的 4 个提交同样只触及 `docs/reviews/`（`git diff --name-only 8101598..HEAD | grep -v '^docs/'` 无输出）。

## 4. 是否需要重新执行 CI

- 由于 `8101598` 只改文档、不改行为，`3028060` 的测试矩阵在语义上仍适用；但任务书要求以最终提交的远程 CI 为准。
- 生产发布候选提交（当前 HEAD）`71c5a9c` **尚无对应的远程 CI run**（已推送到远程的 run 只有 `7d8e01a` 的 `50230847660` 等）。
- 若要对当前 HEAD `71c5a9c` 取得远程 CI 证据，需再次 `workflow_dispatch`（CI 无 push 触发）。本轮未推送、未触发，详见 `05_FINAL_GIT_PUSH.md`。

## 5. 是否存在未授权操作

| 项 | 结果 |
|---|---|
| 合并 main | 未执行 |
| 创建 Tag / Release | 未执行 |
| 推送 | 本轮未执行（远程分支已等于本地 HEAD） |
| 强制推送 / 历史改写 | 未执行 |
| 修改生产数据库 / 对象存储 | 未执行 |

## 6. 结论

**PASS（基线可核验）**。候选基线 `8101598` 为纯文档提交、父子关系正确；当前 HEAD `71c5a9c` = 远程分支头，工作区干净，无未授权操作。差异仅文档，无代码行为变化，但当前 HEAD 的远程 CI 尚未执行（见 06 报告）。
